<?php
/**
 * docent.php — 3.1 운동 역사 도슨트 API 라우터 및 프론트엔드 서빙
 *
 * 모듈 구조:
 * - includes/config.php   : 환경변수, 세션, 포커스 및 언어 설정
 * - includes/security.php : CSRF, Origin 검증, Rate-Limit, Sanitize
 * - includes/database.php : Neo4j, PostgreSQL 접속 및 메타데이터 캐시
 * - includes/llm.php      : 생성 모델 호출 (Gemini / DeepSeek / Ollama)
 * - includes/retriever.php: 원천 기록 검색 (로컬 검색 서비스, pipeline/retriever_server.py)
 * - includes/prompts.php  : 4개 언어별 RAG 해설 프롬프트 템플릿
 * - includes/helpers.php  : 노드맵, 엣지, evidence, merge, prefetch 등 그래프 처리
 * - includes/actions.php  : AJAX 액션 핸들러 (analyze, graph, pg_prefetch, explain, node_detail)
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/llm.php';
require_once __DIR__ . '/includes/retriever.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/prompts.php';
require_once __DIR__ . '/includes/actions.php';

// ── 1. CORS Preflight ──
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    docent_check_same_origin();
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

// ── 2. CSRF Token Endpoint (프론트엔드 토큰 초기화) ──
if (isset($_GET['csrf']) || (isset($_GET['ajax']) && $_GET['ajax'] === 'csrf')) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    if (!docent_check_same_origin()) {
        http_response_code(403);
        echo json_encode(['error' => '접속 출처가 올바르지 않습니다.'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
        exit;
    }
    $token = docent_generate_csrf_token();
    $_SESSION['docent_csrf'] = $token;
    $token_response = ['csrf_token' => $token];
    if (get_cfg('DOCENT_EVAL_MODE', '0') === '1') {
        $files = array_merge(glob(__DIR__ . '/includes/*.php'), glob(__DIR__ . '/includes/*.json'), [__FILE__]);
        sort($files);
        $hash = hash_init('sha256');
        foreach ($files as $file) hash_update_file($hash, $file);
        // The data build the server reads: DOCENT_DATA_BUILD_ID if set (a snapshot without a manifest),
        // otherwise the completed build recorded by `python -m pipeline build`.
        $data_build_id = get_cfg('DOCENT_DATA_BUILD_ID', '');
        if ($data_build_id === '') {
            $manifest = json_decode((string)@file_get_contents(__DIR__ . '/data/output/build_manifest.json'), true);
            if (is_array($manifest) && !empty($manifest['complete'])) $data_build_id = (string)($manifest['build_id'] ?? '');
        }
        $token_response['evaluation'] = [
            'model' => docent_llm_model(),
            'context_chars' => (int)get_cfg('DOCENT_CONTEXT_CHARS', '11000'),
            'graph_chars' => (int)get_cfg('DOCENT_GRAPH_CHARS', '2500'),
            'path_records' => (int)get_cfg('DOCENT_PATH_RECORDS', '3'),
            'retriever_top_k' => (int)get_cfg('DOCENT_RETRIEVER_TOP_K', '23'),
            // 기록 검색기 색인(청크 수·다이제스트·모델). 평가는 이것이 없으면 시작하지 않는다.
            'retriever_index' => (function () { try { return docent_retriever_index(); } catch (\Throwable $e) { return null; } })(),
            'analysis_temperature' => (float)get_cfg('GEMINI_TEMPERATURE', '0.1'),
            'analysis_top_p' => (float)get_cfg('GEMINI_TOP_P', '0.85'),
            'code_sha256' => hash_final($hash),
            'data_build_id' => $data_build_id,
        ];
    }
    echo json_encode($token_response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
    exit;
}

// ── 3. AJAX Dispatcher ──
if (isset($_GET['ajax'])) {
    $action = strtolower((string)($_GET['ajax'] ?? ''));

    // 공통 보안 게이트 통과 (Method, Action 화이트리스트, Origin, CSRF, Rate-limit)
    docent_security_gate($action);

    $is_stream_req = isset($_POST['stream']) || isset($_GET['stream']);
    if (!$is_stream_req) {
        header('Content-Type: application/json; charset=utf-8');
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');

    $capture_eval = get_cfg('DOCENT_EVAL_MODE', '0') === '1' && !$is_stream_req;
    $show_details = get_cfg('DOCENT_EVAL_MODE', '0') === '1' || get_cfg('APP_DEBUG', '0') === '1';

    // Warnings and fatal errors must not be printed into a JSON response: a client would see a body
    // that is not JSON. They go to the log, and a fatal error (time limit, memory) becomes a JSON 500.
    ini_set('display_errors', '0');
    register_shutdown_function(function () use ($action, $show_details, $is_stream_req) {
        $err = error_get_last();
        if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        while (ob_get_level()) ob_end_clean();
        error_log(sprintf('Docent AJAX fatal [%s]: %s in %s:%d', $action, $err['message'], basename($err['file']), $err['line']));
        $resp = ['error' => '요청을 처리하는 중 서버 오류가 발생했습니다. 잠시 후 다시 시도해 주세요.'];
        if ($show_details) {
            $resp['details'] = ['class' => 'FatalError', 'message' => $err['message'], 'file' => basename($err['file']), 'line' => $err['line']];
        }
        if ($is_stream_req) {
            if (!headers_sent()) header('Content-Type: text/event-stream; charset=utf-8');
            echo 'data: ' . json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE) . "\n\n";
            flush();
            return;
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
    });

    if ($capture_eval) ob_start();
    try {
        match ($action) {
            'analyze'     => handle_action_analyze(),
            'graph'       => handle_action_graph(),
            'pg_prefetch' => handle_action_pg_prefetch(),
            'explain'     => handle_action_explain(),
            'node_detail' => handle_action_node_detail(),
            'narrative'   => handle_action_narrative(),
            default       => throw new InvalidArgumentException("Unknown action: {$action}"),
        };
        if ($capture_eval) {
            $body = ob_get_clean();
            $data = json_decode($body, true);
            if (is_array($data) && !array_is_list($data)) {
                $data['model_versions'] = $GLOBALS['docent_model_versions'] ?? new stdClass();
                echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
            } else { echo $body; }
        }
    } catch (\Throwable $e) {
        if ($capture_eval && ob_get_level()) ob_end_clean();
        $detail_msg = $e->getMessage();
        $file_name = basename($e->getFile());
        $line_no = $e->getLine();
        $class_name = get_class($e);
        error_log(sprintf('Docent AJAX failure [%s]: [%s] %s in %s:%d', $action, $class_name, $detail_msg, $file_name, $line_no));
        if (isset($_POST['stream']) || isset($_GET['stream'])) {
            header('Content-Type: text/event-stream; charset=utf-8');
            echo "data: " . json_encode(['error' => '해설 생성이 중단되었습니다. 다시 시도해 주세요.'], JSON_UNESCAPED_UNICODE) . "\n\n";
            exit;
        }
        http_response_code(500);
        $error_response = ["error" => "요청을 처리하는 중 서버 오류가 발생했습니다. 잠시 후 다시 시도해 주세요."];
        if ($show_details) {
            $error_response["details"] = [
                "class" => $class_name,
                "message" => $detail_msg,
                "file" => $file_name,
                "line" => $line_no
            ];
        }
        echo json_encode($error_response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_IGNORE);
    }
    exit;
}

// ── 4. HTML Frontend 렌더링 ──
$token = !empty($_SESSION['docent_csrf']) ? $_SESSION['docent_csrf'] : docent_generate_csrf_token();
$_SESSION['docent_csrf'] = $token;
$csrf_token = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
$html_file = file_exists(__DIR__ . '/index.html') && !str_contains((string)@file_get_contents(__DIR__ . '/index.html'), 'docent-frame')
    ? __DIR__ . '/index.html'
    : (file_exists(__DIR__ . '/docent.html') ? __DIR__ . '/docent.html' : __DIR__ . '/index.html');

if (file_exists($html_file)) {
    $html = (string)file_get_contents($html_file);
    $asset_ver = (string)max((int)@filemtime(__DIR__ . '/static/docent.js'), (int)@filemtime(__DIR__ . '/static/docent.css'), 1);
    $html = str_replace('?v=dev', '?v=' . $asset_ver, $html);
    echo str_replace(
        '<head>',
        "<head>\n    <script>window.__PRELOADED_CSRF__ = '{$csrf_token}';</script>",
        $html
    );
    exit;
}

http_response_code(404);
echo "docent.html not found.";
