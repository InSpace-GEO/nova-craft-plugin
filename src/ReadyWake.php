<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class ReadyWake
{
    public static function path(string $directory,string $origin,string $site): string
    {
        return $directory.'/ready-'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    }

    public static function accept(string $directory,array $state,string $body,string $timestamp,string $signature): int
    {
        $secret = $state['webhook_secret'] ?? '';
        if ($secret === '' || !preg_match('/^[0-9]{1,12}$/D',$timestamp) || abs(time()-(int)$timestamp)>300
            || !hash_equals('sha256='.hash_hmac('sha256',$timestamp.'.'.$body,$secret),$signature)) { return 401; }
        $event = json_decode($body,true,16);
        if (!is_array($event) || count($event)!==4 || ($event['event'] ?? null)!=='content.ready'
            || ($event['site'] ?? null)!==$state['site_id'] || !is_int($event['version'] ?? null) || $event['version']<1
            || !is_string($event['content_id'] ?? null) || !preg_match('/^[0-9]{1,64}$/D',$event['content_id'])) { return 400; }
        if (empty($state['posting_user_id']) || empty($state['token'])) { return 503; }
        self::signal($directory,$state['base_url'],$state['site_id']);
        return 202;
    }

    public static function signal(string $directory,string $origin,string $site): void
    {
        $path = self::path($directory,$origin,$site);
        // Atomic replacement gives every accepted wake a generation, even during a discovery pass.
        $tmp = tempnam($directory,'wake-');
        try {
            if (!$tmp || file_put_contents($tmp,bin2hex(random_bytes(16))) !== 32 || !rename($tmp,$path)) {
                throw new RuntimeException('Could not retain ready notification.');
            }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }

    public static function pending(string $path): bool
    {
        clearstatcache(true,$path);
        return is_file($path) && (!is_file($path.'.done') || file_get_contents($path)!==file_get_contents($path.'.done'));
    }

    public static function drain(string $path, callable $run): array
    {
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock ready notification.'); }
        try {
            $result = [];
            $errors = [];
            while (self::pending($path)) {
                $generation = file_get_contents($path);
                $result = $run($generation);
                $errors = ($result['errors'] ?? []) + $errors;
                if (!empty($result['more_work'])) { continue; }
                if (!empty($result['busy']) || !empty($result['errors']) || !empty($result['pending'])) {
                    if (isset($result['retry_at'])) {
                        // An incomplete hint after a crash is safe: the worker checks the durable queue again.
                        file_put_contents($path.'.wait',json_encode([$generation,$result['retry_at']],JSON_THROW_ON_ERROR),LOCK_EX);
                    }
                    break;
                }
                // An additional empty page confirms discovery reached the end.
                if (!empty($result['items'])) { continue; }
                if (file_put_contents($path.'.done',$generation) !== 32) { throw new RuntimeException('Cannot checkpoint ready notification.'); }
            }
            if (!empty($result['pending'])) { $result['errors'] = $errors; }
            return $result;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public static function due(string $path,?int $now = null): bool
    {
        if (!self::pending($path)) { return false; }
        if (!is_file($path.'.wait')) { return true; }
        $hint = json_decode((string)file_get_contents($path.'.wait'),true);
        return !is_array($hint) || ($hint[0] ?? null) !== file_get_contents($path)
            || !is_int($hint[1] ?? null) || $hint[1] <= ($now ?? time());
    }

    public static function runAfterResponse(string $root,string $script): bool
    {
        $binary = PHP_BINDIR.(PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        if (!function_exists('proc_open') || !function_exists('proc_close') || !is_executable($binary) || !is_readable($script)) {
            return false;
        }
        // Acknowledge only after PHP has created the process. A failed launch leaves the durable wake available for retry.
        try {
            $process = proc_open([$binary,$script,'--consume-ready'],[
                0=>['pipe','r'],1=>['file','php://stderr','a'],2=>['file','php://stderr','a']
            ],$pipes,$root);
        } catch (\ErrorException $error) {
            // CMS error handlers can promote process-launch warnings to exceptions.
            return false;
        }
        if (!is_resource($process)) { return false; }
        fclose($pipes[0]);
        register_shutdown_function(static function () use ($process) {
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
            elseif (function_exists('litespeed_finish_request')) { litespeed_finish_request(); }
            proc_close($process);
        });
        return true;
    }
}
