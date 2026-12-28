<?php
/**
 * Simple CORS Proxy for Art Finder API
 * Place this file in your Cafe24 hosting (/artfinder/proxy.php)
 */

// 같은 출처의 화면만 쓴다. 다른 출처용 CORS 허용 헤더는 보내지 않는다.
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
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

// Get the target URL from query parameter
$path = isset($_GET['path']) && is_string($_GET['path']) ? $_GET['path'] : '';

if (empty($path)) {
    http_response_code(400);
    echo 'Error: Missing path parameter';
    exit();
}

// ─── 서버사이드 API 키 ─── 클라이언트가 전달한 serviceKey는 무시
// 키는 서버 환경변수 CULTURE_API_KEY, 없으면 culture_proxy_config.php(git 제외, prebuild 가 .env 에서 생성)에서 읽는다(2026-10-07).
// 공공데이터포털 Decoding 형태 — 아래 http_build_query 가 인코딩한다.
// 웹 루트 밖(<홈>/proxy-private/artfinder/)에 옮겨 둔 설정이 있으면 먼저 읽는다. 없으면 기존 위치.
$__privateFile = dirname(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : __DIR__) . '/proxy-private/artfinder/culture_proxy_config.php';
$__configFile = @is_file($__privateFile) ? $__privateFile : __DIR__ . '/culture_proxy_config.php';
if (file_exists($__configFile)) {
    require $__configFile;
}
$API_KEY = getenv('CULTURE_API_KEY') ?: (defined('CULTURE_API_KEY') ? CULTURE_API_KEY : '');
if ($API_KEY === '') {
    http_response_code(500);
    echo 'Error: API key is not configured';
    exit();
}

// 허용된 path 목록 (Path traversal 방지)
$allowedPaths = ['/period2', '/detail2'];
if (!in_array($path, $allowedPaths, true)) {
    http_response_code(400);
    echo 'Error: Invalid path';
    exit();
}

// Build the full API URL
$baseUrl = 'https://apis.data.go.kr/B553457/cultureinfo';
$fullUrl = $baseUrl . $path;

// 쓰는 매개변수만 넘긴다(배열·긴 값 제외). serviceKey/service 등 클라이언트 키는 목록에 없어 버려진다.
$queryParams = array();
foreach (array('PageNo', 'numOfrows', 'from', 'to', 'keyword', 'serviceTp', 'sido', 'seq') as $name) {
    if (isset($_GET[$name]) && is_string($_GET[$name]) && strlen($_GET[$name]) <= 300) {
        $queryParams[$name] = $_GET[$name];
    }
}
if (isset($queryParams['numOfrows'])) {
    $queryParams['numOfrows'] = min(100, max(1, (int) $queryParams['numOfrows']));
}
// 서버에서 API 키 주입
$queryParams['serviceKey'] = $API_KEY;

$fullUrl .= '?' . http_build_query($queryParams);

$__dayLimit = (int) getenv('PROXY_DAILY_LIMIT') ?: 5000;
if (proxy_over_limit('artfinder_culture', 120, $__dayLimit)) {
    http_response_code(429);
    header('Retry-After: 60');
    echo 'Error: Too many requests';
    exit();
}

// Make the request to API
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $fullUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
// TLS 인증서 검증은 cURL 기본값(켜짐)을 그대로 쓴다. 서버의 CA 목록이 낡았으면 PROXY_CA_BUNDLE 로 지정한다.
if (getenv('PROXY_CA_BUNDLE')) {
    curl_setopt($ch, CURLOPT_CAINFO, getenv('PROXY_CA_BUNDLE'));
}
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

// Set headers
curl_setopt($ch, CURLOPT_HTTPHEADER, array(
    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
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
    echo 'Error: upstream request failed';
    exit();
}

// Return the response
http_response_code($httpCode);
// The API returns XML usually
header('Content-Type: application/xml; charset=utf-8');
if ($httpCode === 200) {
    header('Cache-Control: public, max-age=300');
}
echo $response;
?>
