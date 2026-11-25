<?php
use InSpace\NovaCraft\Connection;
use InSpace\NovaCraft\ReadyWake;

require __DIR__.'/../src/Connection.php';
require __DIR__.'/../src/ReadyWake.php';

$directory = sys_get_temp_dir().'/nova-ready-test-'.bin2hex(random_bytes(8));
$key = random_bytes(32);
$origin = 'https://example.test';
$site = '00000000-0000-4000-8000-000000000001';
$secret = bin2hex(random_bytes(32));
$settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>'fixture-token','webhook_secret'=>$secret];
$path = ReadyWake::path($directory,$origin,$site);
$body = json_encode(['event'=>'content.ready','site'=>$site,'content_id'=>'123','version'=>2]);
$notify = function ($body, $age = 0, $signingBody = null) use ($directory,$key,$secret) {
    $ts = (string)(time()-$age);
    return Connection::acceptReady($directory,$key,$body,$ts,'sha256='.hash_hmac('sha256',$ts.'.'.($signingBody ?? $body),$secret));
};
function checkReady(bool $ok): void { if (!$ok) { throw new RuntimeException('Ready notification regression.'); } }
try {
    Connection::handle($directory,$key,$settings);
    checkReady($notify($body) === 503);
    Connection::handle($directory,$key,$settings+['posting_user_id'=>'test-user']);
    checkReady($notify(str_repeat('a',16385)) === 413 && $notify($body,310) === 401 && $notify($body,0,$body.' ') === 401);
    checkReady($notify(str_replace($site,'wrong-site',$body)) === 400 && $notify('{}') === 400 && !ReadyWake::pending($path));
    checkReady($notify($body) === 202 && ReadyWake::pending($path));
    ReadyWake::drain($path,fn()=>['errors'=>['discovery'=>'temporarily unavailable']]);
    checkReady(ReadyWake::pending($path));
    $calls = 0;
    ReadyWake::drain($path,function () use (&$calls,$notify,$body) {
        if (++$calls === 1) { checkReady($notify($body) === 202); }
        return ['items'=>[]];
    });
    checkReady($calls === 2 && !ReadyWake::pending($path));
    ReadyWake::drain($path,function () { throw new RuntimeException('Idle worker contacted service.'); });
    echo "Ready authentication, disabled intake, durable retry, concurrent wake and idle discovery passed\n";
} finally {
    foreach (glob($directory.'/*') ?: [] as $file) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
