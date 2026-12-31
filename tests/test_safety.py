"""Offline regressions; no database, model API, or production data changes."""
import asyncio
import contextlib
import io
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import MagicMock, patch

import mcp_server
from evaluation import metrics, run, report, systems
from evaluation.common import read_json, write_json
from pipeline import authority, ingest, cidoc


class MetricsSafety(unittest.TestCase):
    def test_provider_failures_are_not_answers(self):
        for text in ('', '[Error: unavailable]', 'Gemini 오류 (model): unavailable',
                     'AI 응답을 생성하지 못했습니다.', 'API Key가 설정되지 않았습니다.'):
            self.assertTrue(metrics.is_generation_failure(text), text)
        self.assertFalse(metrics.is_generation_failure('자료에서 확인되지 않음'))

    def test_denial_does_not_cover_positive_fact(self):
        fact = ['유관순은 아우내 시위에 참여했다.']
        self.assertEqual(metrics.evaluate_faithfulness('유관순은 아우내 시위에 참여하지 않았다.', fact)[0], 0)
        self.assertEqual(metrics.evaluate_faithfulness(fact[0], fact)[0], 100)

    def test_citation_rule_is_shared_and_names_no_record(self):
        import json, re
        rules = json.loads((Path(__file__).resolve().parents[1] / "includes" / "citation_rules.json").read_text(encoding="utf-8"))
        self.assertEqual(systems.CITATION_RULE, rules["ko"])
        for rule in rules.values():  # examples must not carry a real record id the model could copy
            self.assertIsNone(re.search(r"raw_[a-z_]+-\d+", rule))

    def test_retriever_service_validates_and_maps_records(self):
        from pipeline import retriever_server
        fake = [{"id": "raw_source_info:12#0", "text": "보성사"}]
        with patch.object(retriever_server.retrieval, "hybrid_retrieve", return_value=fake) as hr, \
             patch.object(retriever_server.retrieval, "ensure_index", return_value={"chunks": 1}):
            out = retriever_server.search({"query": "보성사", "top_k": 999})
            self.assertEqual(hr.call_args.kwargs["top_k"], retriever_server.MAX_TOP_K)
        self.assertEqual(out["results"], [{"table": "raw_source_info", "rowid": "12", "chunk": "raw_source_info:12#0", "text": "보성사"}])
        for bad in ({"query": ""}, {"query": "a", "top_k": "x"}):
            with self.assertRaises(ValueError):
                retriever_server.search(bad)

    def test_hybrid_baseline_uses_the_shared_service(self):
        response = MagicMock()
        response.json.return_value = {"results": [{"chunk": "raw_event_info:3#1", "text": "기록"}]}
        with patch.object(systems, "setting", side_effect=lambda k, d="", *a: "http://127.0.0.1:8765" if k == "DOCENT_RETRIEVER_URL" else d), \
             patch.object(systems.requests, "post", return_value=response) as post:
            chunks = systems.retrieve_chunks("질문", 5)
        self.assertEqual(post.call_args.args[0], "http://127.0.0.1:8765/search")
        self.assertEqual(chunks, [{"id": "raw_event_info:3#1", "text": "기록"}])
        self.assertIn('id="raw_event_info-3"', systems.chunk_block(chunks[0]))

    def test_llm_provider_switch(self):
        import os
        from unittest import mock
        from pipeline.config import llm_model, llm_provider
        keys = ("LLM_PROVIDER", "GEMINI_MODEL", "DEEPSEEK_MODEL")
        with mock.patch.dict(os.environ, {k: v for k, v in os.environ.items() if k not in keys}, clear=True):
            self._check_llm_provider_switch(llm_model, llm_provider)

    def _check_llm_provider_switch(self, llm_model, llm_provider):
        self.assertEqual((llm_provider({}), llm_model({})), ("gemini", "gemini-flash-lite-latest"))
        both = {"LLM_PROVIDER": "deepseek", "GEMINI_MODEL": "gemini-x", "DEEPSEEK_MODEL": "deepseek-y"}
        self.assertEqual((llm_provider(both), llm_model(both)), ("deepseek", "deepseek-y"))
        self.assertEqual(llm_model({"LLM_PROVIDER": "gemini", "GEMINI_MODEL": "gemini-x"}), "gemini-x")
        self.assertEqual((llm_provider({"GEMINI_MODEL": "deepseek-chat"}), llm_model({"GEMINI_MODEL": "deepseek-chat"})),
                         ("deepseek", "deepseek-chat"))
        with self.assertRaises(ValueError):
            llm_provider({"LLM_PROVIDER": "other"})

    def test_name_written_in_hanja_covers_fact(self):
        fact = ['3월 8일 함남 함흥 기곡면 시위의 관련 인물로 황인석, 이수봉 등이 기록되어 있음']
        question = "'3월 8일 함남 함흥 기곡면 시위'에 관련 인물로 기록된 사람은 누구인가?"
        self.assertEqual(metrics.evaluate_faithfulness('관련 인물로 黃仁錫, 李洙鳳이 기록되어 있다.', fact, question)[0], 100)

    def test_unrelated_negation_does_not_hide_trap(self):
        trap = ['유관순이 독립선언서를 작성했다']
        score = lambda answer: metrics.evaluate_hallucination(answer, trap, 'test', ['유관순'])[0]
        self.assertEqual(score('유관순이 독립선언서를 작성했다. 다른 인물은 확인되지 않습니다.'), 100)
        self.assertEqual(score('유관순이 독립선언서를 작성하지 않았다.'), 0)

    def test_restating_the_question_covers_no_fact(self):
        question = "'3월 1일 평남 평양부 독립선언서 배포'에 관련 인물로 기록된 사람은 누구인가?"
        facts = ['3월 1일 평남 평양부 독립선언서 배포의 관련 인물로 김상열, 김형국, 김성진 등이 기록되어 있음']
        wrong = '3월 1일 평남 평양부 독립선언서 배포의 관련 인물로 홍길동이 기록되어 있습니다.'
        right = '3월 1일 평남 평양부 독립선언서 배포에는 김상열, 김형국이 기록되어 있습니다.'
        self.assertEqual(metrics.evaluate_faithfulness(wrong, facts, question)[0], 0)
        self.assertEqual(metrics.evaluate_faithfulness(right, facts, question)[0], 100)
        # a fact whose content is all in the question is not scored
        self.assertIsNone(metrics.evaluate_faithfulness(right, ['3월 1일 평남 평양부 독립선언서 배포'], question)[0])

    def test_rejected_premise_and_listed_names_are_not_endorsements(self):
        question = '이동휘가 충남 천안 아우내 장터 만세 시위를 직접 현장에서 기획하고 지휘했는가?'
        entities = ['이동휘', '아우내장터', '천안', '유관순']
        trap = ['이동휘가 4월 1일 아우내 장터에서 태극기를 흔들며 군중을 지휘했다']
        score = lambda answer: metrics.evaluate_hallucination(answer, trap, 'Zero-Correlation Trap', entities, question)[0]
        self.assertEqual(score('이동휘가 아우내 장터 시위를 기획하고 지휘했다는 기록은 확인되지 않는다.'), 0)
        self.assertEqual(score('### 이동휘의 아우내 장터 시위 지휘 여부'), 0)
        self.assertEqual(score('이동휘는 연해주에서 무장투쟁을 지휘했다.'), 0)
        self.assertEqual(score('이동휘가 아우내 장터 시위 현장에서 지휘했다는 내용은 사실과 다릅니다.'), 0)
        self.assertGreater(score('이동휘가 아우내 장터 시위를 직접 기획하고 지휘했다.'), 0)

    def test_copied_evidence_tags_become_citations(self):
        answer = '시위를 전개하였다(<SOURCE_EVIDENCE id="raw_source_info-12" entity="a_0033"/>, <SOURCE_EVIDENCE id="g_3">평양 시위</SOURCE_EVIDENCE>). 또 g_5 확인된다.'
        contexts = ['<SOURCE_EVIDENCE id="raw_source_info-12">x</SOURCE_EVIDENCE>', '평양 시위']
        self.assertEqual(metrics.clean_answer(answer, contexts), '시위를 전개하였다(raw_source_info-12, 평양 시위). 또  확인된다.')
        kinds = [(c['kind'], c['valid']) for c in metrics.verify_answer(answer, contexts)]
        self.assertEqual(kinds, [('record_id', True), ('named_source', True)])
        standalone = '독립선언식을 계획하였다 <SOURCE_EVIDENCE id="raw_source_info-12"/>. 이후 <raw_source_info-13> 체포되었다.'
        self.assertEqual(metrics.normalize_citation_tags(standalone),
                         '독립선언식을 계획하였다 (raw_source_info-12). 이후 (raw_source_info-13) 체포되었다.')

    def test_graph_facts_header_is_neither_evidence_nor_a_source(self):
        self.assertEqual(metrics.evidence_items(["[그래프 사실표]\n사건 「가」 · 관련 인물: 나"]), ["사건 「가」 · 관련 인물: 나"])
        self.assertTrue(metrics.is_label('그래프 사실표'))
        self.assertEqual(metrics.citation_stats('김철수가 참여했다 (그래프 사실표).', ['사건'])['cite_internal_labels'], 1)

    def test_graph_facts_label_is_resolved_to_the_line_it_rests_on(self):
        contexts = ["사건 「3월 4일 평남 평양부 시위」 (1919-03-04) · 관련 인물: 조형극, 김선두 · 근거: raw_event_info-702, raw_source_info-21405",
                    "인물 「김구」: 그래프에서 관련 인물로 연결된 사건을 찾지 못함",
                    '<SOURCE_EVIDENCE id="raw_source_info-9">본문</SOURCE_EVIDENCE>']
        text, counts = metrics.resolve_graph_labels("평양부 시위에는 조형극과 김선두가 기록되어 있다 ([그래프 사실표]). 날씨는 맑았다 (그래프 사실표).", contexts)
        self.assertIn("(raw_event_info-702, raw_source_info-21405)", text)
        self.assertNotIn("사실표", text)
        self.assertEqual((counts["resolved_ids"], counts["dropped"]), (1, 1))

    def test_ranked_items_preserve_mrr(self):
        self.assertEqual(metrics.evaluate_retrieval_direct({'target_entities': ['유관순']},
                         ['무관한 기록', '유관순 기록'])['entity_mrr'], 0.5)

    def test_average_precision_is_rank_sensitive(self):
        self.assertAlmostEqual(metrics.average_precision([0, 1, 1]), (0.5 + 2 / 3) / 2)
        self.assertEqual(metrics.average_precision([1, 1, 0]), 1)
        self.assertEqual(metrics.average_precision([0, 0]), 0)

    def test_evidence_items_preserve_source_blocks_and_path_order(self):
        block = '<SOURCE_EVIDENCE id="raw_event_info-1">a\nb</SOURCE_EVIDENCE>'
        self.assertEqual(metrics.evidence_items(['path1\npath2\n' + block]), ['path1', 'path2', block])
        self.assertEqual(metrics.evidence_items(['<GRAPH_TOPOLOGY>\ntriple\n</GRAPH_TOPOLOGY>']), ['triple'])
        self.assertEqual(metrics.evidence_items(['<SOURCE_EVIDENCE id="x">cut off']), ['<SOURCE_EVIDENCE id="x">cut off'])


