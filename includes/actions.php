<?php
/**
 * includes/actions.php — AJAX 액션 핸들러들
 * 
 * 1. handle_action_analyze()     — 질의 의도 분석 및 DB 키워드 매핑
 * 2. handle_action_graph()       — Neo4j 지식그래프 탐색 및 사료 수집
 * 3. handle_action_pg_prefetch() — PostgreSQL 원천 사료 연동
 * 4. handle_action_explain()     — 답변 생성: 그래프 사실표 + 검색 기록, LLM 호출 한 번 (SSE / 동기)
 * 5. handle_action_node_detail() — 노드 원천 사료 실시간 상세 조회
 */

/**
 * [Action 1] 질의 의도 분석
 */
function handle_action_analyze() {
    $term = docent_sanitize_text($_POST['term'] ?? '', 180, false);
    $initial_focus = infer_focus($term);

    // 다국어 통합 Query Analyzer 프롬프트
    $system_prompt = "# Role\n"
                   . "당신은 '3.1 운동 역사 도슨트 시스템'의 다국어 질의 분석기(Query Analyzer)입니다.\n"
                   . "사용자의 질문이 어떤 언어로 들어오든 그 역사적 의도를 파악하고, 한국어 지식그래프(Graph DB) 검색에 필요한 핵심 데이터를 추출해야 합니다.\n\n"
                   . "# Objective\n"
                   . "입력된 [사용자 질의]를 분석하여 지정된 JSON 형식으로만 결과를 출력하십시오.\n"
                   . "이 JSON 데이터는 백엔드 시스템이 Neo4j 데이터베이스를 검색하는 변수로 직접 사용됩니다.\n\n"
                   . "# Rules\n"
                   . "1. [Translation & Intent]: 질문의 언어와 상관없이, 검색을 위한 핵심 의도는 반드시 자연스러운 한국어(analyzed_intent_ko)로 요약하십시오.\n"
                   . "2. [Entity Extraction for DB Search]: 지식그래프 검색의 조건절(WHERE)에 들어갈 핵심 명사(인명, 지명, 사건명, 기관명 등)를 "
                   . "반드시 역사적 맥락에 맞는 한국어(search_keywords)로 번역 및 추출하십시오. "
                   . "(예: 'Lee Dong-hwi' -> '이동휘', 'Suwon Sagang-ri' -> '수원 사강리')\n"
                   . "3. [Language Detection]: 최종 해설 단계에서의 언어 동기화를 위해, 사용자가 질문한 원본 언어(response_language)를 감지하여 기록하십시오. (예: 'ko', 'en', 'ja', 'zh')\n"
                   . "4. [Strict JSON Only]: 인사말, 마크다운 코드 블록(```json 등), 부연 설명 없이 오직 유효하고 파싱 가능한 JSON 객체 하나만 출력하십시오.\n\n"
                   . "# Output JSON Schema\n"
                   . "{\n"
                   . "  \"intent_type\": \"ENTITY_SEARCH | EVENT_RELATION | GENERAL_INFO\",\n"
                   . "  \"focus\": \"인물 | 장소 | 사건 | 문헌 | 종합\",\n"
                   . "  \"analyzed_intent_ko\": \"문장 형태의 한국어 요약 질의\",\n"
                   . "  \"search_keywords\": [\"keyword1\", \"keyword2\"],\n"
                   . "  \"response_language\": \"ko\"\n"
                   . "}";

    $search_strategy = docent_sanitize_text($_POST['search_strategy'] ?? '', 50, false);

    // analyze는 경량 분류이므로 짧은 타임아웃(10초)으로 실행하여 게이트웨이 504 타임아웃 차단
    try {
        $res = call_llm([
            ["role" => "system", "content" => $system_prompt],
            ["role" => "user", "content" => (string)$term]
        ], true, 500, 0.0, 0.8, 10);
    } catch (\Throwable $e) {
        error_log('Analyze fell back to local keywords: ' . $e->getMessage());
        $res = '';
    }
    
    $parsed = json_decode((string)$res, true);

    // Fallback: Gemini 호출 실패 또는 타임아웃 시 클라이언트 힌트 및 로컬 분석으로 즉시 정상 응답 복구
    if (!is_array($parsed) || empty($parsed['search_keywords'])) {
        $fallback_kws = [];
        if (preg_match_all('/([가-힣a-zA-Z0-9]{2,})/u', $term, $m)) {
            $fallback_kws = array_slice(array_unique($m[1]), 0, 5);
        }
        $new_intent = ($search_strategy !== '') ? $search_strategy : 'ENTITY_SEARCH';
        $new_keywords = !empty($fallback_kws) ? $fallback_kws : [$term];
        $new_focus = $initial_focus;
        $new_intent_ko = $term;
        $new_resp_lang = 'ko';
    } else {
        $new_intent = $parsed['intent_type'] ?? ($search_strategy ?: 'ENTITY_SEARCH');
        $new_keywords = $parsed['search_keywords'] ?? [$term];
        $new_focus = normalize_focus($parsed['focus'] ?? $initial_focus);
        $new_intent_ko = $parsed['analyzed_intent_ko'] ?? '검색어 기반 분석 수행';
        $new_resp_lang = $parsed['response_language'] ?? 'ko';
    }

    $new_keywords = array_values(array_unique(array_merge($new_keywords, expand_historical_synonyms($term))));

    $output = [
        "intent_type" => $new_intent,
        "search_keywords" => $new_keywords,
        "analyzed_intent_ko" => $new_intent_ko,
        "response_language" => $new_resp_lang,
        "intent" => $new_intent,
        "keywords" => $new_keywords,
        "focus" => $new_focus,
        "explanation" => $new_intent_ko,
        "token_usage" => docent_get_token_usage(),
    ];
    
    echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}

// ════════════════════════════════════════════════════════════
// GraphRAG 파이프라인 (Step 1-4)
// Vector 희석·Multi-hop 추론 실패 방지용 하이브리드 컨텍스트 주입기
// ════════════════════════════════════════════════════════════

/**
 * [Step 1] NER 기반 라우팅: 질의에서 인물명·지명·사건명 개체를 감지하고
 *          Graph DB 우선 탐색 여부를 결정한다.
 *
 * @param  string $query   사용자 원본 질의
 * @return array  [
 *   'entities'   => string[]  감지된 개체명 목록 (한국어 고유명사),
 *   'route_graph'=> bool      Graph 우선 탐색 여부,
 * ]
 */
function graphrag_detect_entities(string $query): array {
    $query = trim($query);
    if ($query === '') return ['entities' => [], 'route_graph' => false];

    // ── 1-A. 규칙 기반 빠른 감지 (LLM 호출 없이) ──
    // 한국인 인명 패턴: 2~4자 한글 (성씨 목록 앞에 붙은 경우)
    // '대장' is left out: "사건 대장" (the incident register) would make "사건" a person.
    static $person_suffixes = ['열사', '의사', '선생', '목사', '장군', '선생님'];
    static $known_persons   = [
        '유관순', '손병희', '이동휘', '한용운', '김구', '안창호', '이승만', '신채호',
        '박은식', '이회영', '윤봉길', '이봉창', '나석주', '안중근', '조소앙',
        '여운형', '조만식', '이상재', '김규식', '서재필', '이동녕', '이시영',
        '조인원', '김구응', '유중권', '유중무', '이소제', '홍일선',
        '이종일', '최린', '최남선', '이승훈', '오세창', '권동진', '길선주', '양전백',
        '이필주', '김병조', '백용성', '정춘수', '김창준', '신석구', '오화영', '임예환',
        '홍병기', '박희도', '나인협', '나용환', '홍기조', '이종훈', '박인호', '이갑성',
        '안세환', '곽권응', '윤원삼', '정일선', '황찬영', '박인관', '이만규', '윤자영',
        '박윤하', '박쾌인', '김원벽', '강기덕',
    ];
    static $place_keywords  = [
        '아우내', '병천', '제암리', '화성', '사강리', '송산', '수촌리', '천안',
        '서울', '경성', '평양', '의주', '선천', '간도', '연해주', '상해',
        '보성사', '태화관', '탑골공원', '파고다공원', '숭덕학교', '배재고보', '배재고등보통학교',
        '연희전문', '연희전문학교', '서문외교회', '서문외 교회', '남대문역', '남대문정거장',
        '안악', '해주', '삭주', '함흥', '진남포',
    ];

    $detected = [];

    // 역사적 동의어 사전 확장 매칭
    $syn_detected = expand_historical_synonyms($query);
    foreach ($syn_detected as $syn) {
        if (!in_array($syn, $detected, true)) {
            $detected[] = $syn;
        }
    }

    // 알려진 인물명 직접 매칭
    foreach ($known_persons as $p) {
        if (mb_strpos($query, $p) !== false) {
            $detected[] = $p;
        }
    }

    // 접미어 패턴으로 미지 인물명 추출 (예: "홍길동 열사")
    foreach ($person_suffixes as $sfx) {
        if (preg_match('/([가-힣]{2,4})\s*' . preg_quote($sfx, '/') . '/u', $query, $m)) {
            $candidate = trim($m[1]);
            if ($candidate !== '' && !in_array($candidate, $detected, true)) {
                $detected[] = $candidate;
            }
        }
    }

    // 지명 매칭
    foreach ($place_keywords as $pl) {
        if (mb_strpos($query, $pl) !== false && !in_array($pl, $detected, true)) {
            $detected[] = $pl;
        }
    }

    // 규칙으로 찾지 못한 이름은 graphrag_persons_in_question()이 그래프의 인물 이름으로 찾는다.
    // (예전의 LLM 보조 NER 호출은 답변마다 숨은 호출 한 번을 더해 없앴다.)
    $persons = array_values(array_filter($detected, fn($d) => in_array($d, $known_persons, true)
        || (bool)preg_match('/^[가-힣]{2,4}$/u', $d) && !in_array($d, $place_keywords, true) && !in_array($d, $syn_detected, true)));
    return [
        'entities'    => array_values(array_unique($detected)),
        'persons'     => array_values(array_unique($persons)),
        'route_graph' => !empty($detected),
    ];
}

/** Record citation keys ("raw_source_info-123") from a Neo4j list or client input; at most three. */
function docent_record_keys($value): array {
    if (is_object($value) && method_exists($value, 'toArray')) $value = $value->toArray();
    $keys = [];
    foreach ((array)$value as $key) {
        $key = trim((string)$key);
        if (preg_match('/^raw_[a-z_]+-\d+$/', $key) && !in_array($key, $keys, true)) $keys[] = $key;
        if (count($keys) >= 3) break;
    }
    return $keys;
}

/** The text line for a fetched record, in the format static/docent.js builds from a pg_prefetch row. */
function docent_pg_row_text(array $r): string {
    $parts = [];
    foreach ((array)($r['snippets'] ?? []) as $k => $v) if ($v !== '' && $v !== null) $parts[] = "{$k}: {$v}";
    return "[{$r['schema']}.{$r['table']}] node={$r['node_id']} rowid={$r['rowid']} :: " . implode('; ', $parts);
}

/** Per-query server-side timeout (seconds) for GraphRAG multi-hop lookups. */
const GRAPHRAG_QUERY_TIMEOUT_SEC = 8.0;

/**
 * Runs a read query with a server-side transaction timeout. Neo4j aborts the query when the
 * timeout passes and the client throws, so one slow query can no longer block the PHP request
 * until max_execution_time. Results are fully fetched inside the transaction.
 */
function graphrag_run_with_timeout(object &$client, string $cypher, array $params, float $timeout_sec): array {
    $config = \Laudis\Neo4j\Databags\TransactionConfiguration::default()->withTimeout($timeout_sec);
    try {
        return $client->readTransaction(
            static fn($tsx) => iterator_to_array($tsx->run($cypher, $params)),
            null,
            $config
        );
    } catch (\Throwable $e) {
        $client = get_neo4j(true);
        throw $e;
    }
}

/**
 * 인물 또는 장소 이름 하나에서 시작하는 한 단계 탐색: 그 인물이 관련 인물로 기록된 사건, 또는 사건명에
 * 그 장소가 들어 있는 사건과 관련 인물. 행: ['연관인물', '사건이름', '발생일자', '공통사건', '기준인물', '근거'].
 *
 * @param float|null $deadline  microtime(true) value after which no further query is started;
 *                              each query's timeout is also capped to the time remaining.
 */
