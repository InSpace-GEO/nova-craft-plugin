<?php

namespace InSpace\NovaCraft;

use InvalidArgumentException;
use RuntimeException;

final class Connection
{
    private static function authStatus(string $directory,array $state): ?int
    {
        require_once __DIR__.'/DeliveryWorker.php';
        return DeliveryWorker::authenticationStatus($directory,$state['base_url'],$state['site_id'],$state['auth_generation'] ?? '');
    }

    public static function handle(string $directory, string $key, array $input): array
    {
        if (!in_array($input['operation'] ?? 'read', ['read','save','refresh','retryDelivery','checkDeliveries'], true)) {
            throw new InvalidArgumentException('Unknown connection operation.');
        }
        return self::transact($directory, $key, $input);
    }

    public static function layout(string $directory,string $key,array $scope,string $field,array $request,array $available,array $valueTypes,array $labels = []): array
    {
        return self::transact($directory,$key,['operation'=>'layout'] + compact('scope','field','request','available','valueTypes','labels'));
    }

    private static function layoutOwner(string $origin,string $site): string
    {
        return hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    }

    public static function syncLayout(string $directory, string $key, array $scope, array $projection): array
    {
        return self::transact($directory, $key, ['operation'=>'syncLayout','scope'=>$scope,'projection'=>$projection]);
    }

    public static function createDraft(string $directory, string $key, string $origin, string $site, array $snapshot, string $actor): string
    {
        if (PHP_SAPI !== 'cli') { throw new RuntimeException('Draft delivery requires the CLI worker.'); }
        $result = self::transact($directory,$key,['operation'=>'draft','origin'=>$origin,'site'=>$site,'snapshot'=>$snapshot,'actor'=>$actor]);
        return $result['draft_id'];
    }

    public static function deliverDraft(string $directory, string $key, string $origin, string $site, string $bytes, string $actor, string $attempt, string $etag, bool $webhook = false, ?array &$publication = null): string
    {
        if (PHP_SAPI !== 'cli') { throw new RuntimeException('Draft delivery requires the CLI worker.'); }
        $result = self::transact($directory,$key,['operation'=>'deliverDraft','origin'=>$origin,'site'=>$site,
            'bytes'=>$bytes,'actor'=>$actor,'attempt'=>$attempt,'etag'=>$etag,'webhook'=>$webhook]);
        $publication = $result['publication'];
        return $result['draft_id'];
    }

    public static function inspection(string $directory, string $key, array $input): array
    {
        if (PHP_SAPI !== 'cli' || !in_array($input['operation'] ?? '', ['cliLog','cliCredentials'], true)) {
            throw new RuntimeException('Delivery inspection requires the CLI.');
        }
        return self::transact($directory, $key, $input);
    }

