<?php
// Loopback test server started by template-sync.php.
if (PHP_SAPI !== 'cli-server' || !getenv('NOVA_TEST_TEMPLATE_STATE')) { http_response_code(404); exit; }
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture') { http_response_code(401); exit; }
$file = getenv('NOVA_TEST_TEMPLATE_STATE');
$state = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
$path = str_replace('/v1/sites/00000000-0000-4000-8000-000000000001', '', $_SERVER['REQUEST_URI']);
$method = $_SERVER['REQUEST_METHOD'];
$id = '00000000-0000-4000-8000-000000000002';
$data = json_decode(file_get_contents('php://input'), true);
if ($path === '/templates' && $method === 'POST' && !$state['template']) {
    $state['template'] = $data + ['id'=>$id,'revision'=>1,'retired_at'=>null];
    $record = $state['template'];
    http_response_code(201);
} elseif ($path === '/template-defaults' || $path === '/templates/'.$id) {
    $key = $path === '/template-defaults' ? 'settings' : 'template';
    $record = $state[$key];
    if ($method === 'PUT') {
        if (($_SERVER['HTTP_IF_MATCH'] ?? '') !== '"'.$record['revision'].'"') { http_response_code(412); exit; }
        if ($key === 'settings' && is_file($file.'.reject-next')) {
            unlink($file.'.reject-next');
            http_response_code(503);
            exit;
        }
        $record = $data + ['revision'=>$record['revision']+1] + $record;
        $state[$key] = $record;
    }
} else { http_response_code(409); exit; }
file_put_contents($file, json_encode($state));
if ($method === 'PUT' && $path === '/template-defaults' && is_file($file.'.lose-ack')) {
    unlink($file.'.lose-ack');
    http_response_code(503);
    exit;
}
header('ETag: "'.$record['revision'].'"');
if ($method === 'GET' && $path === '/template-defaults' && ($_SERVER['HTTP_X_NOVA_INCLUDE_TEMPLATE_ROUTES'] ?? '') !== '1') {
    unset($record['routes']);
}
header('Content-Type: application/json');
if ($method === 'GET' && isset($record['routes'])) { $record['routes'] = array_reverse($record['routes']); }
echo json_encode($record);
