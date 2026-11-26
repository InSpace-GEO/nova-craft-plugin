<?php
use InSpace\NovaCraft\Connection;
use InSpace\NovaCraft\LayoutRules;

require __DIR__.'/../src/Connection.php';
require __DIR__.'/../src/LayoutRules.php';
$root = sys_get_temp_dir().'/nova-owners-'.bin2hex(random_bytes(8));
$directory = $root.'/connection';
$key = random_bytes(32);
$scope = ['en','section','entry'];
$read = ['operation'=>'read','contentType'=>'service'];
$save = ['operation'=>'save','revision'=>'0','purpose'=>'h1','instructions'=>'First connection.']+$read;
$layout = fn ($input) => Connection::layout($directory,$key,$scope,'heading',$input,['heading'=>true],[]);
$site = '00000000-0000-4000-8000-000000000001';
$connect = fn ($origin,$site,$token) => Connection::handle($directory,$key,['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>$token]);
function verify(bool $value): void { if (!$value) { throw new RuntimeException('Layout ownership regression.'); } }
try {
    LayoutRules::handle($root.'/nova-layouts',$scope,'heading',$save,['heading'=>true],[],true);
    verify($layout($read)['revision'] === 1);
    $first = $connect('https://first.example',$site,'local-a')['layoutOwner'];
    $saved = $layout($read);
    verify($saved['revision'] === 1 && $saved['layoutOwner'] === $first);
    $projection = $layout(['operation'=>'project','name'=>'Example','layoutOwner'=>$first]+$read);
    // Simulate upgrading a connected installation whose encrypted state predates layout ownership.
    $path = $directory.'/connection.bin';
    $cipherKey = hash_hkdf('sha256',$key,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'NOVA posting connection');
    $bytes = file_get_contents($path);
    $state = json_decode(sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),$cipherKey),true,flags:JSON_THROW_ON_ERROR);
    unset($state['legacy_layout_owner']);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    file_put_contents($path,$nonce.sodium_crypto_secretbox(json_encode($state,JSON_THROW_ON_ERROR),$nonce,$cipherKey));
    $second = $connect('https://second.example',$site,'local-b')['layoutOwner'];
    verify($second !== $first && $layout($read)['revision'] === 0);
    verify($layout(['layoutOwner'=>$second,'instructions'=>'Second connection.']+$save)['revision'] === 1);
    foreach (['save','sync'] as $operation) {
        try {
            if ($operation === 'sync') { Connection::syncLayout($directory,$key,$scope,$projection); }
            else { $layout(['layoutOwner'=>$first,'revision'=>'1']+$save); }
            throw new LogicException('Stale editor succeeded.');
        } catch (RuntimeException $e) { verify(str_contains($e->getMessage(),'connection changed')); }
    }
    verify($connect('https://second.example',$site,'rotated')['layoutOwner'] === $second);
    verify($layout($read)['rule']['instructions'] === 'Second connection.');
    $connect('https://second.example','00000000-0000-4000-8000-000000000002','local-c');
    verify($layout($read)['revision'] === 0);
    $connect('https://first.example',$site,'local-a');
    verify($layout($read) === $saved);
    echo "Existing layouts, connection switching, stale save and sync, and token rotation passed.\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
}