    private static function readState(string $file,string $key): array
    {
        $bytes = file_get_contents($file);
        if (strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Cannot read the saved connection.');
        }
        $plain = sodium_crypto_secretbox_open(substr($bytes, 24), substr($bytes, 0, 24), $key);
        if ($plain === false) { throw new RuntimeException('Cannot decrypt the saved connection.'); }
        return json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function acceptReady(string $directory,string $key,string $body,string $timestamp,string $signature): int
    {
        if (strlen($body) > 16384) { return 413; }
        $file = $directory.'/connection.bin';
        if ($key === '' || !is_file($file)) { return 401; }
        $state = self::readState($file,hash_hkdf('sha256',$key,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'NOVA posting connection'));
        return ReadyWake::accept($directory,$state,$body,$timestamp,$signature);
    }

    private static function transact(string $directory, string $key, array $input): array
    {
        if ($key === '') { throw new RuntimeException('Site encryption key is missing.'); }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Connection storage is unavailable.');
        }
        $lock = fopen("$directory/lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Connection is busy.'); }
        try {
            $file = "$directory/connection.bin";
            $key = hash_hkdf('sha256', $key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'NOVA posting connection');
            $state = ['base_url'=>'', 'site_id'=>'', 'token'=>'', 'webhook_secret'=>'', 'events'=>[]];
            if (is_file($file)) { $state = self::readState($file,$key); }
            $op = $input['operation'] ?? 'read';
            $owner = self::layoutOwner($state['base_url'],$state['site_id']);
            if ($op === 'layout') {
                $request = $input['request'];
                if (($request['operation'] ?? null) !== 'read' && ($request['layoutOwner'] ?? null) !== $owner) {
                    if (($request['operation'] ?? null) === 'saveLayout') { return ['conflict'=>true,'ownerChanged'=>true]; }
                    throw new RuntimeException('The posting connection changed. Reload the layout before continuing.');
                }
                $layouts = dirname($directory).'/nova-layouts';
                if (($state['legacy_layout_owner'] ?? $owner) !== $owner) { $layouts .= '/connections/'.$owner; }
                return LayoutRules::handle($layouts,$input['scope'],$input['field'],$request,$input['available'],$input['valueTypes'],true,$input['labels'])
                    + ['layoutOwner'=>$owner];
            }
            $resumeDiscovery = false;
            if ($op === 'draft' || $op === 'deliverDraft') {
                if ($input['origin'] !== $state['base_url'] || $input['site'] !== $state['site_id'] || !$state['token']) {
                    throw new RuntimeException('The owning site connection has changed.');
                }
                if (($input['webhook'] ?? false) && ($state['posting_user_id'] ?? '') !== $input['actor']) {
                    throw new RuntimeException('The posting user has changed.');
                }
                if ($op === 'deliverDraft') {
                    $snapshot = json_decode($input['bytes'],true,64,JSON_THROW_ON_ERROR);
                    $plan = DeliveryPlan::resolve($directory,$state['base_url'],$state['site_id'],$snapshot);
                    $id = DraftDelivery::run($directory,$state,$input['bytes'],$input['attempt'],$input['etag'],$input['actor'],$plan,
                        $input['webhook'] && ($state['allow_publish'] ?? false),$publication);
                    return ['draft_id'=>$id,'publication'=>$publication];
                }
                $plan = DeliveryPlan::resolve($directory,$state['base_url'],$state['site_id'],$input['snapshot']);
                return ['draft_id'=>DraftWriter::create($directory.'/drafts',$input['snapshot'],$plan,$input['actor'])];
            }
            if ($op === 'syncLayout') {
                if (($input['projection']['layoutOwner'] ?? $owner) !== $owner) { throw new RuntimeException('The posting connection changed. Reload the layout before synchronizing.'); }
                unset($input['projection']['layoutOwner']);
                if (!$state['token']) { throw new RuntimeException('Save your NOVA connection before synchronizing.'); }
                return TemplateSync::run($directory, $state, $input['scope'], $input['projection']);
            }
            if ($op === 'cliCredentials' && PHP_SAPI === 'cli') {
                return ['base_url'=>$state['base_url'], 'site_id'=>$state['site_id'], 'token'=>$state['token'],'posting_user_id'=>$state['posting_user_id'] ?? '',
                    'auth_generation'=>$state['auth_generation'] ?? '', 'token_generation'=>$state['token_generations'][$owner] ?? 0, 'discovery_auth_status'=>self::authStatus($directory,$state)];
            }
            if ($op === 'cliLog' && PHP_SAPI === 'cli') {
                if ($state['site_id'] !== $input['site_id'] || $state['base_url'] !== $input['base_url']) { return []; }
                $state['log'][] = ['at'=>gmdate('c'), 'message'=>$input['message'], 'id'=>$input['id'] ?? ''];
                $state['log'] = array_slice($state['log'], -250);
            } elseif ($op === 'save') {
                $url = rtrim(trim((string)($input['base_url'] ?? '')), '/');
                $site = trim((string)($input['site_id'] ?? ''));
                $parts = parse_url($url);
                $local = in_array($parts['host'] ?? '', ['127.0.0.1','localhost'], true);
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($parts['scheme'] ?? '', $local ? ['https','http'] : ['https'], true)
                    || array_diff(array_keys($parts ?: []), ['scheme','host','port'])
                    || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $site)) {
                    throw new InvalidArgumentException('Enter an HTTPS service origin and a valid website UUID.');
                }
                $changed = $url !== $state['base_url'] || $site !== $state['site_id'];
                // Existing local layouts follow the installed connection, or the first connection on a fresh site.
                $state['legacy_layout_owner'] ??= $state['site_id'] === '' ? self::layoutOwner($url,$site) : $owner;
                $resumeDiscovery = !$changed && self::authStatus($directory,$state) !== null;
                if ($changed || $resumeDiscovery || ($input['token'] ?? '') !== '') { $state['auth_generation'] = bin2hex(random_bytes(16)); }
                if (!$changed && ($input['token'] ?? '') !== '' && $input['token'] !== $state['token']) {
                    $state['token_generations'][$owner] = 1 + ($state['token_generations'][$owner] ?? 0);
                    $resumeDiscovery = $resumeDiscovery || DeliveryWorker::discoveryStatus($directory,$url,$site,$state['auth_generation'])['discovery_delay_unbounded'];
                }
                foreach (['token','webhook_secret'] as $field) {
                    $value = (string)($input[$field] ?? '');
                    if (strlen($value) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $value)) { throw new InvalidArgumentException('Invalid credential.'); }
                    if ($changed && $state[$field] !== '' && $value === '') { throw new InvalidArgumentException('Enter fresh credentials for the new destination.'); }
                    if ($value !== '') { $state[$field] = $value; }
                }
                if ($state['token'] === '') { throw new InvalidArgumentException('Enter the website access token.'); }
                if ($changed) { unset($state['history_cursor'], $state['more_history']); $state['events'] = []; $state['log'] = []; }
                if ($changed) { unset($state['posting_user_id'],$state['posting_username']); }
                if ($changed || isset($input['publication_mode'])) {
                    $mode = $input['publication_mode'] ?? 'draft';
                    if (!in_array($mode,['draft','delivery','delivery_updates'],true)) { throw new InvalidArgumentException('Select a publication mode.'); }
                    $state['allow_publish'] = $mode !== 'draft';
                    $state['allow_live_updates'] = $mode === 'delivery_updates';
                }
                if (array_key_exists('posting_user_id',$input)) {
                    $state['posting_user_id'] = (string)$input['posting_user_id'];
                    $state['posting_username'] = (string)($input['posting_username'] ?? '');
                }
                $state['base_url'] = $url;
                $state['site_id'] = $site;
            } elseif ($op === 'refresh') {
                if (!$state['token']) { throw new InvalidArgumentException('Save the connection first.'); }
                $url = $state['base_url'].'/v1/sites/'.$state['site_id'].'/deliveries?limit=100';
                $cursor = $state['history_cursor'] ?? null;
                if ($cursor !== null) { $url .= '&cursor='.rawurlencode($cursor); }
                $http = curl_init($url);
                $body = '';
                curl_setopt_array($http, [CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$state['token']],
                    CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>10,
                    CURLOPT_WRITEFUNCTION=>static function ($h, string $chunk) use (&$body): int {
                        if (strlen($body)+strlen($chunk)>2097152) { return 0; }
                        $body .= $chunk;
                        return strlen($chunk);
                    }]);
                $ok = curl_exec($http);
                $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
                if (!$ok || $status !== 200) {
                    throw new RuntimeException($status ? "Delivery lookup failed (HTTP $status)." : 'Could not reach posting-service.');
                }
                $page = DeliveryPage::parse($body, $cursor);
                $state['history_cursor'] = $page['next_cursor'];
                $state['more_history'] = count($page['items']) === 100;
                foreach ($page['items'] as $item) {
                    $id = $item['id'];
                    unset($state['events'][$id]);
                    $state['events'][$id] = ['id'=>$id, 'created_at'=>(string)($item['created_at'] ?? ''), 'version'=>(string)($item['content_item_version_id'] ?? '')];
                }
                $state['events'] = array_slice($state['events'], -250, null, true);
            } elseif ($op === 'retryDelivery' || $op === 'checkDeliveries') {
                if (($input['layoutOwner'] ?? null) !== $owner || !$state['token'] || empty($state['posting_user_id'])) {
                    throw new RuntimeException('Refresh the connection and check the posting user before checking deliveries.');
                }
                if (self::authStatus($directory,$state) !== null) { throw new RuntimeException('Restore discovery access before checking deliveries.'); }
                if ($op === 'checkDeliveries') {
                    ReadyWake::signal($directory,$state['base_url'],$state['site_id']);
                } else {
                    DeliveryWorker::retry($directory,$state['base_url'],$state['site_id'],(string)($input['delivery_id'] ?? ''));
                }
                $resumeDiscovery = true;
            } elseif ($op !== 'read') {
                throw new InvalidArgumentException('Unknown connection operation.');
            }
            if (!in_array($op,['read','retryDelivery','checkDeliveries'],true)) {
                $nonce = random_bytes(24);
                $bytes = $nonce.sodium_crypto_secretbox(json_encode($state, JSON_THROW_ON_ERROR), $nonce, $key);
                $tmp = tempnam($directory, 'connection-');
                try {
                    if (!$tmp || file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $file)) {
                        throw new RuntimeException('Could not save the connection.');
                    }
                } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
            }
            require_once __DIR__.'/DeliveryWorker.php';
            return DeliveryWorker::discoveryStatus($directory,$state['base_url'],$state['site_id'],$state['auth_generation'] ?? '')
                + ['base_url'=>$state['base_url'], 'site_id'=>$state['site_id'], 'has_token'=>$state['token'] !== '', 'posting_username'=>$state['posting_username'] ?? '',
                'layoutOwner'=>self::layoutOwner($state['base_url'],$state['site_id']),
                'publication_mode'=>($state['allow_live_updates'] ?? false) ? 'delivery_updates' : (($state['allow_publish'] ?? false) ? 'delivery' : 'draft'),
                'resume_discovery'=>$resumeDiscovery,
                'can_retry_deliveries'=>!empty($state['token']) && !empty($state['posting_user_id']),
                'failed_deliveries'=>in_array($op,['read','save','refresh','retryDelivery','checkDeliveries'],true)
                    ? DeliveryWorker::failedDeliveries($directory,$state['base_url'],$state['site_id']) : [],
                'more_history'=>$state['more_history'] ?? false, 'has_secret'=>$state['webhook_secret'] !== '', 'log'=>array_reverse($state['log'] ?? []), 'events'=>array_values($state['events'])];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
