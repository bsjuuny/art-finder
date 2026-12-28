<?php
/**
 * Naver Search API Proxy for KOPIS / Art Finder
 * Place this file in your Cafe24 hosting (/artfinder/naver_proxy.php)
 */

// 같은 출처의 화면만 쓴다. 다른 출처용 CORS 허용 헤더는 보내지 않는다.
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// -------------------------------------------------------------
// [중요] 네이버 API 키는 naver_proxy_config.php(git 제외, prebuild 가 .env 에서 생성)에 있다.
// 서버 환경변수 NAVER_CLIENT_ID / NAVER_CLIENT_SECRET 가 있으면 그쪽을 먼저 쓴다(2026-10-07).
// -------------------------------------------------------------
// 웹 루트 밖(<홈>/proxy-private/artfinder/)에 옮겨 둔 설정이 있으면 먼저 읽는다. 없으면 기존 위치.
$__privateFile = dirname(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : __DIR__) . '/proxy-private/artfinder/naver_proxy_config.php';
$__configFile = @is_file($__privateFile) ? $__privateFile : __DIR__ . '/naver_proxy_config.php';
if (file_exists($__configFile)) {
    require $__configFile;
}
$CLIENT_ID = getenv('NAVER_CLIENT_ID') ?: (defined('NAVER_CLIENT_ID') ? NAVER_CLIENT_ID : '');
$CLIENT_SECRET = getenv('NAVER_CLIENT_SECRET') ?: (defined('NAVER_CLIENT_SECRET') ? NAVER_CLIENT_SECRET : '');

if (empty($CLIENT_ID) || empty($CLIENT_SECRET)) {
    http_response_code(500);
    echo json_encode(['error' => 'Naver API credentials are not configured', 'items' => []]);
    exit();
}

// 호출 상한(IP별 분당, 전체 하루). 기록 파일을 못 쓰면 통과시킨다(서비스가 멈추지 않게).
function proxy_over_limit($name, $perMinute, $perDay) {
    $fp = @fopen(sys_get_temp_dir() . '/' . $name . '_' . md5(__DIR__) . '.json', 'c+');
    if (!$fp) {
        // 상한 없이 통과시키되(서비스 유지) 기록을 남긴다.
        error_log('[proxy limit] cannot open counter file; limit is off');
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        error_log('[proxy limit] cannot lock counter file; limit is off');
        return false;
    }
    $state = json_decode((string) stream_get_contents($fp), true);
    $day = date('Ymd');
    $minute = date('YmdHi');
    if (!is_array($state) || !isset($state['day']) || $state['day'] !== $day) {
        $state = array('day' => $day, 'total' => 0, 'minute' => $minute, 'ips' => array());
    }
    if ($state['minute'] !== $minute) {
        $state['minute'] = $minute;
        $state['ips'] = array();
    }
    // IP 원문은 남기지 않는다.
    $ip = substr(hash('sha256', $day . __DIR__ . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '')), 0, 16);
    $count = (isset($state['ips'][$ip]) ? $state['ips'][$ip] : 0) + 1;
    $over = $count > $perMinute || $state['total'] >= $perDay;
    if (!$over) {
        $state['ips'][$ip] = $count;
        $state['total']++;
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($state));
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $over;
}

$query = isset($_GET['query']) && is_string($_GET['query']) ? $_GET['query'] : '';
$display = isset($_GET['display']) ? min(100, max(1, (int) $_GET['display'])) : 10;
$sort = isset($_GET['sort']) && $_GET['sort'] === 'date' ? 'date' : 'sim'; // 'sim'(유사도순), 'date'(최신순)
$type    = isset($_GET['type'])    ? $_GET['type']          : 'blog';

if (empty($query)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing query parameter', 'items' => []]);
    exit();
}

$allowedTypes = ['blog', 'webkr'];
if (!in_array($type, $allowedTypes, true)) {
    $type = 'blog';
}

if (strlen($query) > 300) {
    http_response_code(400);
    echo json_encode(array('error' => 'Query too long', 'items' => array()));
    exit();
}

$__dayLimit = (int) getenv('PROXY_DAILY_LIMIT') ?: 5000;
if (proxy_over_limit('artfinder_naver', 60, $__dayLimit)) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(array('error' => 'Too many requests', 'items' => array()));
    exit();
}

// Build the full Naver API URL
$baseUrl = 'https://openapi.naver.com/v1/search/' . $type . '.json';
$params  = ['query' => $query, 'display' => $display];
if ($type === 'blog') {
    $params['sort'] = $sort;
}
$fullUrl = $baseUrl . '?' . http_build_query($params);

// Make the request to Naver API
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $fullUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
// 인증 헤더가 다른 주소로 따라가지 않게 리다이렉트를 따르지 않는다.
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
// TLS 인증서 검증은 cURL 기본값(켜짐)을 그대로 쓴다. 서버의 CA 목록이 낡았으면 PROXY_CA_BUNDLE 로 지정한다.
if (getenv('PROXY_CA_BUNDLE')) {
    curl_setopt($ch, CURLOPT_CAINFO, getenv('PROXY_CA_BUNDLE'));
}
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

// Set Naver specific headers
curl_setopt($ch, CURLOPT_HTTPHEADER, array(
    'X-Naver-Client-Id: ' . $CLIENT_ID,
    'X-Naver-Client-Secret: ' . $CLIENT_SECRET
));

$response = curl_exec($ch);
if ($response === false) {
    // 주소에는 키가 들어 있으므로 오류 번호만 남긴다.
    error_log('[artfinder proxy] curl errno ' . curl_errno($ch));
}
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

// Check for errors
if ($error) {
    http_response_code(500);
    error_log('[artfinder proxy] upstream request failed');
    echo json_encode(['error' => 'upstream request failed', 'items' => []]);
    exit();
}

// Return the response as JSON
http_response_code($httpCode);
header('Content-Type: application/json; charset=utf-8');
if ($httpCode === 200) {
    header('Cache-Control: public, max-age=300');
}
echo $response;
?>