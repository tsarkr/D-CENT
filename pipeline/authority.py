"""
Step 3: authority linking.

Take the 3-syllable person names from the entity list (data/output/), look them up in
the i815 biographical dictionary, and when a name has exactly one entry, add its URL as
<persName ref="..."> in the TEI of every raw_* table.

The dictionary index is cached in data/i815_person_index.json; delete the file to
download it again.
"""

import csv
import json
import logging
import re
import sys
import time
import unicodedata
from collections import defaultdict
from pathlib import Path
from typing import List, Dict, Optional, Tuple


import requests
import psycopg2
import xml.etree.ElementTree as ET

from pipeline.config import ENTITIES_CSV, get_pg_connection, load_secrets
from pipeline.text import extract_ruby_parts

logging.basicConfig(level=logging.INFO, format='%(levelname)s: %(message)s')
logger = logging.getLogger(__name__)

I815_API = "https://search.i815.or.kr/openApiData.do"
I815_BASE = "https://search.i815.or.kr"
PROJECT_ROOT = Path(__file__).resolve().parent.parent
DATA_DIR = PROJECT_ROOT / 'data'
CACHE_PATH = DATA_DIR / 'i815_person_index.json'
SUMMARY_PATH = DATA_DIR / 'persname_match_summary.csv'
I815_TIMEOUT = 30
I815_RETRIES = 3


def is_three_hangul(name: str) -> bool:
    """Check if the given string consists of exactly 3 Hangul syllables."""
    s = re.sub(r'[\s\(\)\[\]"\']', '', name.strip())
    hangul = [ch for ch in s if '\uAC00' <= ch <= '\uD7A3']
    return len(hangul) == 3 and len(s) == len(hangul)


def normalize_hanja(text: str) -> str:
    """Normalize CJK Compatibility Ideographs (e.g. 柳, 李, 梁 in i815) to standard CJK Unified Ideographs."""
    return unicodedata.normalize('NFKC', re.sub(r'\s+', '', (text or '').strip()))


def is_synthesized_search_url(url: str) -> bool:
    """Return True if url is a legacy fallback search query rather than a direct entry permalink."""
    return 'dictionary/main.do?searchKeyword=' in (url or '')


def extract_candidates(csv_path: Path) -> List[str]:
    """Extract distinct 3-character Hangul person names labeled as persName from CSV."""
    names = set()
    with csv_path.open('r', encoding='utf-8-sig') as f:
        reader = csv.DictReader(f)
        for row in reader:
            tag_class = (row.get('태그_유형(Class)') or '').strip()
            if tag_class != 'persName':
                continue
            gloss = (row.get('한글_독음(Gloss)') or '').strip()
            if gloss:
                token = gloss.split()[0]
                if is_three_hangul(token):
                    names.add(token)
    return sorted(names)


def fetch_i815_page(page: int, timeout: int = I815_TIMEOUT) -> str:
    """Fetch a single page of results from the i815 API with retry logic."""
    params = {'type': '4', 'page': str(page)}
    last_error = None
    for attempt in range(1, I815_RETRIES + 1):
        try:
            r = requests.get(I815_API, params=params, timeout=timeout)
            r.raise_for_status()
            return r.text
        except requests.exceptions.RequestException as exc:
            last_error = exc
            if attempt < I815_RETRIES:
                sleep_seconds = attempt * 2
                logger.warning(f"i815 page {page} request failed (attempt {attempt}/{I815_RETRIES}): {exc}; retrying in {sleep_seconds}s")
                time.sleep(sleep_seconds)
            else:
                logger.error(f"Failed to fetch i815 page {page} after {I815_RETRIES} attempts.")
                raise last_error
    raise last_error


