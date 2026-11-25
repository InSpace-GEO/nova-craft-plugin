<?php

namespace InSpace\NovaCraft;

use RuntimeException;
use Throwable;

final class DeliveryWorker
{
    /** Persist a whole discovery page before processing any item. The admin history uses a separate cursor. */
    public static function run(string $directory, string $origin, string $site, callable $discover, callable $deliver, ?int $now = null): array
    {
        $now ??= time();
        $root = $directory.'/workers/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
        if (!is_dir($root) && !mkdir($root,0700,true) && !is_dir($root)) { throw new RuntimeException('Cannot open delivery queue.'); }
        $lock = fopen($root.'/lock','c');
        if (!$lock) { throw new RuntimeException('Cannot open worker lock.'); }
        if (!flock($lock,LOCK_EX | LOCK_NB)) { fclose($lock); return ['busy'=>true]; }
        try {
            $path = $root.'/queue.json';
            $state = is_file($path) ? json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR) : ['cursor'=>null,'pending'=>[]];
            if (!array_key_exists('cursor',$state) || ($state['cursor'] !== null && !DeliveryPage::decimalId($state['cursor'])) || !is_array($state['pending'] ?? null)) {
                throw new RuntimeException('Delivery queue checkpoint is invalid.');
            }
            $errors = [];
            if (($state['discovery_retry']['due'] ?? 0) > $now) {
                $errors['discovery'] = 'Waiting to retry delivery discovery.';
            } else {
                try {
                    $page = DeliveryPage::parse($discover($state['cursor']),$state['cursor']);
                } catch (Throwable $e) {
                    $errors['discovery'] = $e->getMessage();
                    $failures = min(8,1 + ($state['discovery_retry']['failures'] ?? 0));
                    $due = $now + min(300,15 * 2 ** ($failures-1));
                    if ($e instanceof ServiceReadError) { $due = max($due,$e->retryAt($now)); }
                    $state['discovery_retry'] = ['failures'=>$failures,'due'=>$due];
                    self::save($path,$state);
                }
            }
            if (isset($page)) {
                foreach ($page['items'] as $item) {
                    $id = strtolower($item['id']);
                    $previous = $state['pending'][$id]['item'] ?? null;
                    if ($previous && ($previous['content_item_version_id'] !== $item['content_item_version_id']
                        || $previous['source_sha256'] !== $item['source_sha256'])) {
                        throw new RuntimeException('A queued delivery changed discovery identity.');
                    }
                    // A later discovery sequence can reissue the same delivery with a new service attempt.
                    $state['pending'][$id] = ['item'=>$item,'failures'=>0,'due'=>0];
                }
                $state['cursor'] = $page['next_cursor'];
                if ($page['items'] || isset($state['discovery_retry'])) {
                    unset($state['discovery_retry']);
                    self::save($path,$state);
                }
            }
            $processed = 0;
            $completed = [];
            foreach (array_keys($state['pending']) as $id) {
                $job = $state['pending'][$id];
                if ($job['due'] > $now) { continue; }
                if (++$processed > 10) { break; }
                try {
                    $completed[] = $deliver($job['item']);
                    unset($state['pending'][$id]);
                } catch (Throwable $e) {
                    $errors[$id] = $e->getMessage();
                    $job['failures']++;
                    $job['due'] = $now + min(3600,30 * 2 ** min(7,$job['failures']-1));
                    if ($e instanceof ServiceReadError) { $job['due'] = max($job['due'],$e->retryAt($now)); }
                    unset($state['pending'][$id]);
                    $state['pending'][$id] = $job;
                }
                self::save($path,$state);
            }
            // A failed item has its own retry deadline. Keep scanning later discovery pages
            // and processing already-due items without waiting for that deadline.
            $moreWork = isset($page) && ($page['items'] !== [] || $processed > 10);
            return ['items'=>$completed,'next_cursor'=>$state['cursor'],'pending'=>count($state['pending']),'errors'=>$errors,'more_work'=>$moreWork];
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
