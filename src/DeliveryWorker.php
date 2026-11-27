<?php

namespace InSpace\NovaCraft;

use RuntimeException;
use Throwable;

final class DeliveryWorker
{
    private static function queueDirectory(string $directory,string $origin,string $site): string
    {
        return $directory.'/workers/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    }

    public static function authenticationStatus(string $directory,string $origin,string $site,string $generation): ?int
    {
        return self::discoveryStatus($directory,$origin,$site,$generation)['discovery_auth_status'];
    }

    public static function discoveryStatus(string $directory,string $origin,string $site,string $generation): array
    {
        $file = self::queueDirectory($directory,$origin,$site).'/queue.json';
        $state = is_file($file) ? json_decode(file_get_contents($file),true) : [];
        $retry = $state['discovery_retry'] ?? [];
        return ['discovery_delay_unbounded'=>($retry['due'] ?? null) === PHP_INT_MAX,
            'discovery_completed_at'=>$state['discovery_completed_at'] ?? null,
            'discovery_auth_status'=>($retry['generation'] ?? null) === $generation ? ($retry['auth_status'] ?? null) : null,
            'discovery_retry'=>isset($retry['due']) && !isset($retry['auth_status'])
                ? ['due'=>$retry['due'],'http_status'=>$retry['http_status'] ?? null] : null];
    }

    private static function readQueue(string $path,int $now,bool $locked = false): array
    {
        $state = json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
        $changed = false;
        // Older queues may already contain a delivery scheduled more than a day ahead.
        foreach ($state['pending'] ?? [] as $id=>$job) {
            if (($job['service_due'] ?? 0) - $now > 86400) {
                $state['blocked'][$id] = $job + ['block_reason'=>'retry_after_out_of_bounds'];
                unset($state['pending'][$id]);
                $changed = true;
            }
        }
        if ($changed && $locked) { self::save($path,$state); }
        return $state;
    }

    private static function canRetry(array $job): bool
    {
        return ($job['block_reason'] ?? '') === 'retry_after_out_of_bounds' || ($job['service_due'] ?? $job['due']) <= time();
    }

    public static function failedDeliveries(string $directory,string $origin,string $site): array
    {
        $path = self::queueDirectory($directory,$origin,$site).'/queue.json';
        if (!is_file($path)) { return []; }
        $queue = self::readQueue($path,time());
        $rows = [];
        foreach ($queue['pending'] + ($queue['blocked'] ?? []) as $id=>$job) {
            if (!$job['failures']) { continue; }
            $rows[] = ['id'=>$id,'failures'=>$job['failures'],'due'=>$job['due'],'error'=>$job['error'] ?? 'Delivery processing failed.',
                'blocked'=>isset($queue['blocked'][$id]),'block_reason'=>$job['block_reason'] ?? null,'retry_allowed'=>self::canRetry($job)];
        }
        foreach ($queue['waiting'] ?? [] as $id=>$job) {
            $rows[] = ['id'=>$id,'failures'=>$job['failures'],'due'=>0,'error'=>'Waiting for the original Craft entry.',
                'blocked'=>false,'block_reason'=>'waiting_for_original','retry_allowed'=>false];
        }
        return $rows;
    }

    public static function retry(string $directory,string $origin,string $site,string $id): void
    {
        $root = self::queueDirectory($directory,$origin,$site);
        $path = $root.'/queue.json';
        if (!is_file($path)) { throw new RuntimeException('This delivery is no longer waiting. Refresh the delivery log.'); }
        $lock = fopen($root.'/lock','c');
        if (!$lock) { throw new RuntimeException('Cannot open worker lock.'); }
        try {
            if (!flock($lock,LOCK_EX | LOCK_NB)) { throw new RuntimeException('The worker is active. Refresh the delivery log and retry.'); }
            $state = self::readQueue($path,time(),true);
            $job = $state['pending'][$id] ?? $state['blocked'][$id] ?? [];
            if (empty($job['failures'])) { throw new RuntimeException('This delivery is no longer waiting. Refresh the delivery log.'); }
            if (!self::canRetry($job)) { throw new RuntimeException('Wait for the service retry deadline.'); }
            if (isset($state['blocked'][$id])) {
                $state['pending'][$id] = ['item'=>$job['item'],'failures'=>0,'due'=>0];
                unset($state['blocked'][$id]);
            } else {
                $state['pending'][$id]['due'] = 0;
            }
            ReadyWake::signal($directory,$origin,$site);
            self::save($path,$state);
        } finally { fclose($lock); }
    }

    /** Persist a whole discovery page before processing any item. The admin history uses a separate cursor. */
    public static function run(string $directory, string $origin, string $site, callable $discover, callable $deliver, ?int $now = null, string $generation = '', ?string $wake = null, int $tokenGeneration = 0): array
    {
        $now ??= time();
        $root = self::queueDirectory($directory,$origin,$site);
        if (!is_dir($root) && !mkdir($root,0700,true) && !is_dir($root)) { throw new RuntimeException('Cannot open delivery queue.'); }
        $lock = fopen($root.'/lock','c');
        if (!$lock) { throw new RuntimeException('Cannot open worker lock.'); }
        if (!flock($lock,LOCK_EX | LOCK_NB)) { fclose($lock); return ['busy'=>true]; }
        try {
            $path = $root.'/queue.json';
            $state = is_file($path) ? self::readQueue($path,$now,true) : ['cursor'=>null,'pending'=>[]];
            if (!array_key_exists('cursor',$state) || ($state['cursor'] !== null && !DeliveryPage::decimalId($state['cursor'])) || !is_array($state['pending'] ?? null)) {
                throw new RuntimeException('Delivery queue checkpoint is invalid.');
            }
            $errors = [];
            if (isset($state['discovery_retry']['auth_status'])) {
                if ($state['discovery_retry']['generation'] === $generation) {
                    return ['items'=>[],'next_cursor'=>$state['cursor'],'pending'=>count($state['pending']),
                        'errors'=>['discovery'=>'Discovery access was denied. Check the token and save the NOVA connection to retry.']];
                }
                unset($state['discovery_retry']);
                self::save($path,$state);
            }
            // A replacement credential can recover an unrepresentable service deadline.
            // Existing checkpoints have the original token generation.
            if (($state['discovery_retry']['due'] ?? null) === PHP_INT_MAX
                && $tokenGeneration > ($state['discovery_retry']['token_generation'] ?? 0)) {
                unset($state['discovery_retry']);
                self::save($path,$state);
            }
            if (($state['discovery_retry']['due'] ?? 0) > $now) {
                $errors['discovery'] = 'Waiting to retry delivery discovery.';
            } elseif ($wake === null || ($state['discovered_wake'] ?? null) !== $wake || isset($state['discovery_retry'])) {
                try {
                    $page = DeliveryPage::parse($discover($state['cursor']),$state['cursor']);
                } catch (Throwable $e) {
                    $errors['discovery'] = $e->getMessage();
                    $failures = min(8,1 + ($state['discovery_retry']['failures'] ?? 0));
                    $due = $now + min(300,15 * 2 ** ($failures-1));
                    if ($e instanceof ServiceReadError) { $due = max($due,$e->retryAt($now)); }
                    $state['discovery_retry'] = ['failures'=>$failures,'due'=>$due];
                    if ($due === PHP_INT_MAX) { $state['discovery_retry']['token_generation'] = $tokenGeneration; }
                    if ($e instanceof ServiceReadError) { $state['discovery_retry']['http_status'] = $e->getCode(); }
                    if ($e instanceof ServiceReadError && in_array($e->getCode(),[401,403],true)) {
                        $state['discovery_retry'] += ['auth_status'=>$e->getCode(),'generation'=>$generation];
                        self::save($path,$state);
                        return ['items'=>[],'next_cursor'=>$state['cursor'],'pending'=>count($state['pending']),'errors'=>$errors];
                    }
                    self::save($path,$state);
                }
            }
            if (isset($page)) {
                foreach ($page['items'] as $item) {
                    $id = strtolower($item['id']);
                    $previous = $state['pending'][$id]['item'] ?? $state['blocked'][$id]['item'] ?? $state['waiting'][$id]['item'] ?? null;
                    if ($previous && ($previous['content_item_version_id'] !== $item['content_item_version_id']
                        || $previous['source_sha256'] !== $item['source_sha256'])) {
                        throw new RuntimeException('A queued delivery changed discovery identity.');
                    }
                    // Reissued work may start a new attempt, but discovery cannot cancel an outstanding Retry-After.
                    $queued = $state['pending'][$id] ?? [];
                    if (isset($state['blocked'][$id]) || isset($state['waiting'][$id]) || ($queued['service_due'] ?? $queued['due'] ?? 0) > $now) { continue; }
                    $state['pending'][$id] = ['item'=>$item,'failures'=>$queued['failures'] ?? 0,'due'=>0];
                }
                $state['cursor'] = $page['next_cursor'];
                if (!$page['items']) {
                    $state['discovery_completed_at'] = $now;
                    if ($wake !== null) { $state['discovered_wake'] = $wake; }
                }
                unset($state['discovery_retry']);
                self::save($path,$state);
            }
            $released = false;
            $processed = 0;
            $completed = [];
            foreach (array_keys($state['pending']) as $id) {
                $job = $state['pending'][$id];
                if ($job['due'] > $now) { continue; }
                if (++$processed > 10) { break; }
                try {
                    $result = $deliver($job['item']);
                    $completed[] = $result;
                    if (isset($result['original_family']) || isset($result['original_slot'])) {
                        foreach ($state['waiting'] ?? [] as $waitingId=>$waiting) {
                            if ($waiting['family'] !== ($result['original_family'] ?? null)) {
                                if (!isset($result['original_slot']) || !str_ends_with($waiting['family'],$result['original_slot'])) { continue; }
                                if (isset($waiting['primary_url']) && !DraftWriter::matchesPrimaryUrl($waiting['primary_url'],$result['original_url'])) { continue; }
                            }
                            unset($state['waiting'][$waitingId],$waiting['family'],$waiting['primary_url']);
                            $state['pending'][$waitingId] = $waiting;
                            $released = true;
                        }
                    }
                    unset($state['pending'][$id]);
                } catch (WaitingForOriginal $e) {
                    $job['family'] = WaitingForOriginal::key($e->family);
                    $job['primary_url'] = $e->family['primary_url'];
                    $state['waiting'][$id] = $job;
                    unset($state['pending'][$id]);
                } catch (Throwable $e) {
                    $job['failures']++;
                    $job['due'] = $now + min(3600,30 * 2 ** min(7,$job['failures']-1));
                    $job['service_due'] = $e instanceof ServiceReadError ? $e->retryAt($now) : 0;
                    $job['due'] = max($job['due'],$job['service_due']);
                    $job['error'] = $e instanceof ServiceReadError || ($e::class === RuntimeException::class && dirname($e->getFile()) === __DIR__)
                        ? mb_substr($e->getMessage(),0,512) : 'Delivery processing failed.';
                    unset($state['pending'][$id]);
                    $httpStatus = $e instanceof ServiceReadError ? $e->getCode() : null;
                    $reason = match (true) {
                        $httpStatus === 401 => 'authentication_required',
                        $httpStatus === 403 => 'site_ineligible',
                        in_array($httpStatus,[409,412],true) => 'remote_identity_conflict',
                        $job['service_due'] - $now > 86400 => 'retry_after_out_of_bounds',
                        $job['failures'] >= 8 => 'retry_limit',
                        default => null,
                    };
                    if ($reason !== null) {
                        $job['block_reason'] = $reason;
                        $state['blocked'][$id] = $job;
                        $completed[] = ['delivery_id'=>$id,'status'=>'blocked','reason'=>$job['block_reason']];
                        if (in_array($httpStatus,[401,403],true)) {
                            $state['discovery_retry'] = ['auth_status'=>$httpStatus,'generation'=>$generation];
                            self::save($path,$state);
                            return ['items'=>$completed,'next_cursor'=>$state['cursor'],'pending'=>count($state['pending']),
                                'errors'=>[$id=>$job['error']]+$errors];
                        }
                    } else {
                        $errors[$id] = $e->getMessage();
                        $state['pending'][$id] = $job;
                    }
                }
                self::save($path,$state);
            }
            // A failed item has its own retry deadline. Keep scanning later discovery pages
            // and processing already-due items without waiting for that deadline.
            $moreWork = $released || !empty($page['items']) || $processed > 10;
            $deadlines = array_column($state['pending'],'due');
            if (isset($state['discovery_retry']['due'])) { $deadlines[] = $state['discovery_retry']['due']; }
            return ['items'=>$completed,'next_cursor'=>$state['cursor'],'pending'=>count($state['pending']),'errors'=>$errors,
                'more_work'=>$moreWork,'retry_at'=>$deadlines ? min($deadlines) : null];
        } finally {
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    private static function save(string $path, array $state): void
    {
        $tmp = tempnam(dirname($path),'queue-');
        try {
            $bytes = json_encode($state,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$bytes) !== strlen($bytes) || !rename($tmp,$path)) {
                throw new RuntimeException('Cannot persist the delivery queue.');
            }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }
}
