<?php

use InSpace\NovaCraft\PublicationPolicy;

require __DIR__ . '/../src/PublicationPolicy.php';

// An optional reference file enables differential testing against the pinned WordPress implementation.
if (isset($argv[1])) {
    define('ABSPATH', __DIR__);
    require $argv[1];
}
$cases = [
    ['/services/example', [], 'draft', '', 'draft'],
    ['/services/example', ['publication_status' => 'publish'], 'draft', '', 'publish'],
    ['/services/example', ['publication_status' => 'draft'], 'publish', 'publish', 'publish'],
    ['/de/lorem-ipsum-demo-service/', [], 'publish', 'publish', 'draft'],
    ['/lorem-ipsum-demo-category', ['publication_status' => 'publish'], 'publish', '', 'draft'],
    ['/lorem-ipsum-demo-service', ['publication_status' => 'publish'], 'draft', 'publish', 'publish'],
    ['/lorem-ipsum-demo-service-2', [], 'publish', '', 'publish'],
    ['/real?preview=/lorem-ipsum-demo-service', [], 'publish', '', 'publish'],
    ['/de/LOREM-IPSUM-DEMO-INFORMATIVE%2f', [], 'publish', '', 'draft'],
    ['/lorem-ipsum-demo-service', ['publication_status' => null], 'publish', '', 'unsupported'],
];
foreach ($cases as [$url, $data, $configured, $existing, $expected]) {
    $snapshot = $data + ['url' => $url];
    $actual = PublicationPolicy::resolve($snapshot, $configured, $existing);
    if ($expected !== $actual) {
        throw new RuntimeException("Unexpected publication status for $url");
    }
    if (isset($argv[1]) && Nova_Bridge_Suite_Publication_Policy::publication($snapshot, $configured, $existing) !== $actual) {
        throw new RuntimeException("WordPress publication behavior differs for $url");
    }
}
echo count($cases) . " publication policy cases passed\n";
