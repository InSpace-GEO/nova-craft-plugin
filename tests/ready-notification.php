<?php
use InSpace\NovaCraft\Connection;
use InSpace\NovaCraft\ReadyWake;
use InSpace\NovaCraft\DeliveryWorker;
use InSpace\NovaCraft\ServiceReadError;
require __DIR__.'/../src/ServiceReadError.php';
require __DIR__.'/../src/WaitingForOriginal.php';
require __DIR__.'/../src/DraftWriter.php';
require __DIR__.'/../src/DeliveryWorker.php';
require __DIR__.'/../src/DeliveryPage.php';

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
    checkReady(!ReadyWake::runAfterResponse(__DIR__,__DIR__.'/missing-worker.php'));
    if (!function_exists('proc_open')) {
        checkReady(!ReadyWake::runAfterResponse(dirname(__DIR__),dirname(__DIR__).'/bin/inspect-deliveries.php'));
    }
    Connection::handle($directory,$key,$settings);
    checkReady($notify($body) === 503);
    Connection::handle($directory,$key,$settings+['posting_user_id'=>'test-user']);
    checkReady($notify(str_repeat('a',16385)) === 413 && $notify($body,310) === 401 && $notify($body,0,$body.' ') === 401);
    checkReady($notify(str_replace($site,'wrong-site',$body)) === 400 && $notify('{}') === 400 && !ReadyWake::pending($path));
    $connection = Connection::handle($directory,$key,[]);
    $manualCheck = ['operation'=>'checkDeliveries','layoutOwner'=>$connection['layoutOwner']];
    try {
        Connection::handle($directory,$key,['layoutOwner'=>'stale']+$manualCheck);
        throw new LogicException('Stale connection allowed a manual delivery check.');
    } catch (RuntimeException $e) { checkReady(!ReadyWake::pending($path)); }
    checkReady(Connection::handle($directory,$key,$manualCheck)['resume_discovery'] && ReadyWake::pending($path));
    $manualRuns = 0;
    ReadyWake::drain($path,function () use (&$manualRuns) { $manualRuns++; return ['items'=>[]]; });
    checkReady($manualRuns === 1 && !ReadyWake::pending($path));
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
    $item = ['id'=>'00000000-0000-4000-8000-000000000001','content_item_version_id'=>'1',
        'source_sha256'=>str_repeat('a',64),'created_at'=>'2026-01-01T00:00:00Z'];
    $second = ['id'=>'00000000-0000-4000-8000-000000000002']+$item;
    $cursors = $writes = [];
    $discover = function ($cursor) use ($item,$second,&$cursors) {
        $cursors[] = $cursor;
        $page = match ($cursor) {
            null => ['items'=>[$item],'next_cursor'=>'1'],
            '1' => ['items'=>[$item,$second],'next_cursor'=>'2'],
            '2' => ['items'=>[],'next_cursor'=>'2'],
        };
        return json_encode($page,JSON_THROW_ON_ERROR);
    };
    $deliver = function ($job) use ($item,&$writes) {
        $writes[] = $job['id'];
        if ($job === $item && count($writes) === 1) { throw new ServiceReadError(503,'90'); }
        return $job['id'];
    };
    $run = fn ($time,$wake) => DeliveryWorker::run($directory,$origin,$site,$discover,$deliver,$time,wake:$wake);
    checkReady($notify($body) === 202);
    $result = ReadyWake::drain($path,fn ($wake) => $run(1000,$wake));
    checkReady($cursors === [null,'1','2'] && $writes === [$item['id'],$second['id']] && ReadyWake::pending($path));
    checkReady($result['pending'] === 1 && $result['errors'][$item['id']] === 'Posting-service returned HTTP 503.');
    ReadyWake::drain($path,fn ($wake) => $run(1030,$wake));
    checkReady(!ReadyWake::due($path,1089) && ReadyWake::due($path,1090));
    checkReady($cursors === [null,'1','2']);
    checkReady($notify($body) === 202);
    ReadyWake::drain($path,fn ($wake) => $run(1050,$wake));
    checkReady($cursors === [null,'1','2','2']);
    checkReady(count($writes) === 2 && ReadyWake::pending($path));
    ReadyWake::drain($path,fn ($wake) => $run(1090,$wake));
    checkReady($cursors === [null,'1','2','2']);
    checkReady($writes === [$item['id'],$second['id'],$item['id']] && !ReadyWake::pending($path));
    echo "One signed wake processed the next discovery page while an earlier item waited for retry.\n";
    $completed = Connection::handle($directory,$key,[])['discovery_completed_at'];
    checkReady(is_int($completed));
    foreach ([false,true] as $legacy) {
        $familySite = $legacy ? '00000000-0000-4000-8000-000000000020' : '00000000-0000-4000-8000-000000000021';
        $family = ['url_group_id'=>'10','primary_url_id'=>'20','primary_language'=>'nl','primary_url'=>'/nl/oorsprong'];
        $other = ['id'=>'00000000-0000-4000-8000-000000000043']+$second;
        $memberAttempts = 0;
        $processFamily = function ($delivery) use ($item,$other,$family,$legacy,&$memberAttempts) {
            if ($delivery['id'] === $other['id']) { return $legacy ? ['original_slot'=>':20:nl','original_url'=>'https://example.test/nl/other'] : ['original_family'=>'30:20:nl']; }
            if ($delivery['id'] !== $item['id']) { return $legacy ? ['original_slot'=>':20:nl','original_url'=>'https://example.test/nl/oorsprong'] : ['original_family'=>'10:20:nl']; }
            if (++$memberAttempts === 1) { throw new \InSpace\NovaCraft\WaitingForOriginal($family); }
            return ['localized'=>true];
        };
        $pages = [[$item],[],[$other],[],[$item,$second],[]];
        $checkFamily = function () use (&$pages,$directory,$origin,$familySite,$processFamily) {
            $discover = function ($cursor) use (&$pages) {
                $items = array_shift($pages);
                return json_encode(['items'=>$items,'next_cursor'=>$items ? (string)((int)$cursor+1) : $cursor]);
            };
            return DeliveryWorker::run($directory,$origin,$familySite,$discover,$processFamily);
        };
        $checkFamily();
        $idle = $checkFamily();
        $jobs = DeliveryWorker::failedDeliveries($directory,$origin,$familySite);
        checkReady(!$idle['pending'] && !$idle['retry_at'] && $jobs[0]['block_reason'] === 'waiting_for_original' && $jobs[0]['failures'] === 0);
        $checkFamily();
        checkReady(!$checkFamily()['pending'] && $memberAttempts === 1);
        checkReady($checkFamily()['more_work'] && $memberAttempts === 1);
        checkReady($checkFamily()['items'] === [['localized'=>true]] && $memberAttempts === 2);
    }

    $attempts = 0;
    $limited = function ($cursor) use (&$attempts) {
        if (++$attempts === 1) { throw new ServiceReadError(429,'120'); }
        return json_encode(['items'=>[],'next_cursor'=>$cursor]);
    };
    $retry = fn ($now) => DeliveryWorker::run($directory,$origin,$site,$limited,$deliver,$now);
    checkReady($notify($body) === 202);
    ReadyWake::drain($path,fn () => $retry(2000));
    checkReady(Connection::handle($directory,$key,[])['discovery_retry'] === ['due'=>2120,'http_status'=>429]);
    checkReady(Connection::handle($directory,$key,[])['discovery_completed_at'] === $completed);
    checkReady(!ReadyWake::due($path,2119) && ReadyWake::due($path,2120));
    checkReady($notify($body) === 202);
    checkReady(ReadyWake::due($path,2001));
    ReadyWake::drain($path,fn () => $retry(2119));
    checkReady($attempts === 1 && ReadyWake::pending($path));
    ReadyWake::drain($path,fn () => $retry(2120));
    checkReady($attempts === 2 && !ReadyWake::pending($path));
    checkReady(Connection::handle($directory,$key,[])['discovery_retry'] === null && $attempts === 2);
    checkReady(Connection::handle($directory,$key,[])['discovery_completed_at'] === 2120);
    checkReady(DeliveryWorker::discoveryStatus($directory,$origin,'other-site','')['discovery_completed_at'] === null);
    checkReady(!ReadyWake::due($path,2200));
    checkReady((new ServiceReadError(503,gmdate(DATE_RFC7231,2200)))->retryAt(2100) === 2200);
    checkReady((new ServiceReadError(429,str_repeat('9',32)))->retryAt(2100) === PHP_INT_MAX);
    echo "Repeated signed wakes honored the service retry deadline and resumed at the saved cursor.\n";
    $requests = 0;
    $hugeDelay = function ($cursor) use (&$requests) {
        checkReady($cursor === '2');
        if (++$requests === 1) { throw new ServiceReadError(503,str_repeat('9',32)); }
        return json_encode(['items'=>[],'next_cursor'=>$cursor]);
    };
    $recover = function ($wake) use ($directory,$key,$origin,$site,$hugeDelay,$deliver) {
        $creds = Connection::inspection($directory,$key,['operation'=>'cliCredentials']);
        return DeliveryWorker::run($directory,$origin,$site,$hugeDelay,$deliver,3000,$creds['auth_generation'],$wake,$creds['token_generation']);
    };
    checkReady($notify($body) === 202);
    ReadyWake::drain($path,$recover);
    checkReady(Connection::handle($directory,$key,[])['discovery_delay_unbounded']);
    checkReady(!Connection::handle($directory,$key,$settings)['resume_discovery']);
    checkReady($notify($body) === 202);
    ReadyWake::drain($path,$recover);
    checkReady($requests === 1 && ReadyWake::pending($path));
    checkReady(Connection::handle($directory,$key,['token'=>'replacement-token']+$settings)['resume_discovery']);
    ReadyWake::drain($path,$recover);
    checkReady($requests === 2 && !ReadyWake::pending($path));
    echo "Only a replacement token recovered the unrepresentable discovery deadline at the saved cursor.\n";
    $waitUntil = 3000 + 172800;
    $longDelay = function ($cursor) { throw new ServiceReadError(429,'172800'); };
    $result = DeliveryWorker::run($directory,$origin,$site,$longDelay,$deliver,3000);
    checkReady($result['retry_at'] === $waitUntil);
    $tooSoon = function () { throw new LogicException('Skipped a valid two-day discovery deadline.'); };
    $result = DeliveryWorker::run($directory,$origin,$site,$tooSoon,$deliver,$waitUntil-1,tokenGeneration:2);
    checkReady($result['retry_at'] === $waitUntil && !Connection::handle($directory,$key,[])['discovery_delay_unbounded']);
    DeliveryWorker::run($directory,$origin,$site,fn ($cursor) => json_encode(['items'=>[],'next_cursor'=>$cursor]),$deliver,$waitUntil);
    foreach ([401,403] as $denied) {
        $requests = 0;
        $authorize = function ($cursor) use (&$requests,$denied) {
            if (++$requests === 1) { throw new ServiceReadError($denied); }
            checkReady($cursor === '2');
            return json_encode(['items'=>[],'next_cursor'=>$cursor]);
        };
        $checkAccess = function () use ($directory,$key,$origin,$site,$authorize,$deliver) {
            $credentials = Connection::inspection($directory,$key,['operation'=>'cliCredentials']);
            return DeliveryWorker::run($directory,$origin,$site,$authorize,$deliver,generation:$credentials['auth_generation']);
        };
        checkReady($notify($body) === 202);
        ReadyWake::drain($path,$checkAccess);
        checkReady(Connection::handle($directory,$key,[])['discovery_auth_status'] === $denied);
        checkReady(Connection::handle($directory,$key,[])['discovery_retry'] === null);
        checkReady($notify($body) === 202);
        ReadyWake::drain($path,$checkAccess);
        checkReady($requests === 1 && ReadyWake::pending($path));
        $result = Connection::handle($directory,$key,['token'=>'']+$settings);
        checkReady($result['resume_discovery'] && $result['discovery_auth_status'] === null);
        ReadyWake::drain($path,$checkAccess);
        checkReady($requests === 2 && !ReadyWake::pending($path));
    }
    echo "Denied discovery paused until connection save, then resumed with its original cursor.\n";
    $owner = Connection::handle($directory,$key,[])['layoutOwner'];
    $manual = ['operation'=>'retryDelivery','layoutOwner'=>$owner,'delivery_id'=>$item['id']];
    $page = fn ($cursor) => json_encode($cursor === '2' ? ['items'=>[$item,$second],'next_cursor'=>'3'] : ['items'=>[],'next_cursor'=>$cursor]);
    $fail = static function ($job) use ($item) {
        if ($job['id'] === $item['id']) { throw new RuntimeException('Sensitive third-party details'); }
        throw new ServiceReadError(429,'600');
    };
    DeliveryWorker::run($directory,$origin,$site,$page,$fail);
    $failed = array_column(Connection::handle($directory,$key,[])['failed_deliveries'],null,'id');
    checkReady($failed[$item['id']]['retry_allowed'] && $failed[$item['id']]['error'] === 'Delivery processing failed.');
    checkReady(!$failed[$second['id']]['retry_allowed']);
    foreach ([['layoutOwner'=>'previous'],['delivery_id'=>'unknown'],['delivery_id'=>$second['id']]] as $overrides) {
        $rejected = false;
        try { Connection::handle($directory,$key,$overrides+$manual); } catch (RuntimeException $e) { $rejected = true; }
        checkReady($rejected);
    }
    $queued = Connection::handle($directory,$key,$manual);
    checkReady($queued['resume_discovery'] && ReadyWake::pending($path));
    $retried = ReadyWake::drain($path,fn () => DeliveryWorker::run($directory,$origin,$site,$page,fn ($job) => $job['id']));
    checkReady($retried['items'] === [$item['id']] && $retried['pending'] === 1);
    checkReady(array_column(Connection::handle($directory,$key,[])['failed_deliveries'],'id') === [$second['id']]);
    echo "Manual retry resumed the selected delivery and preserved the other service retry deadline.\n";
    $limitedDirectory = $directory.'/retry-limit';
    Connection::handle($limitedDirectory,$key,$settings+['posting_user_id'=>'test-user']);
    $clock = 1000;
    $attempts = 0;
    $again = static function ($cursor) use ($item) {
        return json_encode(['items'=>[$item],'next_cursor'=>(string)(1+(int)$cursor)]);
    };
    $unavailable = static function () use (&$attempts) { $attempts++; throw new ServiceReadError(503); };
    for ($i=1;$i<=8;$i++) {
        $queue = DeliveryWorker::run($limitedDirectory,$origin,$site,$again,$unavailable,$clock);
        $clock += 3601;
    }
    checkReady($attempts === 8 && $queue['pending'] === 0 && $queue['retry_at'] === null);
    $failed = DeliveryWorker::failedDeliveries($limitedDirectory,$origin,$site);
    checkReady(count($failed) === 1 && $failed[0]['blocked'] && $failed[0]['failures'] === 8 && $failed[0]['retry_allowed']);
    DeliveryWorker::run($limitedDirectory,$origin,$site,$again,$unavailable,$clock);
    checkReady($attempts === 8);
    $empty = fn ($cursor) => json_encode(['items'=>[],'next_cursor'=>$cursor]);
    ReadyWake::signal($limitedDirectory,$origin,$site);
    $limitedPath = ReadyWake::path($limitedDirectory,$origin,$site);
    ReadyWake::drain($limitedPath,fn ($wake) => DeliveryWorker::run($limitedDirectory,$origin,$site,$empty,$unavailable,$clock,wake:$wake));
    checkReady(!ReadyWake::pending($limitedPath) && $attempts === 8);
    $resumed = Connection::handle($limitedDirectory,$key,$manual);
    checkReady($resumed['resume_discovery'] && ReadyWake::pending($limitedPath));
    DeliveryWorker::run($limitedDirectory,$origin,$site,$empty,$unavailable,$clock);
    $failed = DeliveryWorker::failedDeliveries($limitedDirectory,$origin,$site);
    checkReady($attempts === 9 && !$failed[0]['blocked'] && $failed[0]['failures'] === 1);
    echo "Eight failed attempts require explicit resume, even after rediscovery. Resume resets the attempt count.\n";
    $delayDirectory = $directory.'/long-delay';
    Connection::handle($delayDirectory,$key,$settings+['posting_user_id'=>'test-user']);
    $start = time();
    $page = fn ($cursor)=>json_encode($cursor === null ? ['items'=>[$item,$second],'next_cursor'=>'1'] : ['items'=>[],'next_cursor'=>$cursor]);
    $throttled = static function ($job) use ($item,$start) {
        if ($job['id'] === $item['id']) { throw new ServiceReadError(503,gmdate(DATE_RFC7231,$start+86401)); }
        throw new ServiceReadError(429,'86400');
    };
    $queue = DeliveryWorker::run($delayDirectory,$origin,$site,$page,$throttled,$start);
    checkReady($queue['pending'] === 1 && $queue['retry_at'] === $start+86400);
    $rows = array_column(Connection::handle($delayDirectory,$key,[])['failed_deliveries'],null,'id');
    checkReady($rows[$item['id']]['block_reason'] === 'retry_after_out_of_bounds' && $rows[$item['id']]['retry_allowed']);
    checkReady(!$rows[$second['id']]['blocked'] && !$rows[$second['id']]['retry_allowed']);
    // Recreate the pre-upgrade queue, where an excessive delay was ordinary pending work.
    $queueFile = glob($delayDirectory.'/workers/*/queue.json')[0];
    $legacy = json_decode(file_get_contents($queueFile),true,flags:JSON_THROW_ON_ERROR);
    $legacy['pending'][$item['id']] = $legacy['blocked'][$item['id']];
    unset($legacy['pending'][$item['id']]['block_reason'],$legacy['blocked']);
    file_put_contents($queueFile,json_encode($legacy,JSON_THROW_ON_ERROR));
    DeliveryWorker::run($delayDirectory,$origin,$site,$page,$throttled,$start);
    $migrated = json_decode(file_get_contents($queueFile),true,flags:JSON_THROW_ON_ERROR);
    checkReady($migrated['blocked'][$item['id']]['block_reason'] === 'retry_after_out_of_bounds');
    Connection::handle($delayDirectory,$key,$manual);
    $queue = DeliveryWorker::run($delayDirectory,$origin,$site,$page,fn ($job)=>$job['id'],$start+1);
    checkReady($queue['items'] === [$item['id']] && $queue['pending'] === 1 && $queue['retry_at'] === $start+86400);
    echo "A delay over one day required review; explicit resume preserved the neighboring 24-hour deadline.\n";
    foreach ([401=>'authentication_required',403=>'site_ineligible'] as $status=>$reason) {
        $deniedDirectory = $directory.'/item-denied-'.$status;
        Connection::handle($deniedDirectory,$key,$settings+['posting_user_id'=>'test-user']);
        $credentials = fn () => Connection::inspection($deniedDirectory,$key,['operation'=>'cliCredentials']);
        $listing = fn ($cursor) => json_encode($cursor === null ? ['items'=>[$item,$second],'next_cursor'=>'1'] : ['items'=>[],'next_cursor'=>$cursor]);
        $count = 0;
        $deny = function () use (&$count,$status) { $count++; throw new ServiceReadError($status); };
        $runDenied = fn () => DeliveryWorker::run($deniedDirectory,$origin,$site,$listing,$deny,generation:$credentials()['auth_generation']);
        $runDenied();
        $runDenied();
        $state = Connection::handle($deniedDirectory,$key,[]);
        checkReady($count === 1 && $state['discovery_auth_status'] === $status && count($state['failed_deliveries']) === 1);
        checkReady($state['failed_deliveries'][0]['block_reason'] === $reason);
        $saved = Connection::handle($deniedDirectory,$key,['token'=>'']+$settings);
        checkReady($saved['resume_discovery'] && $saved['discovery_auth_status'] === null);
        $resume = fn () => DeliveryWorker::run($deniedDirectory,$origin,$site,$listing,fn ($job)=>$job['id'],generation:$credentials()['auth_generation']);
        checkReady($resume()['items'] === [$second['id']]);
        Connection::handle($deniedDirectory,$key,$manual);
        checkReady($resume()['items'] === [$item['id']]);
    }
    echo "Item-level access denial stopped the batch and retained other work through connection recovery.\n";
    echo "Ready authentication, disabled intake, durable retry, concurrent wake and idle discovery passed\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    if (is_dir($directory)) { rmdir($directory); }
}
