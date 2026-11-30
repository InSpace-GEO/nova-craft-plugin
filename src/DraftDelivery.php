<?php

namespace InSpace\NovaCraft;

use craft\helpers\StringHelper;
use RuntimeException;
use craft\elements\Entry;

final class DraftDelivery
{
    // Called under the owning connection lock. Retain the event before posting it so a lost response can be replayed.
    public static function run(string $directory, array $connection, string $bytes, string $attempt, string $etag, string $actor, array $plan, bool $allowPublish = false, ?array &$publication = null): string
    {
        $snapshot = json_decode($bytes,true,64,JSON_THROW_ON_ERROR);
        $intent = PublicationPolicy::resolve($snapshot,'draft');
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $key) {
            if (!DeliveryPage::decimalId($snapshot[$key] ?? null)) { throw new RuntimeException('Missing delivery source identity.'); }
        }
        if (!is_int($snapshot['version_number'] ?? null) || $snapshot['version_number'] < 1
            || !preg_match('/^[a-f0-9]{64}$/D',(string)($snapshot['source_sha256'] ?? ''))
            || ($snapshot['site_id'] ?? null) !== $connection['site_id'] || !self::isUuid($snapshot['id'] ?? null) || !self::isUuid($attempt)
            || $etag !== '"'.hash('sha256',$bytes).'"' || !in_array($intent,['draft','publish'],true)) {
            throw new RuntimeException('Snapshot identity or publication intent is incompatible with draft delivery.');
        }
        DraftWriter::primaryFamily($snapshot);
        $root = $directory.'/attempts';
        if (!is_dir($root) && !mkdir($root,0700,true) && !is_dir($root)) { throw new RuntimeException('Cannot create the delivery journal.'); }
        $path = $root.'/'.hash('sha256',json_encode([$connection['base_url'],$connection['site_id'],$snapshot['id'],$attempt],JSON_THROW_ON_ERROR));
        $identity = ['delivery_id'=>$snapshot['id'],'site_id'=>$snapshot['site_id'],'attempt_id'=>$attempt,'delivery_etag'=>$etag,
            'source_sha256'=>$snapshot['source_sha256'],'content_item_version_id'=>$snapshot['content_item_version_id'],'version_number'=>$snapshot['version_number']];
        if (is_file($path)) {
            $job = json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
            if (($job['event']['delivery_etag'] ?? null) !== $etag || $job['actor'] !== $actor
                || ($job['phase'] !== 'complete' && $job['bytes'] !== $bytes)) { throw new RuntimeException('Stored delivery or posting user differs from this attempt.'); }
        } else {
            if ($intent === 'publish' && !$allowPublish) { throw new RuntimeException('This connection is limited to draft delivery.'); }
            $job = ['actor'=>$actor,'bytes'=>$bytes,'event'=>$identity + ['event_id'=>StringHelper::UUID(),'kind'=>'received_complete'],'phase'=>'receiving'];
            self::store($path,$job);
        }
        if ($job['phase'] === 'retired') { throw new ServiceReadError(410); }
        if ($job['phase'] === 'receiving') {
            self::send($connection,$job,$path);
            $job['phase'] = 'received';
            self::store($path,$job);
        }
        if ($job['phase'] === 'received') {
            try {
                $id = DraftWriter::create($directory.'/drafts',$snapshot,$plan,$actor,$allowPublish,$allowPublish && ($connection['allow_live_updates'] ?? false),$updated,$verifiedRich);
                $draft = Entry::find()->id($id)->siteId($plan['scope'][0])->drafts(null)->status(null)->one();
                $url = $draft ? rtrim($draft->getSite()->getBaseUrl(),'/').'/'.$draft->uri : null;
                $live = $draft && !$draft->getIsDraft() && $draft->getIsCanonical() && $draft->getStatus() === Entry::STATUS_LIVE;
                if ($updated && $draft) {
                    $state = $live ? 'publish' : 'draft';
                    $intent = PublicationPolicy::resolve($snapshot,$state,$state);
                }
                if (!$draft || ($intent === 'publish' ? !$live : !$draft->getIsUnpublishedDraft()) || $url !== rtrim($snapshot['url'],'/')) {
                    throw new RuntimeException('Cannot verify the saved draft URL and status.');
                }
                foreach (RichText::groups($plan) as $parent=>$changes) {
                    $plan['values'] = array_diff_key($plan['values'],$changes);
                    $plan['omit_on_create'] = array_diff($plan['omit_on_create'],array_keys($changes));
                    if (isset($verifiedRich[$parent])) { $plan['values'][$parent] = $verifiedRich[$parent]; }
                }
                if (DraftWriter::mappedValues($draft,$plan) !== $plan['values']) { throw new RuntimeException('Cannot verify the saved mapped fields.'); }
                foreach ($updated ? [] : $plan['omit_on_create'] as $handle) {
                    $value = DraftWriter::fieldValue($draft,$handle,$plan);
                    if (NativeField::isRelation($draft->getFieldLayout()->getFieldByHandle($handle))) {
                        if ($value instanceof \craft\elements\db\ElementQueryInterface && !(clone $value)->status(null)->exists()) { continue; }
                    } elseif (in_array($value,[null,''],true)) { continue; }
                    throw new RuntimeException('Cannot verify the saved omission for '.$handle.'.');
                }
                $at = gmdate('Y-m-d\TH:i:s\Z');
                $job['draft_id'] = $id;
                $job['event'] = $identity + ['event_id'=>StringHelper::UUID(),'kind'=>'publication_succeeded',
                    'published_at'=>$at,'publication_ref'=>'craft:entry:'.$id,
                    'publication'=>['url'=>$url,'url_status'=>$live ? 'final' : 'provisional','cms_status'=>$live ? 'live' : 'draft','observed_at'=>$at,
                        'native'=>['system'=>'craft','type'=>'entry','id'=>$id]]];
            } catch (DestinationOccupied $error) {
                $job['event'] = $identity + ['event_id'=>StringHelper::UUID(),'kind'=>'publication_failed','reason'=>'destination_url_occupied'];
            }
            $job['phase'] = 'reporting';
            self::store($path,$job);
        }
        if ($job['phase'] === 'reporting') {
            self::send($connection,$job,$path);
            $job['phase'] = 'complete';
            unset($job['bytes']);
            self::store($path,$job);
        }
        if ($job['phase'] !== 'complete') { throw new RuntimeException('Invalid delivery journal phase.'); }
        if ($job['event']['kind'] === 'publication_failed') {
            throw new ReportedPublicationFailure('The destination URL is already in use. Posting-service acknowledged the failure.');
        }
        $publication = $job['event']['publication'];
        return $job['draft_id'];
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$value) === 1;
    }

    private static function send(array $connection, array $job, string $path): void
    {
        $event = $job['event'];
        $url = $connection['base_url'].'/v1/sites/'.$event['site_id'].'/deliveries/'.$event['delivery_id'].'/events';
        $http = curl_init($url);
        $body = '';
        $retryAfter = '';
        curl_setopt_array($http,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($event,JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','Authorization: Bearer '.$connection['token']],
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,
            CURLOPT_HEADERFUNCTION=>static function ($http,string $line) use (&$retryAfter): int {
                if (stripos($line,'Retry-After:') === 0) { $retryAfter = trim(substr($line,12)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($http,string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>65536) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            }]);
        $ok = curl_exec($http);
        $status = curl_getinfo($http,CURLINFO_RESPONSE_CODE);
        if ($status === 410) {
            // Keep the frozen snapshot and exact pending receipt for reconciliation.
            $job['phase'] = 'retired';
            self::store($path,$job);
            throw new ServiceReadError(410);
        }
        if (in_array($status,[401,403,409,412],true)) { throw new ServiceReadError($status); }
        if (in_array($status,[429,503],true) && $retryAfter !== '') {
            throw new ServiceReadError($status,$retryAfter);
        }
        if (!$ok || $status !== 202) { throw new RuntimeException("Receipt not confirmed (HTTP $status). Retry this attempt."); }
        $reply = json_decode($body,true,16,JSON_THROW_ON_ERROR);
        foreach (['event_id','site_id','delivery_id','attempt_id','kind'] as $key) {
            if (($reply[$key] ?? null) !== $event[$key]) { throw new RuntimeException('Receipt acknowledgment identity mismatch.'); }
        }
        if (($reply['status'] ?? null) !== 'pending' || !is_string($reply['accepted_at'] ?? null) || strtotime($reply['accepted_at']) === false) {
            throw new RuntimeException('Invalid receipt acknowledgment.');
        }
    }

    private static function store(string $path, array $job): void
    {
        $tmp = tempnam(dirname($path),'attempt-');
        try {
            $json = json_encode($job,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$path)) { throw new RuntimeException('Cannot persist delivery progress.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }
}