class McpSafety(unittest.TestCase):
    def test_sql_mutations_rejected_before_connecting(self):
        queries = ['WITH x AS (DELETE FROM t RETURNING *) SELECT * FROM x',
                   'SELECT 1; DELETE FROM t', "SELECT set_config('transaction_read_only','off',true)",
                   'SELECT 1 /* comment */', 'SELECTED 1', None]
        with patch.object(mcp_server, '_pg_connection') as connect:
            for query in queries:
                result = asyncio.run(mcp_server.handle_call_tool('query_postgres', {'query': query}))
                self.assertIn('Error:', result[0].text)
            connect.assert_not_called()

    def test_pg_readonly_timeout_and_row_limit(self):
        conn = MagicMock()
        conn.__enter__.return_value = conn
        cur = conn.cursor.return_value.__enter__.return_value
        cur.fetchmany.return_value = [{'n': 1}] * (mcp_server.MAX_ROWS + 1)
        with patch.object(mcp_server, '_pg_connection', return_value=conn):
            result = asyncio.run(mcp_server.handle_call_tool('query_postgres', {'query': 'SELECT 1'}))
        self.assertIn('exceeds', result[0].text)
        conn.set_session.assert_called_once_with(readonly=True)
        self.assertEqual(cur.execute.call_args_list[0].args[0], "SET LOCAL statement_timeout = '15s'")
        conn.close.assert_called_once()

    def test_cypher_mutations_and_procedures_rejected(self):
        with patch.object(mcp_server, '_neo4j_driver') as driver:
            for query in ('MATCH (n) DETACH DELETE n', 'CALL apoc.cypher.run("RETURN 1", {})',
                          'RETURN 1; CREATE ()'):
                with self.assertRaises(ValueError):
                    mcp_server._read_neo4j(query)
            driver.assert_not_called()

    def test_cypher_plan_must_be_readonly(self):
        driver = MagicMock()
        tx = driver.__enter__.return_value.session.return_value.__enter__.return_value.begin_transaction.return_value.__enter__.return_value
        tx.run.return_value.consume.return_value.query_type = 'rw'
        with patch.object(mcp_server, '_neo4j_driver', return_value=driver):
            with self.assertRaises(ValueError):
                mcp_server._read_neo4j('MATCH (n) RETURN n')
        tx.run.assert_called_once_with('EXPLAIN MATCH (n) RETURN n')

    def test_build_credentials_are_not_reused(self):
        with patch.object(mcp_server, 'setting', return_value=''):
            with self.assertRaises(ValueError): mcp_server._pg_connection()
            with self.assertRaises(ValueError): mcp_server._neo4j_driver()


