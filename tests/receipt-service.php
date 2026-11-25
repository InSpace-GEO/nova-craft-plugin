<?php
$file = getenv('NOVA_TEST_RECEIPTS');
$event = json_decode(file_get_contents('php://input'),true,flags:JSON_THROW_ON_ERROR);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/sites/'.$event['site_id'].'/deliveries/'.$event['delivery_id'].'/events'
    || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer local-receipt-test') { http_response_code(403); return; }
$history = is_file($file) ? json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR) : [];
$history[] = $event;
file_put_contents($file,json_encode($history,JSON_THROW_ON_ERROR));
if (count($history) === 1) {
    http_response_code(202);
    echo json_encode(['event_id'=>'wrong-event-id']);
    return;
}
if (in_array(count($history),[2,4],true)) { http_response_code(503); return; }
if ($history[count($history)-2] !== $event) { http_response_code(409); return; }
http_response_code(202);
header('Content-Type: application/json');
echo json_encode(array_intersect_key($event,array_flip(['kind','site_id','delivery_id','attempt_id','event_id'])) +
    ['status'=>'pending','accepted_at'=>'2026-01-01T12:00:00Z'],JSON_THROW_ON_ERROR);
