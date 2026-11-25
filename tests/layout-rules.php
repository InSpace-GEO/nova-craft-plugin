<?php

use InSpace\NovaCraft\LayoutRules;

require __DIR__ . '/../src/LayoutRules.php';
$dir = sys_get_temp_dir() . '/nova-rules-' . bin2hex(random_bytes(8));
$scope = ['en', 'service-example'];
$save = ['operation' => 'save', 'revision' => '0', 'purpose' => 'h1', 'instructions' => 'Use the page heading.', 'contentType' => 'service'];
$read = ['operation' => 'read', 'contentType' => 'service'];
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
try {
    $initial = LayoutRules::handle($dir, $scope, 'heading', $save);
    check($initial['revision'] === 1, 'First save must create revision one.');
    check(LayoutRules::handle($dir, $scope, 'heading', $read) === $initial, 'Reload must preserve the saved rule.');
    check(LayoutRules::handle($dir, $scope, 'heading', ['revision' => '1'] + $save) === $initial, 'Unchanged saves must be idempotent.');
    check(LayoutRules::handle($dir, $scope, 'body', $save)['conflict'] === true, 'A stale field save must be refused.');
    $second = LayoutRules::handle($dir, $scope, 'body', ['revision' => '1', 'purpose' => 'content'] + $save);
    check($second['revision'] === 2, 'Distinct field changes must increment the revision.');
    check(LayoutRules::handle($dir, $scope, 'heading', $read)['rule'] === $initial['rule'], 'Editing one field must preserve its sibling.');
    check(LayoutRules::handle($dir, $scope, 'heading', ['contentType' => 'category'] + $read)['revision'] === 0, 'Content types must remain isolated.');
    check(LayoutRules::handle($dir, ['de','service-example'], 'heading', $read)['revision'] === 0, 'Native scopes must remain isolated.');
    $removed = LayoutRules::handle($dir, $scope, 'body', ['revision' => '2', 'purpose' => 'unmapped'] + $save);
    check($removed['rule'] === null && $removed['mappedFields'] === ['heading'], 'Unmapping must preserve other saved fields.');
    echo "9 layout revision checks passed\n";
} finally {
    foreach (glob($dir . '/*') as $scopeDirectory) {
        foreach (glob($scopeDirectory . '/*') as $file) { unlink($file); }
        rmdir($scopeDirectory);
    }
    rmdir($dir);
}
