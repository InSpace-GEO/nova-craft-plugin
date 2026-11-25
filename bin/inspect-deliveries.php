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
        throw new RuntimeException("Posting-service returned HTTP $status.");
    }
    return [$body, $headers];
}

function uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value) === 1;
}

try {
    $base = rtrim((string)getenv('NOVA_SERVICE_URL'), '/');
    $site = getenv('NOVA_SITE_ID');
    $token = getenv('NOVA_SITE_TOKEN');
    $record = null;
    if (!$base && !$site && !$token) {
        $root = realpath((string)(getenv('NOVA_CMS_ROOT') ?: getcwd()));
        if (!$root || !is_file($root.'/bootstrap.php')) {
            throw new RuntimeException('Run from the CMS root to use the saved NOVA connection.');
        }
        require $root.'/bootstrap.php';
        require CRAFT_VENDOR_PATH.'/craftcms/cms/bootstrap/console.php';
        $directory = Craft::$app->getPath()->getStoragePath().'/nova-private';
        $key = Craft::$app->getConfig()->getGeneral()->securityKey;
        $credentials = \InSpace\NovaCraft\Connection::inspection($directory, $key, ['operation'=>'cliCredentials']);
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
    $report = in_array('--deliver-draft',$argv,true);
    $draftId = ($report || in_array('--create-draft',$argv,true)) ? getenv('NOVA_CREATE_DRAFT_DELIVERY') : null;
    $actorId = getenv('NOVA_POSTING_USER_ID') ?: '';
    if ($draftId !== null && (!uuid($draftId) || !$actorId || !isset($directory))) {
        throw new RuntimeException('Draft creation requires a delivery UUID, posting user ID and the saved site connection.');
    }
    $draftCreated = false;
    $planning = in_array('--plan', $argv, true);
    if ($planning && !isset($directory)) { throw new RuntimeException('Use the saved site connection when resolving synchronized layouts.'); }
    $path = "$base/v1/sites/$site/deliveries";
    require_once __DIR__.'/../src/DeliveryPage.php';
    $cursor = getenv('NOVA_DISCOVERY_CURSOR');
    $cursor = $cursor === false || $cursor === '' ? null : $cursor;
    if ($cursor !== null && !\InSpace\NovaCraft\DeliveryPage::decimalId($cursor)) {
        throw new RuntimeException('Invalid NOVA_DISCOVERY_CURSOR.');
    }
    if ($report) {
        $page = ['items'=>[['id'=>$draftId]],'next_cursor'=>null];
    } else {
        [$raw] = readService($path . '?limit=100' . ($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), $token);
        $page = \InSpace\NovaCraft\DeliveryPage::parse($raw, $cursor);
    }
    $result = [];
    foreach ($page['items'] as $item) {
        $id = $item['id'] ?? null;
        if (!uuid($id) || isset($result[$id])) {
            throw new RuntimeException('Invalid or duplicate discovery identity.');
        }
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
        $result[$id] = ['delivery_id' => $id, 'version_id' => $snapshot['content_item_version_id']];
        if ($id === $draftId) {
            $result[$id]['draft_id'] = $report
                ? \InSpace\NovaCraft\Connection::deliverDraft($directory,$key,$base,$site,$bytes,$actorId,$headers['x-nova-attempt-id'][0],$headers['etag'][0])
                : \InSpace\NovaCraft\Connection::createDraft($directory,$key,$base,$site,$snapshot,$actorId);
            if ($report) { $record('Draft delivery confirmed',$id); }
            $draftCreated = true;
        }
        if ($planning) {
            $plan = \InSpace\NovaCraft\DeliveryPlan::resolve($directory,$base,$site,$snapshot);
            $result[$id]['destination_fields'] = array_keys($plan['values']);
            $result[$id]['omitted_on_create'] = $plan['omit_on_create'];
        }
    }
    if ($draftId && !$draftCreated) { throw new RuntimeException('The selected delivery was not found on this discovery page.'); }
    echo json_encode(['items' => array_values($result), 'next_cursor' => $page['next_cursor']], JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    if (isset($record) && $record && !empty($token)) {
        try { $record('Delivery inspection failed', isset($id) && uuid($id) ? $id : ''); } catch (Throwable) {}
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