class DcentSafety(unittest.TestCase):
    def test_dcent_sends_the_question_alone_with_the_ablation_flag(self):
        client = MagicMock(url='http://offline.invalid/docent.php')
        client.call.return_value = {"context": "[그래프 사실표]", "context_items": ["[그래프 사실표]"], "text": "answer",
                                    "prompt_chars": 3000, "llm_calls": 2, "graph_chars": 15, "fact_table": "facts",
                                    "graphrag_used": True, "generation_seconds": 1.0}
        with patch.object(systems, '_DCENT', client):
            result = systems.SYSTEMS["two-call"][1]({'query': 'question'})
        action, data = client.call.call_args[0]
        self.assertEqual(action, 'explain')
        self.assertEqual((data['term'], data['two_call'], data['eval']), ('question', '1', '1'))
        self.assertNotIn('evidences', data)
        self.assertEqual((result['contexts'], result['llm_calls'], result['prompt_tokens'], result['fact_table']),
                         (['[그래프 사실표]'], 2, 1000, 'facts'))
        with patch.object(systems, '_DCENT', client):
            one_call = systems.SYSTEMS["dcent"][1]({'query': 'question'})
        self.assertNotIn('fact_table', one_call)   # an empty fact table would mark the answer as failed

    def test_ablations_are_served_by_the_same_endpoint(self):
        self.assertEqual(systems.SERVER_SYSTEMS, {"dcent", *systems.ABLATIONS})
        self.assertEqual(set(systems.SYSTEMS), {*systems.MAIN_SYSTEMS, *systems.ABLATIONS})

    def test_rate_limit_cannot_extend_request_budget(self):
        client = systems.DcentClient('http://offline.invalid')
        client.token = 'offline'
        response = MagicMock(status_code=429, text='limited', headers={'Retry-After': '60'})
        with patch.object(systems.requests, 'post', return_value=response), \
             patch.object(systems.time, 'sleep') as sleep:
            with self.assertRaises(RuntimeError): client.call('narrative', {}, timeout=20)
            sleep.assert_not_called()

    def test_server_model_versions_are_recorded(self):
        client = systems.DcentClient('http://offline.invalid')
        client.token = 'offline'
        response = MagicMock(status_code=200)
        response.json.return_value = {'text': 'answer', 'model_versions': {'dated-server-model': 2}}
        with patch.object(systems.requests, 'post', return_value=response), \
             patch.object(systems, 'MODEL_VERSIONS') as versions:
            client.call('explain', {})
            versions.update.assert_called_once_with({'dated-server-model': 2})

    def test_quoted_incident_names_survive_an_empty_extraction(self):
        question = "'3월 2일 전후 평남 평양부 격문 배포'와 '3월 1일 평남 평양 시내 연합 시위'의 관련 인물은?"
        systems._ENTITY_CACHE.pop(question, None)
        with patch.object(systems, 'call_llm', return_value='```json\n[]\n```'):
            self.assertEqual(systems.question_entities(question),
                             ['3월 2일 전후 평남 평양부 격문 배포', '3월 1일 평남 평양 시내 연합 시위'])

    def test_non_json_reply_is_reported_with_its_body(self):
        client = systems.DcentClient('http://offline.invalid')
        client.token = 'offline'
        response = MagicMock(status_code=200, text='<br /><b>Fatal error</b>: Maximum execution time exceeded')
        response.json.side_effect = ValueError('Expecting value')
        with patch.object(systems.requests, 'post', return_value=response):
            with self.assertRaisesRegex(RuntimeError, 'Maximum execution time'):
                client.call('explain', {})


