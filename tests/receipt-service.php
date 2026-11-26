<?php
$file = getenv('NOVA_TEST_RECEIPTS');
if (is_file($file.'.snapshot') && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer local-receipt-test') { http_response_code(403); return; }
    $bytes = file_get_contents($file.'.snapshot');
    $snapshot = json_decode($bytes,true,flags:JSON_THROW_ON_ERROR);
    $base = '/v1/sites/'.$snapshot['site_id'].'/deliveries';
    $uri = $_SERVER['REQUEST_URI'];
    header('Content-Type: application/json');
    $gone = '00000000-0000-4000-8000-0000000000de';
    $conflict = '00000000-0000-4000-8000-0000000000dc';
    if ($uri === $base.'/'.$conflict) { http_response_code(412); return; }
    if ($uri === $base.'/'.$gone) { http_response_code(410); return; }
    if ($uri === $base.'?limit=10' || $uri === $base.'?limit=10&cursor=1') {
        $item = array_intersect_key($snapshot,array_flip(['id','source_sha256','content_item_version_id'])) + ['created_at'=>'2026-01-01T00:00:00Z'];
        echo json_encode(['items'=>str_contains($uri,'cursor=') ? [] : [['id'=>$gone]+$item,['id'=>$conflict]+$item,$item],'next_cursor'=>'1'],JSON_THROW_ON_ERROR);
    } elseif ($uri === $base.'/'.$snapshot['id']) {
        header('ETag: "'.hash('sha256',$bytes).'"');
        header('X-Nova-Attempt-Id: 00000000-0000-4000-8000-000000000007');
        echo $bytes;
    } else { http_response_code(404); }
    return;
}
$event = json_decode(file_get_contents('php://input'),true,flags:JSON_THROW_ON_ERROR);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/sites/'.$event['site_id'].'/deliveries/'.$event['delivery_id'].'/events'
    || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer local-receipt-test') { http_response_code(403); return; }
$history = is_file($file) ? json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR) : [];
$history[] = $event;
file_put_contents($file,json_encode($history,JSON_THROW_ON_ERROR));
if ($event['kind'] === 'publication_succeeded' && is_file($file.'.denied')) {
    unlink($file.'.denied');
    http_response_code(403);
    return;
}
if ($event['kind'] === 'publication_succeeded' && is_file($file.'.conflict')) {
    unlink($file.'.conflict');
    http_response_code(409);
    return;
}
if ($event['kind'] === 'publication_failed' && is_file($file.'.withdraw')) {
    unlink($file.'.withdraw');
    http_response_code(410);
    return;
}
if ($event['kind'] === 'publication_failed' && is_file($file.'.lose-failure-ack')) {
    unlink($file.'.lose-failure-ack');
    header('Retry-After: 900');
    http_response_code(503);
    return;
}
if (!is_file($file.'.snapshot')) {
    if (count($history) === 1) {
        http_response_code(202);
        echo json_encode(['event_id'=>'wrong-event-id']);
        return;
    }
    if (in_array(count($history),[2,4],true)) { http_response_code(503); return; }
    if ($history[count($history)-2] !== $event) { http_response_code(409); return; }
}
http_response_code(202);
header('Content-Type: application/json');
echo json_encode(array_intersect_key($event,array_flip(['kind','site_id','delivery_id','attempt_id','event_id'])) +
    ['status'=>'pending','accepted_at'=>'2026-01-01T12:00:00Z'],JSON_THROW_ON_ERROR);
