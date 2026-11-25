<?php
use InSpace\NovaCraft\Connection;
require __DIR__.'/../src/Connection.php';
require __DIR__.'/../src/DeliveryPage.php';
$dir = sys_get_temp_dir().'/nova-connection-'.bin2hex(random_bytes(12));
$key = random_bytes(32);
$save = ['operation'=>'save','base_url'=>'https://posting.example.test','site_id'=>'aaaabbbb-2222-4333-8444-555566667777',
    'token'=>'fixture-token','webhook_secret'=>'fixture-secret'];
function verify(bool $ok): void { if (!$ok) { throw new RuntimeException('Connection regression.'); } }
try {
    verify(!Connection::handle($dir,$key,[])['has_token']);
    $view = Connection::handle($dir,$key,$save);
    verify($view['has_token'] && $view['has_secret'] && !str_contains(json_encode($view), 'fixture-token'));
    verify(!str_contains(file_get_contents($dir.'/connection.bin'), 'fixture-token'));
    Connection::handle($dir,$key,['token'=>'','webhook_secret'=>'']+$save);
    verify(Connection::inspection($dir,$key,['operation'=>'cliCredentials'])['token']==='fixture-token');
    try { Connection::handle($dir,$key,['operation'=>'cliCredentials']); throw new LogicException('Credential disclosure'); }
    catch (InvalidArgumentException $expected) {}
    try { Connection::handle($dir,$key,['base_url'=>'https://elsewhere.example.test','token'=>'']+$save); throw new LogicException('Unexpected switch'); }
    catch (InvalidArgumentException $expected) {}
    Connection::inspection($dir,$key,['operation'=>'cliLog','message'=>'Snapshot verified','id'=>'example']+$save);
    verify(Connection::handle($dir,$key,[])['log'][0]['message']==='Snapshot verified');
    if ($origin = getenv('NOVA_FIXTURE_ORIGIN')) {
        $fixture = ['base_url'=>$origin,'site_id'=>'00000000-0000-4000-8000-000000000001','token'=>'local-fixture'] + $save;
        Connection::handle($dir,$key,$fixture);
        $history = Connection::handle($dir,$key,['operation'=>'refresh']);
        verify(count($history['events']) === 1 && $history['events'][0]['version'] === '27');
        verify(Connection::handle($dir,$key,[])['events'] === $history['events']);
        verify($history['log'] === []);
        $second = Connection::handle($dir,$key,['operation'=>'refresh']);
        verify($second['events'] === $history['events'] && !$second['more_history']);
    }
    echo "Connection storage and inspection log checks passed\n";
} finally {
    foreach (glob($dir.'/*') as $file) { unlink($file); }
    rmdir($dir);
}