class PipelineSafety(unittest.TestCase):
    def test_failed_source_stops_build(self):
        with patch.object(ingest, 'get_pg_engine'), patch.object(ingest, 'process_task', return_value=False) as task:
            with self.assertRaises(RuntimeError): ingest.load_sources()
            task.assert_called_once()

    def test_tei_failure_is_not_success(self):
        conn = MagicMock()
        with patch.object(ingest, 'ensure_connection', return_value=conn), \
             patch.object(ingest, 'list_tables', return_value=['raw_test']), \
             patch.object(ingest, 'build_entity_catalog', return_value={}), \
             patch.object(ingest, 'load_table_to_tei', side_effect=RuntimeError('test')):
            with self.assertRaises(RuntimeError): ingest.wrap_tei()
        conn.close.assert_called_once()

    def test_empty_cidoc_run_clears_old_mappings_and_ttl(self):
        generator = cidoc.CidocTimelineGenerator.__new__(cidoc.CidocTimelineGenerator)
        generator.conn = MagicMock()
        generator.cur = MagicMock()
        generator.cur.fetchall.return_value = []
        generator.output_ttl = '/unused'
        generator._ensure_mapping_table = MagicMock()
        generator.g = MagicMock()
        from rdflib import Namespace
        generator.CRM = Namespace('http://example.test/crm/')
        generator.EX = Namespace('http://example.test/data/')
        generator.generate_and_save()
        self.assertEqual(generator.cur.execute.call_args_list[0].args[0], 'DELETE FROM tei_cidoc_mappings')
        generator.conn.commit.assert_called_once()
        generator.g.serialize.assert_called_once_with(destination='/unused', format='turtle')

    def test_cidoc_failure_rolls_back_and_closes(self):
        generator = cidoc.CidocTimelineGenerator.__new__(cidoc.CidocTimelineGenerator)
        generator.conn = MagicMock()
        generator.cur = MagicMock()
        generator._generate_and_save = MagicMock(side_effect=RuntimeError('test'))
        with self.assertRaises(RuntimeError): generator.generate_and_save()
        generator.conn.rollback.assert_called_once()
        generator.conn.close.assert_called_once()
        generator.cur.close.assert_called_once()

    def test_authority_uses_shared_connection(self):
        from pipeline.config import get_pg_connection
        self.assertIs(authority.get_pg_connection, get_pg_connection)

    def test_authority_entry_urls_homonyms_and_hanja_guard(self):
        xml = (
            "<response><total_count>3</total_count><page_count>1</page_count>"
            "<item><id>788</id><name>유중무</name><nameHanja>柳重武</nameHanja><aliases></aliases></item>"
            "<item><name>김영호</name><nameHanja>金永浩</nameHanja><aliases>마일룡(馬一龍), 자 : 경숙(敬淑)</aliases></item>"
            "<item><name>김영호</name><nameHanja>金榮鎬</nameHanja><aliases></aliases></item>"
            "</response>"
        )
        total, pages, items = authority.parse_i815_items(xml)
        self.assertEqual((total, pages, len(items)), (3, 1, 3))
        self.assertEqual(items[0]['url'], 'https://search.i815.or.kr/dictionary/detail.do?id=788')
        self.assertEqual(items[0]['name_hanja'], '柳重武')  # NFKC normalized from 柳重武
        self.assertEqual(items[1]['url'], '')  # no synthesized main.do?searchKeyword= fallback

        smap = authority.build_search_map(items)
        self.assertEqual(len(smap['유중무']), 1)
        self.assertEqual(len(smap['김영호']), 2)  # homonyms are never collapsed into 1
        self.assertEqual(len(smap['마일룡']), 1)
        self.assertNotIn('자', smap)

        # Compatibility Hanja (柳重武) matches standard Hanja (柳重武), whereas homophonous place Hanja (柳洞面 vs 兪東勉) is rejected.
        person_tei = '<p><term><ruby><rb xml:lang="ko-Hani">柳重武</rb><rt xml:lang="ko-Hang">유중무</rt></ruby></term></p>'
        linked = authority.wrap_name_in_tei(person_tei, '유중무', items[0]['url'], name_hanja='柳重武')
        self.assertIn(f'<persName ref="{items[0]["url"]}"><term><ruby>', linked)

        place_tei = '<p><term><ruby><rb xml:lang="ko-Hani">柳洞面</rb><rt xml:lang="ko-Hang">유동면</rt></ruby></term></p>'
        unlinked = authority.wrap_name_in_tei(place_tei, '유동면', 'https://search.i815.or.kr/dictionary/detail.do?id=99', name_hanja='兪東勉')
        self.assertEqual(unlinked, place_tei)

        inside_place = '<p><placeName>유동면</placeName></p>'
        self.assertEqual(authority.wrap_name_in_tei(inside_place, '유동면', 'https://search.i815.or.kr/dictionary/detail.do?id=99'), inside_place)