function graphrag_run_multihop(object $client, string $entity_name, ?float $deadline = null): array {
    $entity_name = trim($entity_name);
    if ($entity_name === '') return [];

    // ── 직접 참여 사건 보완 (1-hop: 인물 → 사건) ──
    $cypher_direct = "
        MATCH (p:Person)-[r:P14_carried_out_by]-(e:Event)
        WHERE (p.명칭 = \$name OR p.name = \$name OR p.한글독음 = \$name)
        RETURN DISTINCT
            coalesce(r.sources, [])[0..2]                         AS 근거,
            COALESCE(p.명칭, p.name)                              AS 연관인물,
            COALESCE(e.사건명, e.제목, e.명칭, e.name)            AS 사건이름,
            e.날짜                                                AS 발생일자,
            '' AS 공통사건,
            \$name                                                AS 기준인물
        ORDER BY e.날짜 ASC
        LIMIT 15
    ";

    // ── 지명 기반 사건 탐색 (장소 개체인 경우) ──
    $cypher_place = "
        MATCH (e:Event)
        WHERE e.사건명 CONTAINS \$name OR e.제목 CONTAINS \$name OR e.명칭 CONTAINS \$name
        OPTIONAL MATCH (e)-[r:P14_carried_out_by]-(p:Person)
        RETURN
            coalesce(r.sources, [])[0..2]                         AS 근거,
            COALESCE(p.명칭, p.name, '(인물 미상)')               AS 연관인물,
            COALESCE(e.사건명, e.제목, e.명칭, e.name)            AS 사건이름,
            e.날짜                                                AS 발생일자,
            '' AS 공통사건,
            \$name                                                AS 기준인물
        ORDER BY e.날짜 ASC
        LIMIT 15
    ";

    $results = [];
    $seen    = [];

    // 예전의 3-hop(인물→공통 사건→다른 인물→사건)과 전문 색인 기준 개체 탐색은 뺐다: 유명 인물을 거쳐
    // 질문과 무관한 사건을 끌어와(허브 효과) 근거 예산만 차지했고, 평가에서 재현율을 올리지 못했다.
    $queries = [$cypher_direct, $cypher_place];
    foreach ($queries as $cypher) {
        $timeout = GRAPHRAG_QUERY_TIMEOUT_SEC;
        if ($deadline !== null) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 1.0) break; // time budget used up: keep what we have
            $timeout = min($timeout, $remaining);
        }
        try {
            $params = ['name' => $entity_name];
            $res = graphrag_run_with_timeout($client, $cypher, $params, $timeout);
        } catch (\Throwable $e) {
            error_log("GraphRAG multi-hop query failed for [{$entity_name}]: " . $e->getMessage());
            continue;
        }

        foreach ($res as $record) {
            $row = [
                '연관인물' => trim((string)($record->get('연관인물') ?? '')),
                '사건이름' => trim((string)($record->get('사건이름') ?? '')),
                '발생일자' => trim((string)($record->get('발생일자') ?? '')),
                '공통사건' => trim((string)($record->get('공통사건') ?? '')),
                '기준인물' => trim((string)($record->get('기준인물') ?? '')),
                '근거'     => docent_record_keys($record->get('근거')),
            ];

            // 의미 없는 행 스킵
            if ($row['사건이름'] === '' && $row['연관인물'] === '') continue;
            // DB 내부 ID 형태 노이즈 필터
            if (preg_match('/^[a-z0-9_]{10,}$/i', $row['사건이름'])) continue;

            $dedup_key = sha1($row['연관인물'] . '|' . $row['사건이름']);
            if (isset($seen[$dedup_key])) continue;
            $seen[$dedup_key] = true;

            $results[] = $row;
            if (count($results) >= 25) break 2;
        }
    }

    // 최종 반환 시 발생일자(날짜) 오름차순 정렬 (ORDER BY 발생일자 ASC)
    usort($results, 'graphrag_compare_by_date');

    return $results;
}

/** Sort rows ascending by 발생일자, pushing empty dates to the end. */
function graphrag_compare_by_date(array $a, array $b): int {
    $da = trim((string)($a['발생일자'] ?? ''));
    $db = trim((string)($b['발생일자'] ?? ''));
    if ($da === $db) return 0;
    if ($da === '') return 1;
    if ($db === '') return -1;
    return strcmp($da, $db);
}

/** At most this many incidents named in a question are expanded. */
const GRAPHRAG_INCIDENT_MAX = 3;

