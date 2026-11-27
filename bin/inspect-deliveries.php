<?php

declare(strict_types=1);

// This command inspects one discovery page and the exact bytes of each released snapshot.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function readService(string $url, string $token): array
{
    $body = '';
    $headers = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 8 * 1024 * 1024) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)][] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if (!curl_exec($curl)) {
        throw new RuntimeException('Posting-service transport failed.');
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status !== 200) {
        require_once __DIR__.'/../src/ServiceReadError.php';
        throw new \InSpace\NovaCraft\ServiceReadError($status,$headers['retry-after'][0] ?? '');
    }
    return [$body, $headers];
}

function uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value) === 1;
}

try {
    $listen = in_array('--listen-ready',$argv,true);
    $ready = $listen || in_array('--consume-ready',$argv,true);
    $base = rtrim((string)getenv('NOVA_SERVICE_URL'), '/');
    $site = getenv('NOVA_SITE_ID');
    $token = getenv('NOVA_SITE_TOKEN');
    $record = null;
    if ($ready || (!$base && !$site && !$token)) {
        $root = realpath($ready ? getcwd() : (string)(getenv('NOVA_CMS_ROOT') ?: getcwd()));
        if (!$root || !is_file($root.'/bootstrap.php')) {
            throw new RuntimeException('Run from the CMS root to use the saved NOVA connection.');
        }
        require $root.'/bootstrap.php';
        require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
        $directory = Craft::$app->getPath()->getStoragePath().'/nova-private';
        $key = Craft::$app->getConfig()->getGeneral()->securityKey;
        if ($listen) {
            while (true) {
                if (is_file($directory.'/connection.bin')) {
                    $credentials = \InSpace\NovaCraft\Connection::inspection($directory, $key, ['operation'=>'cliCredentials']);
                    $wake = \InSpace\NovaCraft\ReadyWake::path($directory,$credentials['base_url'],$credentials['site_id']);
                    if ($credentials['posting_user_id'] !== '' && !$credentials['discovery_auth_status'] && \InSpace\NovaCraft\ReadyWake::due($wake)) {
                        $process = proc_open([PHP_BINARY,__FILE__,'--consume-ready'],[], $pipes,$root);
                        if (is_resource($process)) { proc_close($process); }
                        // Throttle a failed launch. Normal retries already have a generation-specific deadline.
                        if (\InSpace\NovaCraft\ReadyWake::due($wake)) { sleep(30); }
                    }
                }
                sleep(1);
            }
        }
        if ($ready && !is_file($directory.'/connection.bin')) { exit(0); }
        $credentials = \InSpace\NovaCraft\Connection::inspection($directory, $key, ['operation'=>'cliCredentials']);
        if ($ready && $credentials['posting_user_id'] === '') { exit(0); }
        ['base_url'=>$base,'site_id'=>$site,'token'=>$token] = $credentials;
        $record = static function (string $message, string $id = '') use ($directory, $key, $base, $site): void {
            \InSpace\NovaCraft\Connection::inspection($directory, $key, ['operation'=>'cliLog', 'site_id'=>$site,
                'base_url'=>$base, 'id'=>$id, 'message'=>$message]);
        };
    }
    $parts = parse_url($base);
    $local = in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true);
    if (!is_array($parts) || empty($parts['host']) || !in_array($parts['scheme'] ?? '', $local ? ['http', 'https'] : ['https'], true)
        || array_intersect(['user','pass','query','fragment'], array_keys($parts))
        || !uuid($site) || !$token || preg_match('/[\r\n\x00]/', $token)) {
        throw new RuntimeException('Configure NOVA_SERVICE_URL, NOVA_SITE_ID and NOVA_SITE_TOKEN.');
    }
    $worker = $ready || in_array('--work-drafts',$argv,true);
    $report = in_array('--deliver-draft',$argv,true);
    $draftId = ($report || in_array('--create-draft',$argv,true)) ? getenv('NOVA_CREATE_DRAFT_DELIVERY') : null;
    $actorId = $ready ? $credentials['posting_user_id'] : (getenv('NOVA_POSTING_USER_ID') ?: '');
    if ($worker && (!$actorId || !isset($directory) || $draftId !== null || in_array('--plan',$argv,true))) {
        throw new RuntimeException('The draft worker requires the saved site connection, one posting user and no other mode.');
    }
    if ($draftId !== null && (!uuid($draftId) || !$actorId || !isset($directory))) {
        throw new RuntimeException('Draft creation requires a delivery UUID, posting user ID and the saved site connection.');
    }

    $planning = in_array('--plan', $argv, true);
    if ($planning && !isset($directory)) { throw new RuntimeException('Use the saved site connection when resolving synchronized layouts.'); }
    $path = "$base/v1/sites/$site/deliveries";
    require_once __DIR__.'/../src/DeliveryPage.php';
    $cursor = $ready ? false : getenv('NOVA_DISCOVERY_CURSOR');
    $cursor = $cursor === false || $cursor === '' ? null : $cursor;
    if ($cursor !== null && !\InSpace\NovaCraft\DeliveryPage::decimalId($cursor)) {
        throw new RuntimeException('Invalid NOVA_DISCOVERY_CURSOR.');
    }
    $discover = static function (?string $cursor) use ($path,$token,$worker,$record): string {
        try {
            return readService($path.'?limit='.($worker ? 10 : 100).($cursor === null ? '' : '&cursor='.rawurlencode($cursor)),$token)[0];
        } catch (\InSpace\NovaCraft\ServiceReadError $error) {
            if ($worker && $record && in_array($error->getCode(),[401,403],true)) {
                $record('Delivery discovery access denied (HTTP '.$error->getCode().')');
            }
            throw $error;
        }
    };
    $directory ??= null;
    $key ??= null;
    $processItem = static function (array $item) use ($ready,$report,$worker,$draftId,$actorId,$path,$token,$site,$base,$record,$planning,$directory,$key): array {
        $id = $item['id'];
        [$bytes, $headers] = readService("$path/$id", $token);
        if (($headers['etag'] ?? []) !== ['"' . hash('sha256', $bytes) . '"'] ||
            count($headers['x-nova-attempt-id'] ?? []) !== 1 || !uuid($headers['x-nova-attempt-id'][0])) {
            throw new RuntimeException('Snapshot integrity or attempt identity mismatch.');
        }
        $snapshot = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        foreach (($report ? ['id'] : ['id', 'content_item_version_id', 'source_sha256']) as $property) {
            if (!isset($item[$property]) || ($snapshot[$property] ?? null) !== $item[$property]) {
                throw new RuntimeException('Snapshot identity differs from discovery.');
            }
        }
        if (($snapshot['site_id'] ?? null) !== $site) {
            throw new RuntimeException('Snapshot belongs to another site.');
        }
        if ($record) { $record('Snapshot verified', $id); }
        $result = ['delivery_id' => $id, 'version_id' => $snapshot['content_item_version_id']];
        if ($worker || $id === $draftId) {
            $nativeId = ($worker || $report)
                ? \InSpace\NovaCraft\Connection::deliverDraft($directory,$key,$base,$site,$bytes,$actorId,$headers['x-nova-attempt-id'][0],$headers['etag'][0],$ready,$publication)
                : \InSpace\NovaCraft\Connection::createDraft($directory,$key,$base,$site,$snapshot,$actorId);
            if (\InSpace\NovaCraft\DraftWriter::primaryFamily($snapshot) !== null) {
                $result['original_family'] = \InSpace\NovaCraft\WaitingForOriginal::key($snapshot['url_family']);
            }
            if (!isset($snapshot['url_family']) && ($publication['native']['type'] ?? null) === 'entry') {
                $result['original_slot'] = ':'.$snapshot['url_id'].':'.strtolower(str_replace('_','-',$snapshot['language']));
                $result['original_url'] = $snapshot['url'];
            }
            $public = ($publication['cms_status'] ?? null) === 'live';
            $result[$public ? 'entry_id' : 'draft_id'] = $nativeId;
            if ($worker || $report) {
                $record(($public ? 'Published entry confirmed' : 'Draft delivery confirmed').' · Entry ID '.$nativeId,$id);
            }
        }
        if ($planning) {
            $plan = \InSpace\NovaCraft\DeliveryPlan::resolve($directory,$base,$site,$snapshot);
            $result['destination_fields'] = array_keys($plan['values']);
            $result['omitted_on_create'] = $plan['omit_on_create'];
        }
        return $result;
    };
    $process = static function (array $item) use ($processItem,$record,$worker): array {
        try {
            return $processItem($item);
        } catch (\InSpace\NovaCraft\ReportedPublicationFailure $error) {
            if ($record) { $record($error->getMessage(),$item['id']); }
            if (!$worker) { throw $error; }
            return ['delivery_id'=>$item['id'],'status'=>'publication_failed','reason'=>'destination_url_occupied'];
        } catch (Throwable $error) {
            if ($worker && $error instanceof \InSpace\NovaCraft\ServiceReadError && $error->getCode() === 410) {
                $record('Delivery superseded by posting-service (HTTP 410)',$item['id']);
                return ['delivery_id'=>$item['id'],'status'=>'superseded'];
            }
            if ($record) { $record('Delivery processing failed',$item['id']); }
            throw $error;
        }
    };
    if ($worker) {
        $run = fn (?string $wake = null) => \InSpace\NovaCraft\DeliveryWorker::run($directory,$base,$site,$discover,$process,generation:$credentials['auth_generation'] ?? '',wake:$wake,tokenGeneration:$credentials['token_generation'] ?? 0);
        $result = $ready ? \InSpace\NovaCraft\ReadyWake::drain(\InSpace\NovaCraft\ReadyWake::path($directory,$base,$site),$run) : $run();
        echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
        exit(empty($result['errors']) ? 0 : 1);
    }
    $page = $report ? ['items'=>[['id'=>$draftId]],'next_cursor'=>null] : \InSpace\NovaCraft\DeliveryPage::parse($discover($cursor),$cursor);
    $items = array_map($process,$page['items']);
    if ($draftId && !in_array($draftId,array_column($items,'delivery_id'),true)) {
        throw new RuntimeException('The selected delivery was not found on this discovery page.');
    }
    echo json_encode(['items'=>$items,'next_cursor'=>$page['next_cursor']], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if (isset($record) && $record && !empty($token)) {
        try { $record('Delivery inspection failed', isset($id) && uuid($id) ? $id : ''); } catch (Throwable) {}
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
