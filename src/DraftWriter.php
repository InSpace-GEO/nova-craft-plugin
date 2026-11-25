<?php
namespace InSpace\NovaCraft;

use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\models\Section;
use RuntimeException;

final class DraftWriter
{
    private static function store(string $path, array $record): void
    {
        $tmp = tempnam(dirname($path),'draft-');
        try {
            $bytes = json_encode($record,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$bytes) !== strlen($bytes) || !rename($tmp,$path)) { throw new RuntimeException('Could not persist draft identity.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }

    /** Create an unpublished entry for one verified snapshot. Never adopt an existing URL. */
    public static function create(string $directory, array $delivery, array $plan, string $actorId): string
    {
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $identity) {
            if (!DeliveryPage::decimalId($delivery[$identity] ?? null)) { throw new RuntimeException('Missing native delivery source identity.'); }
        }
        if (!is_int($delivery['version_number'] ?? null) || $delivery['version_number'] < 1
            || isset($delivery['url_family']) || PublicationPolicy::resolve($delivery, 'draft') !== 'draft') {
            throw new RuntimeException('This delivery requires another publication policy or has no source identity.');
        }
        [$siteId,$sectionId,$typeId,$exampleId] = $plan['scope'];
        $example = Entry::find()->id($exampleId)->siteId($siteId)->sectionId($sectionId)->typeId($typeId)->one();
        $actor = User::find()->id($actorId)->status('active')->one();
        if (!$example || !$actor || !$example->canView($actor) || !$example->canDuplicateAsDraft($actor)
            || !$actor->can('editSite:'.$example->getSite()->uid)) {
            throw new RuntimeException('The example or the authorized posting user is unavailable.');
        }
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $nativeLanguage = strtolower(str_replace('_','-',$example->getSite()->language));
        if ($language !== $nativeLanguage || $example->getSection()->type !== Section::TYPE_CHANNEL
            || count(ElementHelper::supportedSitesForElement($example)) !== 1) {
            throw new RuntimeException('The entry requires a different site, section or propagation policy.');
        }
        $url = $delivery['url'] ?? null;
        if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL)) { throw new RuntimeException('A native destination URL is required.'); }
        $base = rtrim($example->getSite()->getBaseUrl(),'/').'/';
        $url = rtrim($url,'/');
        $slug = basename($url);
        if (!str_starts_with($url,$base) || !preg_match('/^[\pL\pN]+(?:[-_][\pL\pN]+)*$/uD',$slug)) {
            throw new RuntimeException('Invalid URL for the native site.');
        }
        $uri = substr($url,strlen($base));
        $attributes = ['slug'=>$slug,'authorIds'=>[$actor->id],'expiryDate'=>null,'postDate'=>null];
        $values = $plan['values'];
        foreach ($plan['omit_on_create'] as $handle) { $values[$handle] = null; }
        foreach ($values as $handle=>$value) {
            if ($handle === 'title' && $example->getType()->hasTitleField && is_string($value) && trim($value) !== '') {
                $attributes['title'] = $value;
                continue;
            }
            $field = $example->getFieldLayout()->getFieldByHandle($handle);
            $type = NativeField::valueType($field);
            $expected = in_array($handle,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
            if (!$type || ($value !== null && $type !== $expected) || ($value === null && $field->layoutElement?->required)) {
                throw new RuntimeException('A destination field changed or cannot be omitted.');
            }
            if ($value !== null && $type === 'url') {
                if (!NativeField::validUrl($value) || strlen($value) > $field->maxLength) { throw new RuntimeException('Invalid URL for the native Link field.'); }
                $original = $example->getFieldValue($handle);
                $value = ['type'=>'url','value'=>$value] + ($original?->serialize() ?? []);
            }
            $attributes['fieldValues'][$handle] = $value;
        }

        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new RuntimeException('Draft storage unavailable.'); }
        $path = $directory.'/'.hash('sha256',json_encode([$siteId,$uri],JSON_THROW_ON_ERROR));
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Could not lock the draft target.'); }
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        try {
            $user->setIdentity($actor);
            $identity = [$delivery['site_id'],$delivery['url_id'],$delivery['id'],$delivery['content_item_version_id'],$delivery['source_sha256']];
            if (is_file($path)) {
                $record = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
                if ($record['identity'] !== $identity) { throw new RuntimeException('This URL already belongs to another delivery.'); }
                $existing = Entry::find()->uid($record['uid'])->siteId($siteId)->drafts(null)->status(null)->one();
                if ($existing) {
                    if (!$existing->getIsUnpublishedDraft() || $existing->uri !== $uri || $existing->typeId != $typeId
                        || $existing->sectionId != $sectionId || !$existing->canSave($actor)) { throw new RuntimeException('The retained draft requires review.'); }
                    if (empty($record['committed'])) { self::store($path,$record + ['committed'=>true]); }
                    return (string)$existing->id;
                }
                if (!empty($record['committed'])) { throw new RuntimeException('The previously saved native draft was removed.'); }
            } else {
                $record = ['uid'=>StringHelper::UUID(),'identity'=>$identity];
            }
            $elements = Craft::$app->getElements();
            if ($elements->getElementByUri($uri,$siteId,false) || Entry::find()->siteId($siteId)->uri($uri)->status(null)->drafts(null)->exists()) {
                throw new RuntimeException('The destination URL is already in use.');
            }
            self::store($path,$record);
            $draft = Craft::$app->getDb()->transaction(function () use ($elements,$example,$attributes,$record,$uri,$actor) {
                $draft = $elements->duplicateElement($example,$attributes+['uid'=>$record['uid']],false,true);
                if (!$draft->getIsUnpublishedDraft() || $draft->uri !== $uri || $draft->uid !== $record['uid'] || !$draft->canSave($actor)) {
                    throw new RuntimeException('Craft could not create the requested unpublished entry at the exact URI.');
                }
                return $draft;
            });
            self::store($path,$record + ['committed'=>true]);
            return (string)$draft->id;
        } finally { $user->setIdentity($previous); flock($lock,LOCK_UN); fclose($lock); }
    }
}