/** 질문(공백 제거)에 사건명 전체가 들어 있는 사건. 긴 이름부터. 이름을 대지 않은 질문은 사건 경로 없이 기록 검색으로 답한다. */
function graphrag_incidents_by_name(object $client, string $flat, float $timeout): array {
    return graphrag_run_with_timeout($client, "
        MATCH (e:Event)
        WITH e, coalesce(e.사건명, e.name) AS name
        WHERE name IS NOT NULL AND size(replace(name, ' ', '')) >= 6
          AND \$flat CONTAINS replace(name, ' ', '')
        RETURN e.id AS id, name, e.날짜 AS date
        ORDER BY size(name) DESC
        LIMIT 10", ['flat' => $flat], $timeout);
}

/**
 * Incidents the question names. An incident is named when its register name occurs in the question
 * (spaces ignored), whether quoted or not; names contained in a longer matched name are dropped.
 * For each incident the rows give the persons recorded for it, or the incident alone when none is
 * recorded, and the incidents the register marks as related. Each row carries record keys: the
 * records that attest the participation, else the source entries that document the incident.
 *
 * Without this route a question about a named incident reached the graph only through the place
 * and person names in it, which expand to incidents other than the one asked about.
 */
function graphrag_incident_rows(object $client, string $query, ?float $deadline = null): array {
    $flat = preg_replace('/\s+/u', '', $query);
    if (mb_strlen($flat) < 6) return [];
    $timeout = function () use ($deadline) {
        if ($deadline === null) return GRAPHRAG_QUERY_TIMEOUT_SEC;
        return min(GRAPHRAG_QUERY_TIMEOUT_SEC, $deadline - microtime(true));
    };
    try {
        if ($timeout() < 1.0) return [];
        $found = graphrag_incidents_by_name($client, $flat, $timeout());
    } catch (\Throwable $e) {
        error_log('GraphRAG incident lookup failed: ' . $e->getMessage());
        return [];
    }
    $incidents = [];
    foreach ($found as $rec) {
        $name = trim((string)$rec->get('name'));
        $key = preg_replace('/\s+/u', '', $name);
        foreach ($incidents as $kept) {
            if (mb_strpos($kept['key'], $key) !== false) continue 2;   // part of a longer name already kept
        }
        $incidents[] = ['id' => (string)$rec->get('id'), 'name' => $name, 'date' => trim((string)($rec->get('date') ?? '')), 'key' => $key];
        if (count($incidents) >= GRAPHRAG_INCIDENT_MAX) break;
    }

    $rows = [];
    foreach ($incidents as $inc) {
        if ($timeout() < 1.0) break;
        try {
            $res = graphrag_run_with_timeout($client, "
                MATCH (e:Event {id: \$id})
                OPTIONAL MATCH (d:Document)-[:P70_documents]->(e)
                WITH e, [x IN collect(DISTINCT d.원천테이블 + '-' + d.원천rowid) WHERE x IS NOT NULL][0..3] AS docs
                OPTIONAL MATCH (e)-[r:P14_carried_out_by]-(p:Person)
                WITH e, docs, p, r, any(s IN coalesce(r.sources, []) WHERE s STARTS WITH 'raw_event_info') AS in_register
                ORDER BY in_register DESC
                WITH e, docs, collect({person: coalesce(p.명칭, p.name), reading: coalesce(p.한글독음, p.한글명칭),
                                       sources: coalesce(r.sources, [])[0..2]})[0..30] AS people
                OPTIONAL MATCH (e)-[:관련사건]-(o:Event)
                RETURN docs, people,
                       collect(DISTINCT {name: coalesce(o.사건명, o.name), date: o.날짜})[0..3] AS related",
                ['id' => $inc['id']], $timeout());
        } catch (\Throwable $e) {
            error_log("GraphRAG incident expansion failed for [{$inc['name']}]: " . $e->getMessage());
            continue;
        }
        foreach ($res as $rec) {
            $docs = docent_record_keys($rec->get('docs'));
            $people = 0;
            $seen_people = [];
            // Persons the register lists for the incident come first (ORDER BY in_register). A Hanja name is
            // shown with its Hangul reading, and the Hanja and Hangul nodes of one person are counted once.
            foreach ((array)(is_object($rec->get('people')) ? $rec->get('people')->toArray() : $rec->get('people')) as $pp) {
                $pp = is_object($pp) && method_exists($pp, 'toArray') ? $pp->toArray() : (array)$pp;
                $person = trim((string)($pp['person'] ?? ''));
                if ($person === '') continue;
                $reading = trim((string)($pp['reading'] ?? ''));
                $key = $reading !== '' ? $reading : $person;
                if (isset($seen_people[$key])) continue;
                $seen_people[$key] = true;
                if ($reading !== '' && $reading !== $person && preg_match('/\p{Han}/u', $person)) $person = "{$person}({$reading})";
                if (++$people > 12) break;
                $keys = docent_record_keys($pp['sources'] ?? []);
                $rows[] = ['연관인물' => $person, '사건이름' => $inc['name'], '발생일자' => $inc['date'], '공통사건' => '',
                           '기준인물' => $inc['name'], '근거' => $keys ?: $docs, '유형' => 'incident'];
            }
            if ($people === 0) {
                $rows[] = ['연관인물' => '', '사건이름' => $inc['name'], '발생일자' => $inc['date'], '공통사건' => '',
                           '기준인물' => $inc['name'], '근거' => $docs, '유형' => 'incident'];
            }
            foreach ((array)(is_object($rec->get('related')) ? $rec->get('related')->toArray() : $rec->get('related')) as $oo) {
                $oo = is_object($oo) && method_exists($oo, 'toArray') ? $oo->toArray() : (array)$oo;
                $other = trim((string)($oo['name'] ?? ''));
                if ($other === '') continue;
                $rows[] = ['연관인물' => '', '사건이름' => $other, '발생일자' => trim((string)($oo['date'] ?? '')), '공통사건' => $inc['name'],
                           '기준인물' => $inc['name'], '근거' => $docs, '유형' => 'related'];
            }
        }
    }
    return array_slice($rows, 0, 20);
}

/** Hangul words of 3–4 syllables in the question, without particles: candidate person names. */
function graphrag_name_tokens(string $query): array {
    $tokens = [];
    foreach (preg_split('/[^가-힣]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        $w = preg_replace('/(?:으로|에서|에게|이란|란|과|와|의|은|는|이|가|을|를|도|로|에)$/u', '', $w);
        if (mb_strlen($w) >= 3 && mb_strlen($w) <= 4) $tokens[$w] = true;
    }
    return array_slice(array_keys($tokens), 0, 30);
}

/** Persons of the graph whose name is a word of the question (exact match, Hanja names by their reading). */
function graphrag_persons_in_question(object $client, string $query, float $timeout): array {
    $tokens = graphrag_name_tokens($query);
    if (!$tokens || $timeout < 1.0) return [];
    try {
        $res = graphrag_run_with_timeout($client, "
            MATCH (p:Person)
            WHERE p.명칭 IN \$tokens OR p.name IN \$tokens OR p.한글독음 IN \$tokens
            WITH coalesce(p.한글독음, p.명칭, p.name) AS name, count(*) AS n
            RETURN name ORDER BY n DESC LIMIT 3", ['tokens' => $tokens], $timeout);
    } catch (\Throwable $e) {
        error_log('GraphRAG person lookup failed: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($res as $rec) {
        $name = trim((string)$rec->get('name'));
        if ($name !== '' && in_array($name, $tokens, true)) $out[] = $name;
    }
    return $out;
}

/** Register record keys ("raw_event_info-<rowid>") of incidents, by register id. */
function docent_register_keys(array $event_ids): array {
    $event_ids = array_values(array_filter(array_map('strval', $event_ids), fn($x) => $x !== ''));
    if (!$event_ids || !($pdo = get_pg())) return [];
    try {
        $stmt = $pdo->prepare('SELECT rowid, "아이디" FROM raw_event_info WHERE "아이디" IN (' . implode(',', array_fill(0, count($event_ids), '?')) . ')');
        $stmt->execute($event_ids);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$rowid, $id]) $keys[(string)$id] = "raw_event_info-{$rowid}";
        return $keys;
    } catch (\Throwable $e) {
        error_log('register key lookup failed: ' . $e->getMessage());
        return [];
    }
}

/** At most this many incidents of a region are listed by name (the count covers all of them). */
const GRAPHRAG_TIMELINE_MAX = 40;

/**
 * The incidents of an administrative region the question names, in date order, with their number.
 *
 * A region is named when every word of its name ("전라북도 진안군") occurs in the question; the most
 * specific such region is used. Incidents are those placed in the region or in a region under it
 * (P7_took_place_at, P89_falls_within). This answers what record retrieval cannot: how many incidents
 * a county had and in what order, which needs every register entry of the county, not the top-ranked few.
 */
function graphrag_region_timeline(object $client, string $query, float $timeout): ?array {
    $flat = preg_replace('/\s+/u', '', $query);
    if ($timeout < 1.0 || mb_strlen($flat) < 4) return null;
    try {
        $res = graphrag_run_with_timeout($client, "
            MATCH (r:Place:행정구역)
            WITH r, coalesce(r.한글명칭, r.name) AS rn
            WHERE rn IS NOT NULL AND size(split(rn, ' ')) >= 2
              AND all(t IN split(rn, ' ') WHERE \$flat CONTAINS t)
            WITH r, rn ORDER BY size(split(rn, ' ')) DESC, size(rn) DESC LIMIT 1
            MATCH (e:Event)-[:P7_took_place_at]->(x:Place)
            WHERE x = r OR (x)-[:P89_falls_within*1..4]->(r)
            WITH r, e ORDER BY e.날짜, coalesce(e.사건명, e.name)
            WITH r, collect(DISTINCT e) AS evs
            RETURN coalesce(r.한글명칭, r.name) AS region, size(evs) AS total,
                   [x IN evs[0..\$max] | {id: x.id, name: coalesce(x.사건명, x.name), date: x.날짜}] AS items",
            ['flat' => $flat, 'max' => GRAPHRAG_TIMELINE_MAX], $timeout);
    } catch (\Throwable $e) {
        error_log('GraphRAG region timeline failed: ' . $e->getMessage());
        return null;
    }
    $rec = $res[0] ?? null;
    if (!$rec || (int)$rec->get('total') === 0) return null;
    $items = [];
    $raw = $rec->get('items');
    foreach ((array)(is_object($raw) && method_exists($raw, 'toArray') ? $raw->toArray() : $raw) as $it) {
        $it = is_object($it) && method_exists($it, 'toArray') ? $it->toArray() : (array)$it;
        $name = trim((string)($it['name'] ?? ''));
        if ($name === '') continue;
        $items[] = ['id' => (string)($it['id'] ?? ''), 'name' => $name, 'date' => trim((string)($it['date'] ?? '')), 'key' => ''];
    }
    $keys = docent_register_keys(array_column($items, 'id'));
    foreach ($items as &$it) $it['key'] = $keys[$it['id']] ?? '';
    unset($it);
    return ['region' => trim((string)$rec->get('region')), 'total' => (int)$rec->get('total'), 'items' => $items];
}

/**
 * What the graph knows about the question, without any LLM call:
 *   rows      incidents the question names (persons, related incidents) and incidents of the persons
 *             and places it names (graphrag_incident_rows, graphrag_run_multihop)
 *   persons   person names the question uses (known names, or words that are person names in the graph)
 *   timeline  incidents of the region the question names, when it names no incident (graphrag_region_timeline)
 * Computed by the narrative action in parallel with the graph view and passed to explain, or by explain itself.
 *
 * @return array ['rows' => array, 'entities' => string[], 'persons' => string[], 'timeline' => ?array]
 */
function graphrag_collect_rows(string $query): array {
    $empty = ['rows' => [], 'entities' => [], 'persons' => [], 'timeline' => null];
    try {
        $client = get_neo4j();
    } catch (\Throwable $dbErr) {
        error_log('GraphRAG: Neo4j connection failed — ' . $dbErr->getMessage());
        return $empty;
    }
    $t0 = microtime(true);
    $left = fn() => min(GRAPHRAG_QUERY_TIMEOUT_SEC, $t0 + 15.0 - microtime(true));

    $incident_rows = graphrag_incident_rows($client, $query, $t0 + 15.0);
    $incident_names = array_values(array_unique(array_map(fn($r) => $r['기준인물'], $incident_rows)));

    $ner = graphrag_detect_entities($query);
    $persons = array_values(array_unique(array_merge($ner['persons'], graphrag_persons_in_question($client, $query, $left()))));
    $entities = array_values(array_unique(array_merge($persons, $ner['entities'])));
    $timeline = $incident_rows ? null : graphrag_region_timeline($client, $query, $left());

    $all_rows = $incident_rows;
    foreach (array_slice($entities, 0, 3) as $entity) {
        if (microtime(true) - $t0 > 15.0) break;
        $all_rows = array_merge($all_rows, graphrag_run_multihop($client, $entity, $t0 + 15.0));
    }
    $dedup = [];
    $unique_rows = [];
    foreach ($all_rows as $r) {
        $key = sha1($r['연관인물'] . '|' . $r['사건이름'] . '|' . ($r['공통사건'] ?? '') . '|' . ($r['기준인물'] ?? ''));
        if (!isset($dedup[$key])) {
            $dedup[$key] = true;
            $unique_rows[] = $r;
        }
    }
    return ['rows' => array_slice($unique_rows, 0, 40),
            'entities' => array_values(array_unique(array_merge($incident_names, $entities))),
            'persons' => $persons,
            'timeline' => $timeline];
}

/**
 * The graph's answer material as short lines ([그래프 사실표]): one line per incident with its date,
 * recorded persons, related incidents and record keys; one line per person the question names with the
 * incidents the person is recorded for (or none); the incidents of a named region in date order.
 * A person the question names but the register does not list for a named incident is stated as such:
 * the graph, not the model, tells that the premise is unsupported.
 */
function docent_graph_facts(array $collected, string $lang): string {
    $ko = $lang === 'ko';
    $L = $ko
        ? ['head' => '[그래프 사실표]', 'inc' => '사건', 'persons' => '관련 인물', 'none' => '관련 인물 기록 없음', 'rel' => '관련 사건',
           'src' => '근거', 'absent' => '질문의 인물 중 관련 인물로 기록되지 않음', 'person' => '인물', 'pevents' => '관련 인물로 기록된 사건',
           'pnone' => '그래프에서 관련 인물로 연결된 사건을 찾지 못함', 'place' => '사건명에 이 지명이 든 사건', 'region' => '지역', 'count' => '사건 대장의 사건 %d건 (날짜순%s)',
           'more' => ', 앞의 %d건만 표시']
        : ['head' => '[Graph facts]', 'inc' => 'Incident', 'persons' => 'related persons', 'none' => 'no related person recorded', 'rel' => 'related incidents',
           'src' => 'records', 'absent' => 'persons in the question not recorded as related persons', 'person' => 'Person', 'pevents' => 'recorded as a related person in',
           'pnone' => 'no incident found in the graph with this person as a related person', 'place' => 'incidents whose name contains this place', 'region' => 'Region',
           'count' => '%d incidents in the register (in date order%s)', 'more' => ', first %d shown'];
    $q = fn($name) => $ko ? "「{$name}」" : "'{$name}'";
    $rows = $collected['rows'] ?? [];
    $persons = array_values(array_filter((array)($collected['persons'] ?? [])));
    $lines = [];

    // Incidents the question names.
    $incidents = [];
    foreach ($rows as $r) {
        $kind = $r['유형'] ?? '';
        if ($kind !== 'incident' && $kind !== 'related') continue;
        $base = $kind === 'related' ? (string)$r['공통사건'] : (string)$r['사건이름'];
        if ($base === '') continue;
        $incidents[$base] ??= ['date' => '', 'persons' => [], 'related' => [], 'keys' => []];
        $inc = &$incidents[$base];
        if ($kind === 'incident') {
            $inc['date'] = $inc['date'] ?: (string)$r['발생일자'];
            if ($r['연관인물'] !== '') $inc['persons'][] = $r['연관인물'];
            foreach (docent_record_keys($r['근거'] ?? []) as $k) if (count($inc['keys']) < 4 && !in_array($k, $inc['keys'], true)) $inc['keys'][] = $k;
        } else {
            $inc['related'][] = $q($r['사건이름']) . ($r['발생일자'] !== '' ? "({$r['발생일자']})" : '');
        }
        unset($inc);
    }
    foreach ($incidents as $name => $inc) {
        $line = "{$L['inc']} " . $q($name) . ($inc['date'] !== '' ? " ({$inc['date']})" : '')
              . ' · ' . ($inc['persons'] ? "{$L['persons']}: " . implode(', ', array_unique($inc['persons'])) : $L['none']);
        if ($inc['related']) $line .= " · {$L['rel']}: " . implode(', ', array_unique($inc['related']));
        if ($inc['keys']) $line .= " · {$L['src']}: " . implode(', ', $inc['keys']);
        $recorded = implode(' ', $inc['persons']);
        // The incident route lists at most 12 persons; a longer list may leave out a person who is recorded.
        $absent = count($inc['persons']) < 12 ? array_filter($persons, fn($p) => mb_strpos($recorded, $p) === false) : [];
        if ($absent) $line .= " · {$L['absent']}: " . implode(', ', $absent);
        $lines[] = $line;
    }

    // Persons and places the question names.
    $by_anchor = [];
    foreach ($rows as $r) {
        if (in_array($r['유형'] ?? '', ['incident', 'related'], true) || ($r['사건이름'] ?? '') === '') continue;
        $by_anchor[(string)$r['기준인물']][(string)$r['사건이름']] ??= ['date' => (string)$r['발생일자'], 'persons' => [], 'keys' => []];
        $ev = &$by_anchor[(string)$r['기준인물']][(string)$r['사건이름']];
        if (($r['연관인물'] ?? '') !== '' && $r['연관인물'] !== '(인물 미상)' && $r['연관인물'] !== $r['기준인물']) $ev['persons'][] = $r['연관인물'];
        foreach (docent_record_keys($r['근거'] ?? []) as $k) if (count($ev['keys']) < 2 && !in_array($k, $ev['keys'], true)) $ev['keys'][] = $k;
        unset($ev);
    }
    foreach ($persons as $person) {
        $events = $by_anchor[$person] ?? [];
        unset($by_anchor[$person]);
        if (!$events) { $lines[] = "{$L['person']} " . $q($person) . ": {$L['pnone']}"; continue; }
        uasort($events, fn($a, $b) => graphrag_compare_by_date(['발생일자' => $a['date']], ['발생일자' => $b['date']]));
        $parts = [];
        foreach (array_slice($events, 0, 8, true) as $name => $ev) {
            $parts[] = $q($name) . ($ev['date'] !== '' ? "({$ev['date']})" : '') . ($ev['keys'] ? ' [' . implode(', ', $ev['keys']) . ']' : '');
        }
        $lines[] = "{$L['person']} " . $q($person) . " {$L['pevents']}: " . implode('; ', $parts);
    }
    foreach ($by_anchor as $place => $events) {
        if ($place === '') continue;
        uasort($events, fn($a, $b) => graphrag_compare_by_date(['발생일자' => $a['date']], ['발생일자' => $b['date']]));
        $parts = [];
        foreach (array_slice($events, 0, 8, true) as $name => $ev) {
            $who = array_slice(array_unique($ev['persons']), 0, 4);
            $parts[] = $q($name) . ($ev['date'] !== '' ? "({$ev['date']})" : '') . ($who ? ' ' . implode(', ', $who) : '')
                     . ($ev['keys'] ? ' [' . implode(', ', $ev['keys']) . ']' : '');
        }
        $lines[] = $q($place) . " {$L['place']}: " . implode('; ', $parts);
    }

    // The region the question names.
    $tl = $collected['timeline'] ?? null;
    if (is_array($tl) && !empty($tl['items'])) {
        $shown = count($tl['items']);
        $more = $shown < (int)$tl['total'] ? sprintf($L['more'], $shown) : '';
        $lines[] = "{$L['region']} " . $q((string)$tl['region']) . ': ' . sprintf($L['count'], (int)$tl['total'], $more);
        foreach ($tl['items'] as $i => $it) {
            $lines[] = '  ' . ($i + 1) . '. ' . ($it['date'] !== '' ? "{$it['date']} " : '') . $q($it['name']) . ($it['key'] !== '' ? " [{$it['key']}]" : '');
        }
    }
    return $lines ? $L['head'] . "\n" . implode("\n", $lines) : '';
}

/** Record keys the graph facts cite, in order of first mention. */
function docent_graph_record_keys(string $graph_block): array {
    preg_match_all('/\braw_[a-z_]+-\d+\b/', $graph_block, $m);
    return array_values(array_unique($m[0]));
}

/**
 * Map internal "<table>-<rowid>" keys anywhere in assembled evidence (both [Graph facts] and
 * <SOURCE_EVIDENCE>) to official archive source IDs, and map incident titles to event record keys.
 *
 * @return array ['sources' => array<string,string>, 'incidents' => array<string,string>]
 */
function docent_context_source_ids(string $context_str): array {
    $empty = ['sources' => [], 'incidents' => []];
    if ($context_str === '' || !preg_match_all('/\b(raw_[a-z_]+)-(\d+)\b/', $context_str, $m, PREG_SET_ORDER)) {
        return $empty;
    }
    $pdo = get_pg();
    if (!$pdo) return $empty;
    $by_table = [];
    foreach ($m as $hit) {
        $tbl = $hit[1];
        $rid = (int)$hit[2];
        if (isset(DOCENT_SOURCE_ID_COLUMNS[$tbl]) && $rid > 0) {
            $by_table[$tbl][$rid] = true;
        }
    }
    $sources = [];
    $incidents = [];
    foreach ($by_table as $tbl => $rids) {
        $col = DOCENT_SOURCE_ID_COLUMNS[$tbl];
        $placeholders = implode(',', array_fill(0, count($rids), '?'));
        $extra_col = $tbl === 'raw_event_info' ? ', "사건명" AS title' : '';
        try {
            $stmt = $pdo->prepare("SELECT rowid, \"{$col}\" AS sid{$extra_col} FROM \"{$tbl}\" WHERE rowid IN ({$placeholders})");
            $stmt->execute(array_keys($rids));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = "{$tbl}-{$row['rowid']}";
                $sid = trim((string)($row['sid'] ?? ''));
                if ($sid !== '') $sources[$key] = $sid;
                if ($tbl === 'raw_event_info') {
                    $title = trim((string)($row['title'] ?? ''));
                    if (mb_strlen($title) >= 6) $incidents[$title] = $key;
                }
            }
        } catch (\Throwable $e) {
            error_log("source_id map lookup failed for {$tbl}: " . $e->getMessage());
        }
    }
    return ['sources' => $sources, 'incidents' => $incidents];
}

/**
 * [Action] 서사 경로만 따로 계산합니다. 클라이언트가 graph와 동시에 호출하고,
 * explain 요청에 결과를 넘겨 해설 단계의 그래프 재조회를 없앱니다.
 */
function handle_action_narrative() {
    $term = docent_sanitize_text($_POST['term'] ?? '', 180, false);
    $t0 = microtime(true);
    $collected = $term !== '' ? graphrag_collect_rows($term) : ['rows' => [], 'entities' => []];
    error_log(sprintf('[Docent][timing] narrative action %.2fs (%d rows)', microtime(true) - $t0, count($collected['rows'])));
    echo json_encode($collected, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}

// ════════════════════════════════════════════════════════════

/**
 * Extract an explicit historical year/month bound for audit and prompt use.
 * The current graph stores dates as event properties, so unsupported temporal
 * predicates must not be silently inferred from relationship structure.
 */
function extract_temporal_constraint(string $query): ?array {
    if (preg_match('/(?<!\d)(18|19|20)\d{2}(?:\s*년)?\s*(\d{1,2})?\s*(?:월)?/u', $query, $m)) {
        return [
            'year' => (int)substr($m[0], 0, 4),
            'month' => isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null,
        ];
    }
    return null;
}

/**
 * Text-to-Cypher: 사용자 자연어 질의를 Neo4j Cypher 쿼리로 변환
 */
function generate_text_to_cypher(string $query): string {
    $query = trim($query);
    if ($query === '' || mb_strlen($query) < 2) return '';

    try {
        $temporal = extract_temporal_constraint($query);
        $prompt_query = $query;
        if ($temporal !== null) {
            $month_text = $temporal['month'] !== null
                ? " {$temporal['month']}월"
                : '';
            $prompt_query .= "\n\n[명시적 시간 조건] {$temporal['year']}년{$month_text} 조건을 "
                . "사건 날짜 속성(e.날짜/발생일자)에 반드시 반영하십시오. "
                . "날짜가 없는 노드는 시간 조건을 만족한다고 추정하지 마십시오.";
        }
        $prompt = get_text_to_cypher_prompt($prompt_query);
        $raw = call_llm([
            ['role' => 'system', 'content' => $prompt['system']],
            ['role' => 'user', 'content' => $prompt['user']]
        ], false, 4096, 0.0, 0.8, 30);

        if (!is_string($raw) || trim($raw) === '') return '';

        // 마크다운 백틱 및 공백 제거
        $cypher = preg_replace('/^```(?:cypher)?\s*|\s*```$/i', '', trim($raw));
        $cypher = trim($cypher);

        // 단일 끝 세미콜론만 허용하고, 다중 쿼리·주석·비허용 프로시저는 거부합니다.
        $cypher = preg_replace('/;\s*$/', '', $cypher);
        if (strpos($cypher, ';') !== false
            || preg_match('/\/\/|\/\*/', $cypher)
            || preg_match('/\bCALL\s+(?!db\.index\.fulltext\.queryNodes\b)/i', $cypher)) {
            error_log('Text-to-Cypher rejected multiple statements, comments, or unsafe procedure: ' . substr($cypher, 0, 100));
            return '';
        }

        // 비한정 가변 홉([*]) 그래프 탐색 과부하 방지 (최대 3-hop 안전 한정)
        $cypher = preg_replace('/-\[\*\]-/i', '-[*1..3]-', $cypher);

        // 보안 가드레일: 읽기 전용 쿼리 확인
        if (!preg_match('/^\s*(MATCH|OPTIONAL\s+MATCH|WITH|CALL)\b/i', $cypher)) {
            error_log('Text-to-Cypher rejected non-read-only query: ' . substr($cypher, 0, 100));
            return '';
        }

        // 파괴적 키워드 차단
        if (preg_match('/\b(DELETE|DETACH|CREATE|MERGE|SET|REMOVE|DROP|LOAD\s+CSV)\b/i', $cypher)) {
            error_log('Text-to-Cypher rejected unsafe mutation query: ' . substr($cypher, 0, 100));
            return '';
        }

        // ORDER BY 보장: 최종 반환 시 시간순 정렬 보장
        if (!preg_match('/\bORDER\s+BY\b/i', $cypher)) {
            $order_target = '';
            if (preg_match('/\b발생일자\b/u', $cypher)) {
                $order_target = '발생일자 ASC';
            } elseif (preg_match('/\be\.날짜\b/u', $cypher)) {
                $order_target = 'e.날짜 ASC';
            } elseif (preg_match('/\btarget_e\.날짜\b/u', $cypher)) {
                $order_target = 'target_e.날짜 ASC';
            }
            if ($order_target !== '') {
                if (preg_match('/\bLIMIT\s+(\d+)\b/i', $cypher, $lm)) {
                    $cypher = preg_replace('/\bLIMIT\s+\d+\b/i', "ORDER BY {$order_target} LIMIT {$lm[1]}", $cypher);
                } else {
                    $cypher .= " ORDER BY {$order_target}";
                }
            }
        }

        // LIMIT 30 보장
        if (!preg_match('/\bLIMIT\s+\d+\b/i', $cypher)) {
            $cypher .= ' LIMIT 30';
        }

        error_log(sprintf(
            "[Docent][Text-to-Cypher] generated query for '%s':\n%s",
            $query,
            $cypher
        ));
        return $cypher;
    } catch (\Throwable $e) {
        error_log('Text-to-Cypher generation failed: ' . $e->getMessage());
        return '';
    }
}

function _add_scalar_node(array &$nodes, string $raw_id, string $icon, array $labels, string $type, string $color, array $props): string {
    $nid = 'n' . substr(sha1($raw_id), 0, 12);
    if (!isset($nodes[$nid])) {
        $nodes[$nid] = [
            "id" => $nid,
            "label" => "{$icon}\n" . mb_substr($raw_id, 0, 20),
            "raw_id" => $raw_id,
            "labels" => $labels,
            "type" => $type,
            "props" => $props,
            "aliases" => [],
            "color" => ["background" => $color, "border" => $color, "highlight" => ["background" => $color, "border" => "#333"]],
            "shape" => "box",
            "font" => ["color" => "#fff", "size" => 14, "multi" => true],
            "borderWidth" => 2, "shadow" => true,
        ];
    }
    return $nid;
}

/**
 * Text-to-Cypher 동적 쿼리 실행 및 결과 추출
 */
function execute_dynamic_cypher(&$client, string $cypher, array &$nodes, array &$edges, array &$evidences, array &$prefetch_names, array &$found_candidates): int {
    if (empty($cypher)) return 0;

    error_log("[Docent][Neo4j] executing dynamic Cypher:\n" . $cypher);
    try {
        $res = graphrag_run_with_timeout($client, $cypher, [], GRAPHRAG_QUERY_TIMEOUT_SEC);
    } catch (\Throwable $e) {
        error_log('Neo4j dynamic cypher execution error: ' . $e->getMessage() . ' for query: ' . $cypher);
        return 0;
    }

    $count = 0;
    foreach ($res as $record) {
        $count++;
        $record_data = [];

        // Record 컬럼 순회
        foreach ($record as $key => $val) {
            $record_data[$key] = $val;

            // 만약 Node 객체라면
            if (is_object($val) && method_exists($val, 'getProperties')) {
                $labels = method_exists($val, 'getLabels') ? $val->getLabels() : [];
                $nid = add_node_to_map($nodes, $val, $labels);
                if ($nid) {
                    $raw_id = $nodes[$nid]['raw_id'] ?? $nid;
                    $found_candidates[(string)$raw_id] = 6.0;
                    $prefetch_names[] = (string)$raw_id;
                }
            }
            // 만약 Relationship 객체라면
            elseif (is_object($val) && method_exists($val, 'getType')) {
                $start = method_exists($val, 'getStartNodeElementId') ? $val->getStartNodeElementId() : null;
                $end = method_exists($val, 'getEndNodeElementId') ? $val->getEndNodeElementId() : null;
                $rel_type = $val->getType();
                if ($start && $end) {
                    $edges[] = [
                        "from" => 'n' . substr(sha1((string)$start), 0, 12),
                        "to" => 'n' . substr(sha1((string)$end), 0, 12),
                        "type" => $rel_type,
                        "label" => _get_rel_label($rel_type)
                    ];
                }
            }
        }

        // Few-shot 예시처럼 Scalar Alias 컬럼들로 반환된 경우 추출
        $person_name = '';
        $event_name = '';
        $place_name = '';
        $date_str = '';
        $desc_str = '';

        foreach ($record_data as $k => $v) {
            if (!is_scalar($v) || $v === null) continue;
            $v_str = trim((string)$v);
            if ($v_str === '') continue;

            $k_lower = mb_strtolower((string)$k);
            $k_clean = preg_replace('/^[a-z0-9_]+\./i', '', $k_lower);

            if (in_array($k_lower, ['연관인물', '인물명', '인물', 'person', 'actor', 'p.명칭', 'p.name', 'anchor.명칭'], true) ||
                ($k_clean === '명칭' && !str_starts_with($k_lower, 'e.') && !str_starts_with($k_lower, 'loc.') && !str_starts_with($k_lower, 'place.')) ||
                $k_lower === 'p.명칭') {
                $person_name = $v_str;
            } elseif (in_array($k_lower, ['사건이름', '사건명', '사건', 'event', 'title', 'e.사건명', 'e.title', 'e.명칭', 'e.name'], true) ||
                $k_clean === '사건명' || $k_clean === '사건이름') {
                $event_name = $v_str;
            } elseif (in_array($k_lower, ['발생지역', '관련장소', '장소', '지역', 'place', 'loc', 'location', 'loc.명칭', 'loc.name'], true)) {
                $place_name = $v_str;
            } elseif (in_array($k_lower, ['발생일자', '발생일', '일자', '날짜', 'date', 'e.날짜', 'target_e.날짜'], true) ||
                $k_clean === '날짜' || $k_clean === '일자' || $k_clean === '발생일자') {
                $date_str = $v_str;
            } elseif (in_array($k_lower, ['인물설명', '사건설명', '설명', 'description', 'desc'], true)) {
                $desc_str = $v_str;
            }
        }

        $p_nid = null; $e_nid = null; $l_nid = null;

        if ($person_name !== '') {
            $p_nid = _add_scalar_node($nodes, $person_name, "👤", ['Person', '인물'], '인물', "#2563EB",
                ['명칭' => $person_name, 'name' => $person_name, 'description' => $desc_str]);
            $found_candidates[$person_name] = 6.0;
            $prefetch_names[] = $person_name;
        }

        if ($event_name !== '') {
            $e_nid = _add_scalar_node($nodes, $event_name, "🔥", ['Event', '사건'], '사건', "#DC2626",
                ['사건명' => $event_name, 'title' => $event_name, '날짜' => $date_str]);
            $found_candidates[$event_name] = 6.0;
            $prefetch_names[] = $event_name;
        }

        if ($place_name !== '') {
            $l_nid = _add_scalar_node($nodes, $place_name, "📍", ['Place', '장소'], '장소', "#16A34A",
                ['명칭' => $place_name, 'name' => $place_name]);
            $found_candidates[$place_name] = 5.0;
            $prefetch_names[] = $place_name;
        }

        // 가족 관계 인물 추출 (배열, 객체, 스칼라 모두 지원)
        $family_names = [];
        foreach ($record_data as $k => $v) {
            $k_lower = mb_strtolower((string)$k);
            if (in_array($k_lower, ['관련가족', '가족', '가족인물', '부모', 'family', 'parent', 'relative'], true)) {
                if (is_array($v)) {
                    foreach ($v as $f_item) {
                        if (is_scalar($f_item) && trim((string)$f_item) !== '') $family_names[] = trim((string)$f_item);
                    }
                } elseif (is_object($v) && method_exists($v, 'toArray')) {
                    foreach ($v->toArray() as $f_item) {
                        if (is_scalar($f_item) && trim((string)$f_item) !== '') $family_names[] = trim((string)$f_item);
                    }
                } elseif (is_scalar($v) && trim((string)$v) !== '') {
                    $family_names[] = trim((string)$v);
                }
            }
        }

        // 엣지 생성
        if ($p_nid && $e_nid) {
            $edges[] = ["from" => $p_nid, "to" => $e_nid, "type" => "P14_carried_out_by", "label" => "수행/참여"];
        }
        if ($e_nid && $l_nid) {
            $edges[] = ["from" => $e_nid, "to" => $l_nid, "type" => "P7_took_place_at", "label" => "발생 장소"];
        }
        if ($p_nid && $l_nid && !$e_nid) {
            $edges[] = ["from" => $p_nid, "to" => $l_nid, "type" => "ACTIVATED_AT", "label" => "활동지"];
        }

        // 가족 노드 및 관계 생성
        foreach (array_unique($family_names) as $f_name) {
            if ($f_name === '' || $f_name === $person_name) continue;
            $f_nid = _add_scalar_node($nodes, $f_name, "👤", ['Person', '인물'], '인물', "#2563EB",
                ['명칭' => $f_name, 'name' => $f_name, 'description' => "{$person_name}의 가족/혈연"]);
            $found_candidates[$f_name] = 6.0;
            $prefetch_names[] = $f_name;
            if ($p_nid) {
                $edges[] = ["from" => $p_nid, "to" => $f_nid, "type" => "P152_has_parent", "label" => "가족/혈연"];
            }
            if ($e_nid) {
                $edges[] = ["from" => $f_nid, "to" => $e_nid, "type" => "P14_carried_out_by", "label" => "수행/참여"];
            }
            add_fact_evidence($evidences, 'family', [
                $person_name,
                $f_name,
                '가족관계 (P152_has_parent)',
                $event_name ?: '3·1운동'
            ], [
                "doc" => "[가족 관계] {$person_name} - {$f_name}",
                "quote" => "{$person_name}과(와) {$f_name}의 가족 관계가 지식그래프에 기록되어 있음.",
                "concept" => (string)$person_name,
                "text" => "3.1운동 지식그래프 가족 온톨로지 연계:\n인물: {$person_name}\n가족/혈연: {$f_name}\n관련 사건: " . ($event_name ?: '3·1운동')
            ], 65);
        }

        // 지식그래프 다중 홉 탐색 증거(Evidence) 기록 생성
        $fact_parts = [];
        if ($person_name) $fact_parts[] = "인물: {$person_name}";
        if ($event_name) $fact_parts[] = "사건: {$event_name}";
        if ($place_name) $fact_parts[] = "지역/장소: {$place_name}";
        if ($date_str) $fact_parts[] = "일자: {$date_str}";
        if ($desc_str) $fact_parts[] = "내용: {$desc_str}";

        if (!empty($fact_parts)) {
            $fact_title = $event_name ?: ($person_name ?: '지식그래프 탐색 결과');
            $fact_summary = implode(" | ", $fact_parts);
            add_fact_evidence($evidences, 'dynamic_cypher', [
                $person_name ?: $fact_title,
                $event_name ?: '',
                $place_name ?: '',
                $date_str ?: ''
            ], [
                "doc" => "[지식그래프 동적 탐색] {$fact_title}",
                "quote" => $fact_summary,
                "concept" => (string)($person_name ?: $event_name ?: '지식그래프'),
                "text" => "3.1운동 지식그래프 온톨로지 연계 결과:\n" . implode("\n", $fact_parts)
            ], 60);
        }
    }

    error_log("[Docent][Neo4j] dynamic Cypher returned {$count} record(s)");
    return $count;
}

/**
 * [Action 2] Neo4j 지식망 및 증거 탐색
 */
function handle_action_graph() {
    $term = docent_sanitize_text($_POST['term'] ?? '', 180, false);
    $intent_ko = docent_sanitize_text($_POST['intent_ko'] ?? '', 200, false);
    $keywords = docent_decode_json_array('keywords', 20, 180);
    if (empty($keywords)) $keywords = [$term];
    $keywords = array_values(array_filter(array_map(fn($kw) => docent_sanitize_text($kw, 180, false), $keywords)));
    if (empty($keywords)) $keywords = [$term];
    
    $client = get_neo4j();
    $nodes = [];
    $edges = [];
    $evidences = [];
    $found_candidates = [];
    $prefetch_names = [];

    // ── 1. Text-to-Cypher 동적 쿼리 생성 및 실행 ──
    $cypher_query_target = ($intent_ko !== '') ? $intent_ko : $term;
    $generated_cypher = '';
    $cypher_count = 0;

    if ($cypher_query_target !== '') {
        $generated_cypher = generate_text_to_cypher($cypher_query_target);
        if ($generated_cypher !== '') {
            $cypher_count = execute_dynamic_cypher($client, $generated_cypher, $nodes, $edges, $evidences, $prefetch_names, $found_candidates);
        } else {
            error_log("[Docent][Text-to-Cypher] no executable query generated for: " . $cypher_query_target);
        }
    }
    
    static $graph_stopwords = [
        '시위', '만세', '만세시위', '만세운동', '독립만세', '독립운동', '운동',
        '과정', '배경', '사건', '전개', '역사', '활동', '내용', '결과',
        '영향', '의의', '기록', '사료', '원인', '설명', '관계', '인물',
        '장소', '지역', '단체', '조직', '관련', '조사', '보고', '개요',
        '3.1운동', '3·1운동', '삼일운동', '3.1', '3·1',
        '장터', '장터시위', '독립선언', '독립선언서', '선언서', '집회',
        '현황', '상황', '모습', '이유', '어떻게', '무엇', '누구', '언제',
        '어디', '대해', '대한', '통해', '통한', '당시', '이후', '이전',
        '알려줘', '설명해줘', '알고싶어', '알려주세요', '설명해주세요'
    ];

    static $broad_regions = [
        '수원', '서울', '경성', '경기', '경기도', '충남', '충북', '충청도',
        '전남', '전북', '전라도', '경남', '경북', '경상도', '강원', '강원도',
        '황해', '황해도', '평남', '평북', '평안도', '함남', '함북', '함경도'
    ];

    $specific_candidates = [];
    $general_candidates = [];

    foreach (array_merge($keywords, [$term]) as $cand) {
        $cand = trim((string)$cand);
        if ($cand === '') continue;
        $cand = preg_replace('/(3[·\.\s]*1\s*운동|삼일\s*운동|독립\s*운동|만세\s*운동|\b\d+운동)/u', ' ', $cand);
        $tokens = preg_split('/[\s\.,\?!~]+/u', $cand);
        $meaningful_tokens = [];
        foreach ($tokens as $tk) {
            $tk_clean = preg_replace('/(의|은|는|이|가|을|를|과|와|도|에서|에게|으로|로)$/u', '', trim($tk));
            if (mb_strlen($tk_clean) >= 2 && !in_array($tk_clean, $graph_stopwords, true)) {
                $meaningful_tokens[] = $tk_clean;
            }
        }
        foreach ($meaningful_tokens as $mt) {
            if (in_array($mt, $broad_regions, true)) {
                $general_candidates[] = $mt;
            } else {
                $specific_candidates[] = $mt;
            }
        }
    }

    $specific_candidates = array_values(array_unique(array_merge($specific_candidates, expand_historical_synonyms(array_merge($keywords, [$term])))));
    $general_candidates = array_values(array_unique($general_candidates));

    if (!empty($specific_candidates)) {
        $expanded_keywords = $specific_candidates;
    } elseif (!empty($general_candidates)) {
        $expanded_keywords = $general_candidates;
    } else {
        $expanded_keywords = [$term];
    }

    // ── 2. 동적 쿼리 결과가 적을 경우 Fulltext 인덱스 검색 보완/Fallback ──
    $search_query = "
        CALL db.index.fulltext.queryNodes('namesIndex', \$term) YIELD node, score
        WHERE score >= 2.0
        RETURN DISTINCT node as n, labels(node) as labels, score
        ORDER BY score DESC
        LIMIT 15
    ";

    $fallback_search_query = "
        MATCH (n)
        WHERE any(k IN ['명칭','한글독음','한글명칭','제목','사건명','id','name','title','uid'] 
                  WHERE n[k] IS NOT NULL AND toLower(toString(n[k])) CONTAINS toLower(\$term))
        RETURN DISTINCT n, labels(n) as labels
        LIMIT 15
    ";

    // 동적 쿼리에서 이미 풍부한 결과를 얻었더라도 키워드 노드들을 함께 보완 검색
    // A high-yield but misclassified Cypher result is still possible. Always
    // verify specific extracted entities through fulltext; use the fallback
    // path both for empty results and as an independent router cross-check.
    if ($cypher_count < 5 || !empty($specific_candidates)) {
        foreach ($expanded_keywords as $kw) {
            if (empty($kw)) continue;
            $escaped_kw = docent_escape_lucene($kw);
            if ($escaped_kw === '') continue;
            try {
                $res1 = $client->run($search_query, ['term' => $escaped_kw]);
            } catch (\Throwable $fulltextError) {
                $res1 = $client->run($fallback_search_query, ['term' => $kw]);
            }
            
            foreach ($res1 as $record) {
                $node = $record->get('n');
                $labels_iterable = $record->get('labels');
                
                $nid = add_node_to_map($nodes, $node, $labels_iterable);
                if (!$nid) continue;
                $props = $nodes[$nid]['props'] ?? [];
                $labels = $nodes[$nid]['labels'] ?? [];
                $node_id = $nodes[$nid]['raw_id'] ?? 'unknown';
                $rec_score = 1.0;
                try {
                    if (isset($record['score'])) {
                        $rec_score = (float)$record['score'];
                    } elseif (method_exists($record, 'get')) {
                        $rec_score = (float)$record->get('score');
                    }
                } catch (\Throwable $scErr) {}
                $found_candidates[(string)$node_id] = max($found_candidates[(string)$node_id] ?? 0.0, $rec_score);

                if (in_array('Thesaurus', $labels)) {
                    add_fact_evidence($evidences, 'node', [
                        (string)$node_id,
                        (string)($props['description'] ?? $props['설명'] ?? ''),
                        (string)($props['category'] ?? '')
                    ], [
                        "doc" => "[시소러스] " . (string)($props['name'] ?? $node_id),
                        "quote" => mb_substr((string)($props['description'] ?? $props['설명'] ?? ''), 0, 500),
                        "concept" => (string)($props['name'] ?? $node_id),
                        "text" => "분류: " . (string)($props['category'] ?? '') . "\n설명: " . mb_substr((string)($props['description'] ?? $props['설명'] ?? ''), 0, 1000)
                    ], 40);
                } elseif (in_array('인물', $labels) || in_array('Person', $labels)) {
                    $p_name = (string)($props['명칭'] ?? $props['name'] ?? $node_id);
                    $p_reading = (string)($props['한글독음'] ?? '');
                    $p_desc = (string)($props['설명'] ?? $props['description'] ?? '');
                    $title_str = ($p_reading && $p_name !== $p_reading) ? "{$p_name} ({$p_reading})" : $p_name;
                    $text_lines = ["인물: {$title_str}"];
                    if ($p_desc) $text_lines[] = "설명: {$p_desc}";
                    if (!empty($props['본적'])) $text_lines[] = "본적: " . $props['본적'];
                    if (!empty($props['주소'])) $text_lines[] = "주소: " . $props['주소'];
                    if (!empty($props['신분'])) $text_lines[] = "신분: " . $props['신분'];

                    add_fact_evidence($evidences, 'node', [
                        (string)$node_id,
                        $p_name,
                        implode(' / ', $text_lines)
                    ], [
                        "doc" => "[인물] " . $title_str,
                        "quote" => mb_substr($p_desc ?: $title_str, 0, 500),
                        "concept" => (string)$node_id,
                        "text" => implode("\n", $text_lines)
                    ], 45);
                } elseif (in_array('문건', $labels) || in_array('사료', $labels)) {
                    add_fact_evidence($evidences, 'node', [
                        (string)$node_id,
                        (string)($props['제목'] ?? $props['사건명'] ?? ''),
                        (string)($props['설명'] ?? '')
                    ], [
                        "doc" => (string)($props['제목'] ?? '제목 미상'),
                        "quote" => mb_substr((string)($props['설명'] ?? ''), 0, 500),
                        "concept" => (string)$node_id,
                        "text" => mb_substr((string)($props['설명'] ?? ''), 0, 1000)
                    ], 30);
                } elseif (in_array('사건', $labels)) {
                    add_fact_evidence($evidences, 'node', [
                        (string)$node_id,
                        (string)($props['제목'] ?? $props['사건명'] ?? ''),
                        (string)($props['날짜'] ?? ''),
                        (string)($props['설명'] ?? '')
                    ], [
                        "doc" => (string)($props['사건명'] ?? '사건명 미상'),
                        "quote" => (string)($props['날짜'] ?? ''),
                        "concept" => (string)$node_id,
                        "text" => "날짜: " . ($props['날짜'] ?? '') . "\n설명: " . mb_substr((string)($props['설명'] ?? ''), 0, 1000)
                    ], 30);
                }
            }
        }
    }
    $found_ids = [];
    if (!empty($found_candidates)) {
        $top_score = max($found_candidates);
        $cutoff = max(2.0, $top_score * 0.65);
        arsort($found_candidates);
        foreach ($found_candidates as $cid => $cscore) {
            if ($cscore >= $cutoff) {
                $found_ids[] = $cid;
            }
        }
        $found_ids = array_slice($found_ids, 0, 15);
    }

    if (!empty($found_ids)) {
        // 이웃 관계와 공동 참여자를 UNION으로 따로 가져옵니다. 두 서브쿼리를 한 행에
        // 묶으면 (관계 × 공동참여자) 곱이 생겨 전체 LIMIT에서 가족 관계가 잘려 나갔습니다.
        // 가족·지인 관계는 노드별 이웃 30개 안에 우선 포함합니다.
        $graph_query = "
            MATCH (n)
            WHERE any(k IN ['id','명칭','한글독음','한글명칭','name','title','uid'] WHERE n[k] IS NOT NULL AND toString(n[k]) IN \$search_ids)
            CALL (n) {
                OPTIONAL MATCH (n)-[r]-(m)
                WITH r, m ORDER BY CASE WHEN type(r) IN ['P152_has_parent', 'foaf:knows'] THEN 0 ELSE 1 END
                RETURN r, m, labels(m) as m_labels, r.context as rel_context
                LIMIT 30
            }
            RETURN n, labels(n) as n_labels, r, m, m_labels, rel_context, null as e, null as p, [] as e_labels, [] as p_labels
            LIMIT 400
            UNION ALL
            MATCH (n:인물)
            WHERE any(k IN ['id','명칭','한글독음','한글명칭','name','title','uid'] WHERE n[k] IS NOT NULL AND toString(n[k]) IN \$search_ids)
            CALL (n) {
                MATCH (n)-[:P14_carried_out_by]-(e:사건)-[:P14_carried_out_by]-(p:인물)
                WHERE n <> p
                RETURN e, p, labels(e) as e_labels, labels(p) as p_labels
                LIMIT 20
            }
            RETURN n, labels(n) as n_labels, null as r, null as m, [] as m_labels, null as rel_context, e, p, e_labels, p_labels
            LIMIT 200
        ";

        $fallback_graph_query = "
            MATCH (n)
            WHERE any(k IN ['id','명칭','한글독음','한글명칭','name','title','uid'] WHERE n[k] IS NOT NULL AND toString(n[k]) IN \$search_ids)
            OPTIONAL MATCH (n)-[r]-(m)
            RETURN DISTINCT n, labels(n) as n_labels, r, m, labels(m) as m_labels, r.context as rel_context, null as e, null as p, [] as e_labels, [] as p_labels
            LIMIT 60
        ";

        try {
            $res2 = $client->run($graph_query, ['search_ids' => $found_ids]);
        } catch (\Throwable $queryErr) {
            error_log(sprintf('Neo4j graph_query failed (%s), falling back to safe simple query', $queryErr->getMessage()));
            $res2 = $client->run($fallback_graph_query, ['search_ids' => $found_ids]);
        }

        foreach ($res2 as $rec) {
            $n = $rec->get('n'); $m = $rec->get('m'); $r = $rec->get('r');
            $e = $rec->get('e'); $p = $rec->get('p');
            $rel_context = $rec->get('rel_context');

            $n_nid = add_node_to_map($nodes, $n, $rec->get('n_labels'));
            $m_nid = $m ? add_node_to_map($nodes, $m, $rec->get('m_labels')) : null;

            if ($r && $n_nid && $m_nid) {
                $rel_type = method_exists($r, 'getType') ? $r->getType() : '연결';
                $rel_label = _get_rel_label($rel_type);
                // Activity 노드는 '기록 안의 인물 언급'이므로, 그 P14는 참여가 아니라 언급으로 표시합니다.
                $endpoint_labels = array_merge($nodes[$n_nid]['labels'] ?? [], $nodes[$m_nid]['labels'] ?? []);
                if ($rel_type === 'P14_carried_out_by' && (in_array('Activity', $endpoint_labels, true) || in_array('활동', $endpoint_labels, true))) {
                    $rel_label = '언급된 인물';
                }
                $edges[] = ["from" => $n_nid, "to" => $m_nid, "type" => $rel_type, "label" => $rel_label];

                $rel_context_text = trim(mb_substr((string)($rel_context ?? ''), 0, 1000));
                $n_raw_id = $nodes[$n_nid]['raw_id'] ?? $n_nid;
                $m_raw_id = $nodes[$m_nid]['raw_id'] ?? $m_nid;

                $is_family = ($rel_type === 'P152_has_parent' || strpos($rel_type, 'parent') !== false || strpos($rel_type, 'family') !== false);
                $score = $is_family ? 50 : 30;
                if ($rel_context_text === '' && $is_family) {
                    $rel_context_text = "{$n_raw_id}와(과) {$m_raw_id}의 가족 관계 (부모-자녀/혈연)";
                }

                if ($rel_context_text !== '') {
                    add_fact_evidence($evidences, 'rel', [
                        $n_raw_id,
                        $m_raw_id,
                        $rel_type,
                        $rel_context_text
                    ], [
                        "doc" => "[관계] {$n_raw_id} - " . $rel_label . " - {$m_raw_id}",
                        "quote" => mb_substr($rel_context_text, 0, 500),
                        "concept" => (string)$n_raw_id,
                        "text" => $rel_context_text
                    ], $score);
                }
            }

            if ($e && $p) {
                $e_nid = add_node_to_map($nodes, $e, $rec->get('e_labels'));
                $p_nid = add_node_to_map($nodes, $p, $rec->get('p_labels'));
                if ($n_nid && $e_nid) $edges[] = ["from" => $n_nid, "to" => $e_nid, "type" => "P14_carried_out_by", "label" => "수행/참여"];
                if ($e_nid && $p_nid) $edges[] = ["from" => $e_nid, "to" => $p_nid, "type" => "P14_carried_out_by", "label" => "수행/참여"];

                $n_raw_id = $nodes[$n_nid]['raw_id'] ?? $n_nid;
                $p_raw_id = $nodes[$p_nid]['raw_id'] ?? $p_nid;
                $e_props = $nodes[$e_nid]['props'] ?? [];
                $e_title = $e_props['사건명'] ?? $e_props['title'] ?? $e_props['명칭'] ?? '관련 사건/문건';
                if (preg_match('/^[a-z0-9_]{10,}$/i', (string)$e_title)) {
                    $e_title = '3·1운동 관련 사료/사건';
                }
                $e_desc = $e_props['설명'] ?? $e_props['참가자수_설명'] ?? $e_props['사망자수_설명'] ?? '';
                $co_text = "당대 사료 문건 [{$e_title}]에 관련 인물로 {$n_raw_id}와(과) {$p_raw_id}의 정황이 함께 언급·기재됨.";
                if ($e_desc) $co_text .= "\n문건 요약: " . mb_substr($e_desc, 0, 300);

                add_fact_evidence($evidences, 'co_participate', [
                    $n_raw_id,
                    (string)$nodes[$e_nid]['raw_id'],
                    $p_raw_id
                ], [
                    "doc" => "[사료 연계] {$e_title}",
                    "quote" => "{$n_raw_id} 및 {$p_raw_id} 관련 기록",
                    "concept" => (string)$n_raw_id,
                    "text" => $co_text
                ], 38);
            }
        }
    }

    merge_same_person_nodes($nodes, $edges, $evidences);

    $unique_edges = [];
    foreach ($edges as $e) {
        $key = $e['from'] . '-' . $e['to'] . '-' . $e['label'];
        $unique_edges[$key] = $e;
    }

    $prefetch_names = select_prefetch_names_by_degree($nodes, array_values($unique_edges));

    foreach ($nodes as $node_item) {
        $lbls = $node_item['labels'] ?? [];
        if (in_array('사건', $lbls) || in_array('Event', $lbls)) {
            $event_raw_id = (string)($node_item['raw_id'] ?? '');
            if ($event_raw_id !== '' && !in_array($event_raw_id, $prefetch_names, true)) {
                $prefetch_names[] = $event_raw_id;
            }
        }
    }

    // 그래프에 나온 사건을 기록한 문서 노드(P70_documents)의 원천 기록 위치
    $record_refs = [];
    $event_ids = [];
    foreach ($nodes as $node_item) {
        $lbls = $node_item['labels'] ?? [];
        $eid = $node_item['props']['id'] ?? null;
        if ($eid !== null && (in_array('Event', $lbls, true) || in_array('사건', $lbls, true))) $event_ids[] = (string)$eid;
    }
    if (!empty($event_ids)) {
        try {
            $doc_res = $client->run("
                MATCH (d:Document)-[:P70_documents]->(e:Event)
                WHERE e.id IN \$ids AND d.원천테이블 IS NOT NULL AND d.원천rowid IS NOT NULL
                RETURN d.원천테이블 AS t, d.원천rowid AS r, e.id AS eid
                LIMIT 25
            ", ['ids' => array_values(array_unique(array_slice($event_ids, 0, 30)))]);
            foreach ($doc_res as $rec) {
                $record_refs[] = ['table' => (string)$rec->get('t'), 'rowid' => (int)$rec->get('r'), 'node_id' => (string)$rec->get('eid')];
            }
        } catch (\Throwable $docErr) {
            error_log('document lookup failed: ' . $docErr->getMessage());
        }
    }

    echo json_encode([
        "nodes" => array_values($nodes),
        "edges" => array_values($unique_edges),
        "links" => array_map(static function ($edge) {
            return [
                "source" => $edge["from"],
                "target" => $edge["to"],
                "type" => $edge["type"] ?? $edge["label"],
                "label" => $edge["label"],
            ];
        }, array_values($unique_edges)),
        "evidences" => array_values($evidences),
        "prefetch_names" => $prefetch_names,
        "record_refs" => $record_refs,
        "generated_cypher" => $generated_cypher,
        "cypher_executed" => ($cypher_count > 0),
        "cypher_record_count" => $cypher_count,
        "token_usage" => docent_get_token_usage(),
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}

/**
 * [Action 3] PostgreSQL 동적 연관 사료 수집
 */
function handle_action_pg_prefetch() {
    $names = docent_decode_json_array('names', 20, 200);
    $pdo = get_pg();
    if (!$pdo) {
        echo json_encode([], JSON_UNESCAPED_UNICODE);
        return;
    }

    $all_rows = [];
    $tables_meta = get_pg_tables_metadata($pdo);
    $filtered_names = [];
    $seen = [];
    foreach ((array)$names as $name) {
        $name = docent_sanitize_text($name, 200, false);
        if ($name === '' || isset($seen[$name])) continue;
        $seen[$name] = true;
        $filtered_names[] = $name;
        if (count($filtered_names) >= 15) break;
    }

    // 1) 문서 노드가 가리키는 기록을 식별자로 조회 (P1), 2) 남는 자리를 이름 검색으로 보충
    $refs_in = json_decode($_POST['refs'] ?? '[]', true);
    $refs = [];
    foreach (array_slice(is_array($refs_in) ? $refs_in : [], 0, 25) as $ref) {
        if (!is_array($ref)) continue;
        $refs[] = [
            'table' => docent_valid_identifier($ref['table'] ?? '', ''),
            'rowid' => (int)($ref['rowid'] ?? 0),
            'node_id' => docent_sanitize_text((string)($ref['node_id'] ?? ''), 200, false),
        ];
    }
    if (!empty($refs)) {
        $all_rows = fetch_pg_rows_for_refs($pdo, $refs, $tables_meta);
    }
    if (!empty($filtered_names) && count($all_rows) < 25) {
        $seen_rows = [];
        foreach ($all_rows as $r) $seen_rows[$r['table'] . '#' . $r['rowid']] = true;
        foreach (fetch_pg_rows_for_names($pdo, $filtered_names, $tables_meta) as $r) {
            if (isset($seen_rows[$r['table'] . '#' . $r['rowid']])) continue;
            $r['via'] = 'name';
            $all_rows[] = $r;
        }
    }

    echo json_encode($all_rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}

/**
 * [Action 4] 답변 생성 (SSE 스트림 / 동기 JSON)
 *
 * 질문 하나로 답한다. 근거는 두 가지다:
 *   1. 그래프 사실표 (docent_graph_facts): 질문이 가리키는 사건·인물·지역을 그래프에서 바로 정리한 짧은 줄.
 *      narrative 액션이 그래프 화면과 동시에 미리 계산해 넘기면 그것을 쓰고, 없으면 여기서 계산한다.
 *   2. 기록: 그래프 사실표가 인용한 기록 중 검색에 없는 것 몇 건 → 하이브리드 검색기가 질문으로 찾은 기록.
 * 생성은 LLM 호출 한 번으로, 답 안에서 "근거 사실 목록 → 해설" 순서로 쓴다.
 * analyze, graph(Text-to-Cypher), pg_prefetch 단계의 결과는 쓰지 않는다: 그 단계들은 화면의 그래프 탐색용이다.
 *
 * 평가 모드(DOCENT_EVAL_MODE=1인 서버에서 eval=1로 요청)에서는 생성 조건을 평가 하네스와 맞추고, 문맥과 호출 수를
 * 함께 돌려준다. 비교 조건: no_graph=1(그래프 사실표와 그 기록 없이 검색 기록만), no_facts=1(사실 목록 없이 해설만),
 * two_call=1(사실표를 별도 호출로 만든 뒤 해설: 예전 설계).
 */
function handle_action_explain() {
    $term = docent_sanitize_text($_POST['term'] ?? '', 180, false);
    $req_lang = strtolower(trim((string)($_POST['lang'] ?? '')));
    $lang = in_array($req_lang, ['en', 'ko', 'ja', 'zh'], true) ? $req_lang : 'ko';

    $eval_mode = get_cfg('DOCENT_EVAL_MODE', '0') === '1' && (string)($_POST['eval'] ?? '') === '1';
    $gen_temperature = null; $gen_top_p = null; $gen_max_tokens = 8192;
    $no_graph = $no_facts = $two_call = false;
    if ($eval_mode) {
        if (isset($_POST['temperature']) && is_numeric($_POST['temperature'])) $gen_temperature = max(0.0, min(1.0, (float)$_POST['temperature']));
        if (isset($_POST['top_p']) && is_numeric($_POST['top_p'])) $gen_top_p = max(0.0, min(1.0, (float)$_POST['top_p']));
        if (isset($_POST['max_tokens']) && is_numeric($_POST['max_tokens'])) $gen_max_tokens = max(256, min(8192, (int)$_POST['max_tokens']));
        $no_graph = (string)($_POST['no_graph'] ?? '') === '1';
        $no_facts = (string)($_POST['no_facts'] ?? '') === '1';
        $two_call = (string)($_POST['two_call'] ?? '') === '1';
    }

    @set_time_limit(300);
    $is_stream = !$eval_mode && (isset($_GET['stream']) || isset($_POST['stream']));
    $last_sse_flush = microtime(true);
    $sse_heartbeat = null;
    if ($is_stream) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        while (ob_get_level()) ob_end_clean();
        // Pad opening SSE comment past 2 KB so PHP-FPM / mod_proxy_fcgi flushes headers immediately,
        // and omit Connection: keep-alive (forbidden on HTTP/2 responses per RFC 9113 §8.2.2).
        echo ':' . str_repeat(' ', 2048) . "\n\n";
        flush();
        $last_sse_flush = microtime(true);
        $sse_heartbeat = function () use (&$last_sse_flush): void {
            $now = microtime(true);
            if (($now - $last_sse_flush) >= 10.0) {
                echo ": ping\n\n";
                if (ob_get_level()) ob_flush();
                flush();
                $last_sse_flush = $now;
            }
        };
    }
    $t_start = microtime(true);

    // ── 1. 그래프 사실표 ──
    $intent_ko = !$eval_mode ? docent_sanitize_text($_POST['intent_ko'] ?? '', 200, false) : '';
    $kw_list = !$eval_mode ? array_values(array_filter(array_map(
        fn($kw) => docent_sanitize_text((string)$kw, 100, false),
        docent_decode_json_array('keywords', 10, 100)
    ))) : [];
    $graph_query = trim($term . ($intent_ko !== '' ? ' ' . $intent_ko : '') . ($kw_list ? ' ' . implode(' ', $kw_list) : ''));

    $graph_block = '';
    $collected = ['rows' => [], 'entities' => [], 'persons' => [], 'timeline' => null];
    if (!$no_graph) {
        $pre = json_decode($_POST['narrative'] ?? '', true);
        $has_pre = is_array($pre) && isset($pre['rows']) && is_array($pre['rows']);
        $collected = $has_pre ? docent_clean_collected($pre) : graphrag_collect_rows($graph_query);
        if ($sse_heartbeat !== null) $sse_heartbeat();
        $graph_block = docent_graph_facts($collected, $lang);
        if (!$eval_mode && $graph_block === '') {
            $ev_in = json_decode($_POST['evidences'] ?? '[]', true);
            if (is_array($ev_in) && !empty($ev_in)) {
                $ev_lines = [$lang === 'ko' ? '[그래프 사실표]' : '[Graph facts]'];
                foreach (array_slice($ev_in, 0, 15) as $ev) {
                    if (!is_array($ev)) continue;
                    $doc = docent_sanitize_text((string)($ev['doc'] ?? ''), 120, false);
                    $quote = docent_sanitize_text((string)($ev['quote'] ?? $ev['text'] ?? ''), 300, false);
                    if ($doc !== '' || $quote !== '') $ev_lines[] = '· ' . ($doc !== '' ? "{$doc}: " : '') . $quote;
                }
                if (count($ev_lines) > 1) $graph_block = implode("\n", $ev_lines);
            }
        }
    }

    // ── 2. 기록: 그래프 사실표가 인용한 기록 몇 건(검색에 없는 것) → 검색된 기록 ──
    // 평가 모드에서는 검색기가 없으면 실패한다: 다른 조건으로 조용히 평가되지 않도록.
    $retrieve_query = (!$eval_mode && $intent_ko !== '' && !preg_match('/[가-힣]/u', $term))
        ? trim($intent_ko . ($kw_list ? ' ' . implode(' ', $kw_list) : ''))
        : $term;
    $retrieved = docent_retrieve_records($retrieve_query, $eval_mode, $sse_heartbeat);
    if (!$eval_mode && empty($retrieved)) {
        $retrieved = docent_decode_json_array('pg_texts', 30, 1500);
    }
    $have = [];
    foreach ($retrieved as $line) {
        if (preg_match('/^\[[^\].]*\.(raw_[a-z_]+)\]\s+node=\S*\s+rowid=(\d+)/u', $line, $hm)) $have["{$hm[1]}-{$hm[2]}"] = true;
    }
    $path_refs = [];
    foreach (docent_graph_record_keys($graph_block) as $key) {
        if (isset($have[$key]) || !preg_match('/^(raw_[a-z_]+)-(\d+)$/', $key, $km)) continue;
        $path_refs[] = ['table' => $km[1], 'rowid' => (int)$km[2], 'node_id' => 'graph'];
        if (count($path_refs) >= max(0, (int)get_cfg('DOCENT_PATH_RECORDS', '3'))) break;
    }
    $path_texts = ($path_refs && ($pdo = get_pg()))
        ? array_map('docent_pg_row_text', fetch_pg_rows_for_refs($pdo, $path_refs, get_pg_tables_metadata($pdo))) : [];
    $assembled = docent_assemble_context($graph_block, array_merge($path_texts, $retrieved),
        (int)get_cfg('DOCENT_CONTEXT_CHARS', '11000'), (int)get_cfg('DOCENT_GRAPH_CHARS', '2500'));
    $context_str = $assembled['context'];
    error_log(sprintf('[Docent][timing] evidence %.2fs (graph %d chars, %d records)', microtime(true) - $t_start,
        $assembled['graph_chars'], substr_count($context_str, '<SOURCE_EVIDENCE')));

    if ($is_stream && $assembled['graph_chars'] > 0) {
        echo ": graphrag-injected entities=" . implode(',', array_slice($collected['entities'] ?? [], 0, 5)) . "\n\n";
        flush();
    }

    // ── [환각 방지 게이트] 근거가 전혀 없으면 생성하지 않음 ──
    if ($context_str === '') {
        $no_info_msgs = [
            'ko' => "죄송합니다. 지식그래프와 원천 기록 어디에서도 '" . $term . "'에 관한 정보를 찾을 수 없었습니다.\n\n검색어를 달리하거나, 3·1운동과 관련된 인물·사건·지역명으로 다시 질의해 주시기 바랍니다.",
            'en' => "No information about '" . $term . "' was found in the knowledge graph or the source records.\n\nPlease try a different search term, or ask about a person, incident, or place related to the March 1st Movement.",
            'ja' => "知識グラフと一次史料のいずれにも、'" . $term . "'に関する情報が見つかりませんでした。\n\n別の検索語でお試しになるか、3・1運動に関連する人物・事件・地名で再度ご質問ください。",
            'zh' => "在知识图谱与原始史料中均未找到关于'" . $term . "'的相关信息。\n\n请换用其他检索词，或以三一运动相关的人物、事件、地名重新提问。",
        ];
        $no_info_text = $no_info_msgs[$lang] ?? $no_info_msgs['ko'];
        if ($is_stream) {
            echo "data: " . json_encode(["chunk" => $no_info_text], JSON_UNESCAPED_UNICODE) . "\n\n";
            echo "data: [DONE]\n\n";
            if (ob_get_level()) ob_flush();
            flush();
            return;
        }
        echo json_encode(["text" => $no_info_text] + ($eval_mode ? ["context" => "", "context_items" => [], "fact_table" => "", "graphrag_used" => false,
            "graph_chars" => 0, "prompt_chars" => 0, "llm_calls" => 0] : []), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
        return;
    }

    // ── 3. 생성 ──
    $prompt_chars = 0;
    $llm_calls = 0;
    $fact_table = '';
    if ($two_call) {
        $fp = get_fact_extraction_prompts($lang, $context_str);
        $fact_table = call_llm([["role" => "system", "content" => $fp['system']], ["role" => "user", "content" => $fp['user']]],
            false, 1500, $gen_temperature ?? 0.0, $gen_top_p ?? 0.8, 120);
        if (trim((string)$fact_table) === '') throw new RuntimeException('Fact extraction returned nothing.');
        $prompt_chars += mb_strlen($fp['system'] . $fp['user']);
        $llm_calls++;
    }
    $prompts = get_answer_prompts($lang, $term, $context_str, !$no_facts && !$two_call, (string)$fact_table);
    $sys_prompt = $prompts['system'] . "\n\n" . get_citation_rule($lang === 'ko' ? 'ko' : 'en');
    $messages = [["role" => "system", "content" => $sys_prompt], ["role" => "user", "content" => $prompts['user']]];
    $prompt_chars += mb_strlen($sys_prompt . $prompts['user']);
    $llm_calls++;

    $cite_meta = !$eval_mode ? docent_context_source_ids($context_str) : ['sources' => [], 'incidents' => []];
    $source_id_map = $cite_meta['sources'];
    $incident_id_map = $cite_meta['incidents'];

    if ($is_stream) {
        if (!empty($source_id_map) || !empty($incident_id_map)) {
            echo "data: " . json_encode(["sources" => $source_id_map, "incidents" => $incident_id_map], JSON_UNESCAPED_UNICODE) . "\n\n";
            if (ob_get_level()) ob_flush();
            flush();
            $last_sse_flush = microtime(true);
        }
        stream_llm($messages, function($chunk) use (&$last_sse_flush) {
            echo "data: " . json_encode(["chunk" => $chunk], JSON_UNESCAPED_UNICODE) . "\n\n";
            if (ob_get_level()) ob_flush();
            flush();
            $last_sse_flush = microtime(true);
        }, 8192, 0.1, 0.85, $sse_heartbeat);
        echo "data: " . json_encode(["usage" => docent_get_token_usage()], JSON_UNESCAPED_UNICODE) . "\n\n";
        echo "data: [DONE]\n\n";
        if (ob_get_level()) ob_flush();
        flush();
        return;
    }

    $t_gen = microtime(true);
    $res = call_llm($messages, false, $gen_max_tokens, $gen_temperature ?? 0.1, $gen_top_p ?? 0.85, 180);
    $out = ["text" => $res, "token_usage" => docent_get_token_usage()];
    if (!$eval_mode && (!empty($source_id_map) || !empty($incident_id_map))) {
        $out["record_sources"] = $source_id_map;
        $out["incident_sources"] = $incident_id_map;
    }
    if ($eval_mode) {
        $out += [
            "context" => $context_str,
            "context_items" => docent_context_items($context_str),
            "fact_table" => (string)$fact_table,
            "graphrag_used" => $assembled['graph_chars'] > 0,
            "graph_chars" => $assembled['graph_chars'],
            "prompt_chars" => $prompt_chars,
            "llm_calls" => $llm_calls,
            "generation_seconds" => round(microtime(true) - $t_gen, 3),
        ];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}

/** Graph material sent by the client (the narrative action's output), cleaned. */
function docent_clean_collected(array $in): array {
    $rows = [];
    foreach (array_slice((array)$in['rows'], 0, 40) as $row) {
        if (!is_array($row)) continue;
        $clean = [];
        foreach (['연관인물', '사건이름', '발생일자', '공통사건', '기준인물'] as $k) $clean[$k] = docent_sanitize_text((string)($row[$k] ?? ''), 200, false);
        $clean['유형'] = in_array($row['유형'] ?? '', ['incident', 'related'], true) ? $row['유형'] : '';
        $clean['근거'] = docent_record_keys($row['근거'] ?? []);
        $rows[] = $clean;
    }
    $names = fn($list, $n) => array_values(array_filter(array_map(fn($e) => docent_sanitize_text((string)$e, 60, false), array_slice((array)$list, 0, $n))));
    $timeline = null;
    if (is_array($in['timeline'] ?? null) && is_array($in['timeline']['items'] ?? null)) {
        $items = [];
        foreach (array_slice($in['timeline']['items'], 0, GRAPHRAG_TIMELINE_MAX) as $it) {
            if (!is_array($it)) continue;
            $key = docent_record_keys([(string)($it['key'] ?? '')]);
            $items[] = ['id' => docent_sanitize_text((string)($it['id'] ?? ''), 60, false), 'name' => docent_sanitize_text((string)($it['name'] ?? ''), 200, false),
                        'date' => docent_sanitize_text((string)($it['date'] ?? ''), 20, false), 'key' => $key[0] ?? ''];
        }
        $timeline = ['region' => docent_sanitize_text((string)($in['timeline']['region'] ?? ''), 80, false),
                     'total' => max(0, (int)($in['timeline']['total'] ?? 0)), 'items' => $items];
    }
    return ['rows' => $rows, 'entities' => $names($in['entities'] ?? [], 8), 'persons' => $names($in['persons'] ?? [], 5), 'timeline' => $timeline];
}

/**
 * [Action 5] 개체 원천 사료(PostgreSQL) 상세 레코드 실시간 조회
 */
function handle_action_node_detail() {
    $raw_id = docent_sanitize_text($_POST['raw_id'] ?? '', 500, false);
    $table = docent_sanitize_text($_POST['table'] ?? '', 100, false);
    $rowid = (int)($_POST['rowid'] ?? 0);
    $label = docent_sanitize_text($_POST['label'] ?? '', 200, false);
    $aliases = docent_sanitize_json_list($_POST['aliases'] ?? '', 10, 100);

    if (empty($table) || $rowid <= 0) {
        if (preg_match('/^([a-zA-Z0-9_]+):Generated from [a-zA-Z0-9_]+ row (\d+)/i', $raw_id, $m)) {
            $table = $m[1];
            $rowid = (int)$m[2];
        } elseif (preg_match('/^#?([a-zA-Z0-9_]+)[_-](\d+)$/i', $raw_id, $m)) {
            $table = $m[1];
            $rowid = (int)$m[2];
        } elseif (preg_match('/^([a-zA-Z0-9_]+):(\d+)$/i', $raw_id, $m)) {
            $table = $m[1];
            $rowid = (int)$m[2];
        }
    }

    $response_data = [
        "found" => false,
        "table" => $table,
        "rowid" => $rowid,
        "source_id" => "",
        "source_label" => DOCENT_SOURCE_LABELS[$table] ?? "",
        "columns" => [],
        "tei" => ""
    ];

    $pdo = get_pg();
    if ($pdo) {
        $fill_from_row = function($tableName, $row) use (&$response_data) {
            $response_data["found"] = true;
            $response_data["table"] = $tableName;
            $response_data["rowid"] = (int)($row['rowid'] ?? 0);
            $response_data["source_id"] = docent_record_source_id($tableName, $row);
            $response_data["source_label"] = DOCENT_SOURCE_LABELS[$tableName] ?? "";
            if (isset($row['tei'])) {
                $response_data["tei"] = (string)$row['tei'];
                unset($row['tei']);
            }
            $clean_cols = [];
            foreach ($row as $col_k => $col_v) {
                if ($col_v !== null && $col_v !== '') {
                    $clean_cols[$col_k] = (string)$col_v;
                }
            }
            $response_data["columns"] = $clean_cols;
        };

        $candidates = array_values(array_unique(array_filter(
            array_merge([$raw_id, $label], $aliases),
            static fn($v) => $v !== null && trim((string)$v) !== ''
        )));

        try {
            if (!empty($table) && $rowid > 0 && preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
                $chk = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_name = ? LIMIT 1");
                $chk->execute([strtolower($table)]);
                if ($chk->fetch()) {
                    $stmt = $pdo->prepare("SELECT * FROM \"{$table}\" WHERE rowid = ? LIMIT 1");
                    $stmt->execute([$rowid]);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $fill_from_row($table, $row);
                    }
                }
            }

            if (!$response_data["found"] && !empty($candidates)) {
                $exact_search_tables = [
                    ['table' => 'raw_event_info', 'cols' => ['아이디', '사건명']],
                    ['table' => 'raw_event_place_link', 'cols' => ['demons_id', 'demons_title', 'place_id', 'place_name']],
                    ['table' => 'raw_detail_place', 'cols' => ['세부장소아이디', '명칭', '이칭']],
                    ['table' => 'raw_bibliography', 'cols' => ['문서아이디', '제목']],
                    ['table' => 'raw_oppression_org_police', 'cols' => ['기구ID', '기구명']],
                    ['table' => 'raw_oppression_org_gendarme', 'cols' => ['기구id', '기구명']],
                    ['table' => 'raw_oppression_org_military', 'cols' => ['기구ID', '기구명칭']],
                ];

                $in_placeholders = implode(',', array_fill(0, count($candidates), '?'));
                foreach ($exact_search_tables as $def) {
                    if ($response_data["found"]) break;
                    $tbl = $def['table'];
                    if (!preg_match('/^[a-zA-Z0-9_]+$/', $tbl)) continue;
                    $where_parts = array_map(fn($c) => "\"{$c}\" IN ({$in_placeholders})", $def['cols']);
                    $sql = "SELECT * FROM \"{$tbl}\" WHERE " . implode(' OR ', $where_parts) . " LIMIT 1";
                    $params = [];
                    for ($ci = 0; $ci < count($def['cols']); $ci++) {
                        foreach ($candidates as $cand) $params[] = $cand;
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                        $fill_from_row($tbl, $row);
                    }
                }

                // 인물 노드: 서지·출처·사건 레코드의 TEI(persName 포함)에서 이름을 찾습니다 (trigram 색인).
                if (!$response_data["found"]) {
                    $name_cands = [];
                    foreach ($candidates as $cand) {
                        // "尹余玉 (윤여옥)" 형태의 라벨은 한자와 독음으로 나눠 둘 다 찾습니다.
                        if (preg_match('/^(.+?)\s*\((.+)\)$/u', $cand, $pm)) {
                            $name_cands[] = trim($pm[1]);
                            $name_cands[] = trim($pm[2]);
                        } else {
                            $name_cands[] = trim($cand);
                        }
                    }
                    $name_cands = array_values(array_unique(array_filter($name_cands, fn($v) => mb_strlen($v) >= 2 && mb_strlen($v) <= 30)));
                    foreach (['raw_bibliography', 'raw_source_info', 'raw_event_info'] as $tbl) {
                        if ($response_data["found"]) break;
                        foreach ($name_cands as $cand) {
                            $stmt = $pdo->prepare("SELECT * FROM \"{$tbl}\" WHERE tei LIKE ? LIMIT 1");
                            $stmt->execute(['%' . $cand . '%']);
                            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                                $fill_from_row($tbl, $row);
                                break;
                            }
                        }
                    }
                }

                if (!$response_data["found"]) {
                    foreach ($candidates as $cand) {
                        if (mb_strlen($cand) >= 2) {
                            $stmt = $pdo->prepare("SELECT * FROM raw_event_info WHERE \"관련인물\" LIKE ? LIMIT 1");
                            $stmt->execute(['%' . $cand . '%']);
                            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                                $fill_from_row("raw_event_info", $row);
                                break;
                            }
                        }
                    }
                }

                if (!$response_data["found"]) {
                    foreach ($candidates as $cand) {
                        if (mb_strlen($cand) >= 2) {
                            $stmt = $pdo->prepare("SELECT * FROM tei_cidoc_mappings WHERE mapping_label LIKE ? LIMIT 1");
                            $stmt->execute(['%' . $cand . '%']);
                            if ($m_row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                                if (!empty($m_row['table_name']) && !empty($m_row['rowid'])) {
                                    $mapped_tbl = $m_row['table_name'];
                                    if (preg_match('/^[a-zA-Z0-9_]+$/', $mapped_tbl)) {
                                        $stmt2 = $pdo->prepare("SELECT * FROM \"{$mapped_tbl}\" WHERE rowid = ? LIMIT 1");
                                        $stmt2->execute([(int)$m_row['rowid']]);
                                        if ($row = $stmt2->fetch(PDO::FETCH_ASSOC)) {
                                            $fill_from_row($mapped_tbl, $row);
                                            break;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $sql_err) {
            error_log("node_detail query error: " . $sql_err->getMessage());
            $response_data["db_error"] = "데이터베이스 조회 중 오류가 발생했습니다.";
        }
    }

    echo json_encode($response_data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
}
