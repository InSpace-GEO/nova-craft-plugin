<?php

// Synthetic posting-service fixture for the loopback smoke test.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$site = '00000000-0000-4000-8000-000000000001';
$id = '00000000-0000-4000-8000-000000000002';
$item = ['id' => $id, 'content_item_version_id' => '27', 'source_sha256' => str_repeat('a', 64), 'created_at' => '2026-01-01T00:00:00Z'];
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer local-fixture') {
    http_response_code(401);
    exit;
}
$path = "/v1/sites/$site/deliveries";
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] === "$path?limit=100") {
    echo json_encode(['items' => [$item], 'next_cursor' => '1']);
} elseif ($_SERVER['REQUEST_URI'] === "$path?limit=100&cursor=1") {
    echo json_encode(['items' => [], 'next_cursor' => '1']);
} elseif ($_SERVER['REQUEST_URI'] === "$path/$id") {
    $bytes = json_encode($item + ['site_id' => $site]);
    header('X-Nova-Attempt-Id: 00000000-0000-4000-8000-000000000003');
    header('ETag: "' . hash('sha256', $bytes) . '"');
    echo $bytes;
} else {
    http_response_code(404);
}