def parse_i815_items(xml_text: str) -> Tuple[int, int, List[Dict[str, str]]]:
    """Parse the i815 XML response and return total count, page count, and item list."""
    try:
        root = ET.fromstring(xml_text)
    except ET.ParseError as e:
        logger.error(f"XML parse error: {e}")
        return 0, 0, []

    def text_of(parent, tag):
        node = parent.find(tag)
        return (node.text or '').strip() if node is not None and node.text else ''

    items = []
    for item in root.findall('.//item'):
        name = text_of(item, 'name')
        aliases = text_of(item, 'aliases')
        name_hanja = normalize_hanja(text_of(item, 'nameHanja'))
        entry_id = text_of(item, 'id') or text_of(item, 'mngNo') or text_of(item, 'dictId') or ''
        detail_url = text_of(item, 'url') or text_of(item, 'link') or text_of(item, 'detailUrl') or ''
        if is_synthesized_search_url(detail_url):
            detail_url = ''
        if not detail_url and entry_id:
            detail_url = f"{I815_BASE}/dictionary/detail.do?id={requests.utils.quote(entry_id)}"

        items.append({
            'id': entry_id,
            'name': name,
            'aliases': aliases,
            'name_hanja': name_hanja,
            'url': detail_url,
        })

    total_count = int((root.findtext('.//total_count') or '0').strip() or 0)
    page_count = int((root.findtext('.//page_count') or '0').strip() or 0)
    return total_count, page_count, items


def build_i815_index(limit_pages: int = 0) -> Tuple[List[Dict[str, str]], bool, int]:
    """Fetch all pages from the i815 API to build a complete index."""
    index = []
    page = 1
    total_pages = None
    
    while True:
        try:
            xml_text = fetch_i815_page(page)
        except Exception:
            break

        total_count, page_count, items = parse_i815_items(xml_text)
        if total_pages is None:
            total_pages = page_count
            logger.info(f"Loading i815 index: {total_count} records across {page_count} pages")
            
        if not items:
            break
            
        index.extend(items)
        if limit_pages and page >= limit_pages:
            break
        if total_pages is not None and page >= total_pages:
            break
        page += 1
        
    complete = total_pages is not None and (not limit_pages or page >= total_pages)
    return index, complete, total_pages or 0


def load_i815_index_cache(cache_path: Path = CACHE_PATH) -> Optional[List[Dict[str, str]]]:
    """Load the i815 index from local JSON cache if it exists, is complete, and carries real entry URLs."""
    if not cache_path.exists():
        return None
    try:
        with cache_path.open('r', encoding='utf-8') as f:
            payload = json.load(f)
        items = payload.get('items')
        if payload.get('complete', False) and isinstance(items, list) and items:
            # Reject legacy caches where 100% of URLs were synthesized searchKeyword fallbacks without entry IDs.
            has_real_url = any(
                (it.get('id') or (it.get('url') and not is_synthesized_search_url(it.get('url', ''))))
                for it in items if isinstance(it, dict)
            )
            if not has_real_url:
                logger.warning(f"Ignoring legacy cache {cache_path} containing only synthesized searchKeyword URLs.")
                return None
            return items
    except Exception as e:
        logger.warning(f"Failed to load cache from {cache_path}: {e}")
    return None


def save_i815_index_cache(index: List[Dict[str, str]], cache_path: Path = CACHE_PATH, complete: bool = False, total_pages: int = 0):
    """Save the i815 index to a local JSON cache file."""
    cache_path.parent.mkdir(parents=True, exist_ok=True)
    payload = {
        'item_count': len(index),
        'items': index,
        'complete': complete,
        'total_pages': total_pages,
    }
    with cache_path.open('w', encoding='utf-8') as f:
        json.dump(payload, f, ensure_ascii=False, indent=2)


def _extract_alias_names(alias_text: str) -> List[str]:
    """Extract clean Korean name tokens from i815 alias fields like '마일룡(馬一龍), 자 : 경숙(敬淑)'."""
    if not alias_text:
        return []
    cleaned = re.sub(r'\([^)]*\)', ' ', alias_text)
    cleaned = re.sub(r'\b(?:자|호|이명|별명|본명|아명|법명|세례명)\s*[:：]', ' ', cleaned)
    out = []
    for token in re.split(r'[;,/|⋮·\s]+', cleaned):
        token = token.strip()
        if len(token) >= 2 and all('\uAC00' <= ch <= '\uD7A3' for ch in token) and token not in {'자', '호', '이명', '별명'}:
            out.append(token)
    return out