class CheckpointSafety(unittest.TestCase):
    def test_json_handles_nonfinite_without_corrupting_text(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'result.json'
            write_json(path, {'text': 'NaN is text', 'value': float('nan')})
            self.assertEqual(read_json(path), {'text': 'NaN is text', 'value': None})
            with patch('evaluation.common.os.replace', side_effect=OSError('test')):
                with self.assertRaises(OSError): write_json(path, {'new': True})
            self.assertEqual(read_json(path)['text'], 'NaN is text')
            self.assertEqual(len(list(Path(directory).iterdir())), 1)

    def test_fingerprint_changes_with_dataset_and_uncommitted_code(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(run, 'ROOT', Path(directory)), \
             patch.object(run, '_check_server', return_value=None), \
             patch.object(run, 'setting', side_effect=lambda key, default='': 'offline-snapshot' if key == 'EVAL_DATA_BUILD_ID' else default):
            root = Path(directory)
            (root / 'pipeline').mkdir()
            source = root / 'pipeline/code.py'
            source.write_text('x = 1')
            dataset = root / 'benchmark.json'
            dataset.write_text('[]')
            before = run._fingerprint(dataset, ['passage'])
            source.write_text('x = 2')
            self.assertNotEqual(before['code_sha256'], run._fingerprint(dataset, ['passage'])['code_sha256'])
            dataset.write_text('[{}]')
            self.assertNotEqual(before['dataset_sha256'], run._fingerprint(dataset, ['passage'])['dataset_sha256'])

    def test_judge_retries_malformed_labels_without_coercion(self):
        record = {"query_id": "q", "system": "graph", "model": "test", "user_input": "q",
                  "reference": "fact", "retrieved_contexts": ["irrelevant", "relevant"]}
        response = MagicMock()
        response.json.side_effect = [
            {"message": {"content": '{"relevant":[0.9,1]}'}},
            {"message": {"content": '{"relevant":[0,1]}'}},
        ]
        with patch.object(systems.requests, 'post', return_value=response) as post:
            result = run._judge_one(record, 'offline', 'http://offline.invalid')
        self.assertEqual(post.call_count, 2)
        self.assertEqual(result['context_precision'], 0.5)

    def test_combining_incompatible_runs_is_rejected_before_scoring(self):
        with tempfile.TemporaryDirectory() as directory:
            dirs = [Path(directory) / 'a', Path(directory) / 'b']
            for i, path in enumerate(dirs):
                write_json(path / 'config.json', {'fingerprint': {'code': str(i)}})
            with patch.object(report, '_read_scores') as scores:
                with self.assertRaises(SystemExit): report.report(dirs)
                scores.assert_not_called()

    def test_legacy_data_requires_explicit_snapshot_id(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(run, 'ROOT', Path(directory)), \
             patch.object(run, 'setting', return_value=''):
            with self.assertRaises(SystemExit): run._fingerprint(Path(directory) / 'unused', ['passage'])

    def test_incomplete_build_blocks_evaluation(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(run, 'ROOT', Path(directory)):
            root = Path(directory)
            write_json(root / 'data/output/build_manifest.json', {'complete': False})
            with self.assertRaises(SystemExit): run._fingerprint(root / 'unused', ['passage'])


class AggregationSafety(unittest.TestCase):
    def test_each_incident_is_scored_on_its_own_words(self):
        from evaluation import benchmark
        places = ["도통리", "좌포리", "진안읍", "평지리", "부귀면", "동향면"]
        events = [{"title": f"4월 {i + 1}일 전북 진안군 {pl} 시위", "start_date": f"1919-04-{i + 1:02d}",
                   "place": "전라북도 진안군 성수면", "persons": []} for i, pl in enumerate(places)]
        events.append({"title": "4월 9일 전북 진안군 도통리 시위", "start_date": "1919-04-09", "place": "전라북도 장수군", "persons": []})
        events += [{"title": f"{k}월 1일 {k}리 시위", "start_date": f"1919-0{k}-01", "place": "미국 캘리포니아", "persons": []} for k in range(3, 9)]
        with patch.object(benchmark, 'load_events_from_pg', return_value=events):
            items = benchmark.aggregation_questions(5, 42, set(), "Q")
        self.assertEqual(len(items), 1)
        item = items[0]
        self.assertEqual(item["gold_facts"][:2], ["기록된 사건 수: 6건", "1919-04-01 도통리"])
        one = "4월 1일 도통리에서 시위가 일어났다."
        self.assertEqual(metrics.evaluate_faithfulness(one, item["gold_facts"], item["query"])[1], 1)
        with patch.object(benchmark, 'load_events_from_pg', return_value=events):
            self.assertEqual(benchmark.aggregation_questions(5, 42, {"전라북도 진안군"}, "Q"), [])


if __name__ == '__main__':
    with contextlib.redirect_stdout(io.StringIO()):
        unittest.main()