def build_search_map(index: List[Dict[str, str]]) -> Dict[str, List[Dict[str, str]]]:
    """Map names and aliases to distinct biographical entries without collapsing homonyms."""
    search_map = defaultdict(list)
    seen_map = defaultdict(set)

    for idx, item in enumerate(index):
        primary = (item.get('name') or '').strip()
        alias_text = item.get('aliases') or ''
        aliases = _extract_alias_names(alias_text)

        keys = set(aliases)
        if primary:
            keys.add(primary)

        # Deduplicate only exact duplicate rows of the same entry, never distinct homonymous people.
        entry_id = (item.get('id') or '').strip()
        url = (item.get('url') or '').strip()
        if entry_id:
            record_id = f"id:{entry_id}"
        elif url and not is_synthesized_search_url(url):
            record_id = f"url:{url}"
        else:
            record_id = f"row:{idx}:{primary}:{normalize_hanja(item.get('name_hanja', ''))}:{alias_text}"

        for key in keys:
            if record_id not in seen_map[key]:
                search_map[key].append(item)
                seen_map[key].add(record_id)

    return dict(search_map)


def find_raw_tables(cur) -> List[str]:
    """Find all relevant raw_* tables containing a 'tei' column."""
    cur.execute("""
        SELECT table_name FROM information_schema.columns
        WHERE column_name = 'tei' 
          AND table_schema = 'public' 
          AND table_name LIKE 'raw_%' 
          AND table_name NOT LIKE '%_bak'
        GROUP BY table_name
    """)
    return [r[0] for r in cur.fetchall()]


def wrap_name_in_tei(tei_text: str, name: str, url: str, name_hanja: str = '') -> str:
    """
    Safely wraps `name` inside TEI text with <persName ref="...">...</persName>.
    Updates existing <persName ref="#..."> tags that match `name`, and when `name_hanja` is provided,
    verifies Hanja equality (after NFKC normalization) so homophonous place/common terms are not mislinked.
    """
    if not tei_text or not url or name not in tei_text:
        return tei_text

    target_hanja = normalize_hanja(name_hanja)

    # 1. Update existing tags that have internal references
    # Example: <persName ref="#some_id">Name</persName> -> <persName ref="URL">Name</persName>
    internal_ref_pattern = re.compile(r'<persName\s+ref="#[^"]+"([^>]*)>(.*?)</persName>', re.DOTALL)

    def update_internal_ref(match):
        inner = match.group(2)
        base, reading = extract_ruby_parts(inner)
        plain = re.sub(r'<[^>]+>', '', inner).strip()
        if name not in {reading, base, plain}:
            return match.group(0)
        if target_hanja and base and any('\u4E00' <= ch <= '\u9FFF' or '\uF900' <= ch <= '\uFAFF' for ch in base):
            if normalize_hanja(base) != target_hanja:
                return match.group(0)
        return f'<persName ref="{url}"{match.group(1)}>{inner}</persName>'

    tei_text = internal_ref_pattern.sub(update_internal_ref, tei_text)

    term_pattern = re.compile(
        rf'<term><ruby><rb[^>]*>([^<]+)</rb><rt[^>]*>{re.escape(name)}</rt></ruby></term>'
    )
    out, position = [], 0
    pers_depth = place_depth = org_depth = 0
    for match in term_pattern.finditer(tei_text):
        before = tei_text[position:match.start()]
        pers_depth += len(re.findall(r'<persName\b[^>]*(?<!/)>', before)) - before.count('</persName>')
        place_depth += len(re.findall(r'<placeName\b[^>]*(?<!/)>', before)) - before.count('</placeName>')
        org_depth += len(re.findall(r'<orgName\b[^>]*(?<!/)>', before)) - before.count('</orgName>')
        out.append(before)
        rb_hanja = normalize_hanja(match.group(1))
        hanja_ok = (not target_hanja) or (rb_hanja == target_hanja)
        if pers_depth > 0 or place_depth > 0 or org_depth > 0 or not hanja_ok:
            out.append(match.group(0))
        else:
            out.append(f'<persName ref="{url}">{match.group(0)}</persName>')
        position = match.end()
    out.append(tei_text[position:])
    tei_text = ''.join(out)

    # 2. Wrap occurrences that are not already in a persName, placeName, orgName, or ruby tag
    tokens = re.split(r'(<[^>]+>)', tei_text)
    result = []
    in_persname = 0
    in_entity = 0
    in_ruby = 0
    pattern = re.compile(
        rf'(?<![가-힣]){re.escape(name)}'
        rf'(?=(?:은|는|이|가|을|를|의|과|와|도|에|로|으로|에게|께서|으로부터|로부터)?(?:[^가-힣]|$))'
    )

    for token in tokens:
        if token.startswith('<') and token.endswith('>'):
            if token.startswith('<persName') and not token.endswith('/>'):
                in_persname += 1
            elif token.startswith('</persName>'):
                in_persname = max(0, in_persname - 1)
            elif (token.startswith('<placeName') or token.startswith('<orgName')) and not token.endswith('/>'):
                in_entity += 1
            elif token.startswith('</placeName>') or token.startswith('</orgName>'):
                in_entity = max(0, in_entity - 1)
            elif token.startswith('<ruby') and not token.endswith('/>'):
                in_ruby += 1
            elif token.startswith('</ruby>'):
                in_ruby = max(0, in_ruby - 1)
            result.append(token)
        else:
            if in_persname > 0 or in_entity > 0 or in_ruby > 0:
                result.append(token)
            else:
                new_token = pattern.sub(f'<persName ref="{url}">{name}</persName>', token)
                result.append(new_token)

    return "".join(result)


def apply_updates(conn, cur, tables: List[str], name: str, url: str, dry_run: bool = True, name_hanja: str = '') -> int:
    """Apply DB updates for a matched candidate name."""
    if not url or is_synthesized_search_url(url):
        return 0
    total_updates = 0
    for table in tables:
        cur.execute(f"SELECT rowid, tei FROM \"{table}\" WHERE tei ILIKE %s", (f'%{name}%',))
        rows = cur.fetchall()

        for rowid, tei in rows:
            tei_str = tei or ''
            new_tei = wrap_name_in_tei(tei_str, name, url, name_hanja=name_hanja)

            if new_tei != tei_str:
                total_updates += 1
                if dry_run:
                    logger.info(f"[DRY RUN] Would update {table} (rowid={rowid}) for name '{name}'")
                else:
                    cur.execute(f"UPDATE \"{table}\" SET tei = %s WHERE rowid = %s", (new_tei, rowid))

    if not dry_run and total_updates > 0:
        conn.commit()

    return total_updates


def save_summary(results: List[Tuple[str, List[Dict[str, str]]]]):
    """Save match results summary to a CSV file."""
    SUMMARY_PATH.parent.mkdir(parents=True, exist_ok=True)
    with SUMMARY_PATH.open('w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f)
        w.writerow(['name', 'num_matches', 'matches'])
        for name, matches in results:
            match_desc = ';'.join([f"{m.get('name', '')}|{m.get('url', '')}" for m in matches])
            w.writerow([name, len(matches), match_desc])
    logger.info(f"Summary saved to {SUMMARY_PATH}")


def main():
    csv_path = ENTITIES_CSV
    if not csv_path.exists():
        logger.error(f"Entity list not found: {csv_path}. Run the entity step first (python -m pipeline build).")
        sys.exit(1)

    candidates = extract_candidates(csv_path)
    logger.info(f"Found {len(candidates)} distinct 3-char candidates")

    secrets = load_secrets()

    index = load_i815_index_cache()
    if index is not None:
        logger.info(f"Loaded cached i815 index: {len(index)} person records")
    else:
        logger.info("Building local i815 person index...")
        index, complete, total_pages = build_i815_index(limit_pages=0)
        logger.info(f"Index size: {len(index)} person records")
        if complete:
            save_i815_index_cache(index, complete=True, total_pages=total_pages)
            logger.info(f"Saved i815 index cache to {CACHE_PATH}")
        else:
            logger.info("Index is partial; cache not saved")

    search_map = build_search_map(index)
    results = []
    try:
        with get_pg_connection(secrets) as conn:
            with conn.cursor() as cur:
                tables = find_raw_tables(cur)
                logger.info(f"Found {len(tables)} raw tables to process.")
                for name in candidates:
                    matches = search_map.get(name, [])
                    logger.info(f"'{name}': {len(matches)} matches")
                    if len(matches) == 1 and matches[0].get('url') and not is_synthesized_search_url(matches[0]['url']):
                        updates = apply_updates(
                            conn, cur, tables, name, matches[0]['url'],
                            dry_run=False, name_hanja=matches[0].get('name_hanja', ''),
                        )
                        logger.info(f"Applied updates for '{name}': {updates} rows modified")
                    results.append((name, matches))
    except psycopg2.Error as e:
        logger.error(f"Database error occurred: {e}")
        sys.exit(1)

    save_summary(results)


if __name__ == '__main__':
    main()
