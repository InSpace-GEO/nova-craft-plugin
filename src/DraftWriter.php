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
    private const OPTION_FIELDS = [
        \craft\fields\Checkboxes::class, \craft\fields\MultiSelect::class,
        \craft\fields\Dropdown::class, \craft\fields\RadioButtons::class,
    ];

    private static function saveError(Entry $entry,string $fallback): RuntimeException
    {
        // Validators can include submitted content in their messages. Use the layout's own labels.
        $known = $entry->attributeLabels();
        $fields = [];
        foreach (array_keys($entry->getErrors()) as $attribute) {
            $handle = str_starts_with($attribute,'field:') ? substr($attribute,6) : $attribute;
            if (isset($known[$handle])) { $fields[$handle] = $known[$handle]; }
        }
        return new RuntimeException($fields ? $fallback.' Review the following fields: '.implode(', ',$fields).'.' : $fallback);
    }

    public static function siteOwnsUrl(int $siteId,string $url,array $sites): bool
    {
        $destination = parse_url($url);
        if (!isset($destination['host'],$destination['scheme'])) { return false; }
        $path = trim($destination['path'] ?? '','/').'/';
        $port = $destination['port'] ?? ($destination['scheme'] === 'https' ? 443 : 80);
        $best = -1;
        $owner = null;
        foreach ($sites as $site) {
            $base = $site->getBaseUrl();
            if (!$base || !$site->hasUrls) { continue; }
            $parts = parse_url($base);
            if ($parts === false || (isset($parts['host']) && strcasecmp($parts['host'],$destination['host']) !== 0)) { continue; }
            $prefix = trim($parts['path'] ?? '','/');
            if ($prefix !== '' && !str_starts_with($path,$prefix.'/')) { continue; }
            // Craft's web request scores the base path first, then the port and scheme.
            $scheme = $parts['scheme'] ?? $destination['scheme'];
            $basePort = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
            $score = strlen($prefix)*100 + ($port === $basePort ? 100 : 0) + ($scheme === $destination['scheme'] ? 10 : 0);
            if ($score < $best) { continue; }
            $owner = $score === $best ? null : (int)$site->id;
            $best = $score;
        }
        return $owner === $siteId;
    }

    public static function acceptsLanguage(string $language,\craft\models\Site $site,array $sites): bool
    {
        $language = strtolower(str_replace('_','-',$language));
        $native = strtolower(str_replace('_','-',$site->language));
        if (in_array($language,[$native,explode('-',$native)[0]],true)) { return true; }
        if (!preg_match('/^([a-z]{2,3})-(?:[a-z]{2}|[0-9]{3})$/D',$language,$parts) || $parts[1] !== $native) { return false; }
        foreach ($sites as $other) {
            if ($other->id !== $site->id && explode('-',strtolower(str_replace('_','-',$other->language)))[0] === $native) {
                return false;
            }
        }
        return true;
    }

    public static function writesToSingleSite(Entry $entry): bool
    {
        return array_column(ElementHelper::supportedSitesForElement($entry),'siteId') === [(int)$entry->siteId];
    }

    private static function requireWritableDesign(Entry $entry): void
    {
        if ($entry->getSection()->type !== Section::TYPE_CHANNEL || !self::writesToSingleSite($entry)) {
            throw new RuntimeException('The layout requires a channel that writes to the selected Craft site only.');
        }
    }

    public static function checkSyncDesign(Entry $example, ?array $capture): void
    {
        $entry = $capture === null ? $example : self::restoreExample($capture,$example->siteId,$example->sectionId,$example->typeId);
        self::requireWritableDesign($entry);
    }

    private static function authorAttributes(array $ids): array
    {
        if (method_exists(Entry::class, 'getAuthorIds')) {
            return ['authorIds'=>$ids];
        }
        if (count($ids) > 1) {
            throw new RuntimeException('This Craft version accepts a single author.');
        }
        return ['authorId'=>$ids[0] ?? null];
    }

    public static function captureExample(Entry $entry): ?array
    {
        $sources = [];
        $fields = self::captureFields($entry,$sources);
        return $fields === null ? null : ['title'=>$entry->title,'authors'=>(method_exists($entry,'getAuthorIds') ? $entry->getAuthorIds() : array_values(array_filter([$entry->authorId]))),'fields'=>$fields]
            + ($sources ? ['matrixSources'=>$sources] : []);
    }

    public static function captureRichFields(Entry $entry): array
    {
        $fields = [];
        foreach (Plugin::layoutFields($entry->getFieldLayout()) as $field) {
            if (!in_array($field::class,NativeField::RICH_TEXT_TYPES,true)) { continue; }
            $html = self::captureHtml($entry,$field);
            if (preg_match('/<craft-entry\b/i', (string)$html)) { continue; }
            $fields[$field->handle] = ['uid'=>$field->uid, 'instance'=>NativeField::instanceId($entry,$field),
                'type'=>$field::class, 'value'=>$html];
        }
        return $fields;
    }

    private static function captureHtml(Entry $entry,\craft\base\FieldInterface $field): ?string
    {
        $raw = $entry->getFieldValue($field->handle)?->getRawContent();
        if (!$raw || stripos($raw,'<img') === false || stripos($raw,'<craft-entry') !== false) { return $raw; }
        // CKEditor may recognize an existing local image as a Craft asset on the next save.
        $serialized = $field->serializeValue($raw,$entry);
        if (!is_string($serialized) || $serialized === $raw) { return $raw; }
        $withoutNewRefs = preg_replace('~(\bsrc=")\{asset:[0-9]+:url\|\|([^{}"]+)\}(")~i','$1$2$3',$serialized);
        return $withoutNewRefs === $raw ? $serialized : $raw;
    }

    private static function captureFields(Entry $entry,?array &$sources = null): ?array
    {
        $fields = [];
        foreach (Plugin::layoutFields($entry->getFieldLayout()) as $field) {
            if ($field::class === \craft\fields\Matrix::class) {
                if (!method_exists(Entry::find(), 'owner')) { return null; }
                $blocks = [];
                foreach (Entry::find()->owner($entry)->fieldId($field->id)->siteId($entry->siteId)->status(null)->all() as $block) {
                    if ($block->primaryOwnerId != $entry->id || ($block->enabled && !$block->getEnabledForSite())
                        || $block->expiryDate || $block->postDate > \craft\helpers\DateTimeHelper::now() || $block->getIsDraft()) {
                        return null;
                    }
                    $nested = $sources === null ? null : [];
                    $children = self::captureFields($block,$nested);
                    if ($children === null) { return null; }
                    if ($sources !== null) { $sources[$field->handle][] = $block->uid; }
                    if ($nested) { $sources['@children'][$block->uid] = $nested; }
                    $blocks[] = ['typeUid'=>$block->getType()->uid,'title'=>$block->getType()->hasTitleField ? $block->title : null,
                        'slug'=>$block->getType()->showSlugField ? $block->slug : null,
                        'enabled'=>$block->enabled,'collapsed'=>$block->collapsed,'fields'=>$children];
                }
                $value = $blocks;
            } elseif (in_array($field::class,NativeField::RICH_TEXT_TYPES,true)) {
                $value = self::captureHtml($entry,$field);
                // Embedded entries need Craft's native ownership and duplication handling.
                if ($value && preg_match('/<craft-entry\b/i',$value)) { return null; }
            } elseif ($field::class === \nystudio107\seomatic\fields\SeoSettings::class) {
                // Keep the native per-entry settings alongside the other fields of the selected design.
                $value = $field->serializeValue($entry->getFieldValue($field->handle),$entry);
            } elseif (in_array($field::class, self::OPTION_FIELDS, true)) {
                $value = $field->serializeValue($entry->getFieldValue($field->handle), $entry);
            } elseif (NativeField::isRelation($field)) {
                $value = array_map('intval',$field->serializeValue($entry->getFieldValue($field->handle),$entry));
            } else {
                if (!in_array($field::class,[\craft\fields\PlainText::class,\craft\fields\Link::class,
                    \craft\fields\Number::class,\craft\fields\Lightswitch::class,\craft\fields\Email::class],true)) { return null; }
                $value = $entry->getFieldValue($field->handle);
                if ($field instanceof \craft\fields\Link) { $value = $value?->serialize(); }
            }
            $fields[$field->handle] = ['uid'=>$field->uid,'instance'=>NativeField::instanceId($entry,$field),'type'=>$field::class,
                'value'=>$value];
        }
        return $fields;
    }

    private static function restoreExample(array $capture, int $siteId, int $sectionId, int $typeId): Entry
    {
        $section = Plugin::sections()->getSectionById($sectionId);
        if (!$section || !in_array($typeId,array_column($section->getEntryTypes(),'id'),true)) {
            throw new RuntimeException('The captured entry type is unavailable in this section.');
        }
        $entry = new Entry(['siteId'=>$siteId,'sectionId'=>$sectionId,'typeId'=>$typeId,'title'=>$capture['title'],...self::authorAttributes($capture['authors'])]);
        $entry->setFieldValues(self::restoreFields($entry,$capture['fields']));
        return $entry;
    }

    private static function restoreFields(Entry $entry,array $capture,array $sources = []): array
    {
        $values = [];
        foreach ($capture as $handle=>$saved) {
            $field = $entry->getFieldLayout()->getFieldByHandle($handle);
            if (!$field || $field->uid !== $saved['uid'] || $field::class !== $saved['type']
                || (isset($saved['instance']) && $saved['instance'] !== NativeField::instanceId($entry,$field))) {
                throw new RuntimeException('A captured field changed. Review the entry layout and sync again.');
            }
            $value = $saved['value'];
            if (in_array($field::class, self::OPTION_FIELDS, true)) {
                // On a fresh entry Craft interprets null as "use the configured default".
                $multiple = $field instanceof \craft\fields\Checkboxes || $field instanceof \craft\fields\MultiSelect;
                $value ??= $multiple ? [] : '__blank__';
                $normalized = $field->normalizeValue($value, $entry);
                if ($field->serializeValue($normalized, $entry) !== $saved['value']) {
                    throw new RuntimeException('A captured selection changed. Review the entry layout and sync again.');
                }
            }
            if ($field instanceof \craft\fields\Number && $value !== null &&
                ((!is_float($value) && !is_int($value)) || ($field->min !== null && $value < $field->min)
                    || ($field->max !== null && $value > $field->max) || round($value,$field->decimals) != $value)) {
                throw new RuntimeException('A captured number no longer fits its Craft field. Review the layout and sync again.');
            }
            if ($field instanceof \craft\fields\Matrix) {
                $types = array_column($field->getEntryTypes(),null,'uid');
                $blocks = [];
                foreach ($value as $index=>$block) {
                    $type = $types[$block['typeUid']] ?? null;
                    if (!$type) { throw new RuntimeException('A captured Matrix entry type changed. Review the layout and sync again.'); }
                    $child = new Entry(['siteId'=>$entry->siteId,'typeId'=>$type->id,'fieldId'=>$field->id]);
                    $child->setOwner($entry);
                    $source = $sources[$handle][$index] ?? null;
                    if ($source) { $child->uid = MatrixTargets::uid($entry->uid,$source); }
                    $blocks['new'.($index+1)] = ['type'=>$type->handle,'fields'=>self::restoreFields($child,$block['fields'],$sources['@children'][$source] ?? [])]
                        + ($source ? ['uid'=>$child->uid] : []) + array_intersect_key($block,array_flip(['title','slug','enabled','collapsed']));
                }
                $value = $blocks;
            }
            $values[$handle] = $value;
        }
        return $values;
    }

    private static function store(string $path, array $record): void
    {
        $tmp = tempnam(dirname($path),'draft-');
        try {
            $bytes = json_encode($record,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$bytes) !== strlen($bytes) || !rename($tmp,$path)) { throw new RuntimeException('Could not persist draft identity.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }

    public static function primaryFamily(array $delivery): ?string
    {
        $family = $delivery['url_family'] ?? null;
        if ($family === null) { return null; }
        if (!is_array($family) || count($family) !== 4 || !DeliveryPage::decimalId($family['url_group_id'] ?? null)
            || !DeliveryPage::decimalId($family['primary_url_id'] ?? null) || !is_string($family['primary_language'] ?? null)
            || !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD',$family['primary_language'])
            || !is_string($family['primary_url'] ?? null) || !is_string($delivery['url'] ?? null)) {
            throw new RuntimeException('The delivery has an invalid URL family.');
        }
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $primary = $family['primary_url'];
        if ($primary === '' || str_starts_with($primary,'//') || preg_match('~[?#\s\\\\]|(?:^|/)(?:\.|%2e){1,2}(?:/|$)~i',$primary)
            || (parse_url($primary,PHP_URL_SCHEME) !== null && !NativeField::validUrl($primary))) {
            throw new RuntimeException('The primary URL in the delivery family is invalid.');
        }
        $sameUrl = self::matchesPrimaryUrl($primary,$delivery['url']);
        $original = $family['primary_url_id'] === $delivery['url_id'] && strtolower($family['primary_language']) === $language;
        // Regional domains may share a path. Resolve a relative original against the retained entry.
        if (($original && !$sameUrl) || (!$original && $sameUrl && preg_match('~^https?://~i',$primary))) {
            throw new RuntimeException('The primary URL differs from the family identity.');
        }
        if (!$original) {
            if ($family['primary_url_id'] === $delivery['url_id']) { throw new RuntimeException('The primary language differs from the family identity.'); }
            return null;
        }
        return $family['url_group_id'];
    }

    public static function matchesPrimaryUrl(string $primary,string $url): bool
    {
        return preg_match('~^https?://~i',$primary) ? rtrim($primary,'/') === rtrim($url,'/')
            : rtrim('/'.ltrim($primary,'/'),'/') === rtrim((string)parse_url($url,PHP_URL_PATH),'/');
    }

    /** Reserve one native UID for the original while the destination journal is locked. */
    private static function pinOriginal(string $path,array &$record,?string $group,array $owner,string $url,string $language): void
    {
        if ($group === null) { return; }
        if (($record['owner'] ?? null) !== $owner || (isset($record['url_group_id']) && $record['url_group_id'] !== $group)) {
            throw new RuntimeException('The original entry already belongs to another source or URL family.');
        }
        $family = dirname($path).'/family-'.hash('sha256',json_encode([$owner[0],$owner[1],$group],JSON_THROW_ON_ERROR));
        $pin = ['destination'=>basename($path),'owner'=>$owner,'uid'=>$record['uid'],'url'=>$url,'language'=>$language];
        $lock = fopen($family.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock the original entry family.'); }
        try {
            $reserved = is_file($family);
            if ($reserved && json_decode(file_get_contents($family),true,flags:JSON_THROW_ON_ERROR) !== $pin) {
                throw new RuntimeException('This URL family already identifies another original entry.');
            }
            // Retain the generated UID before creating the family index so a retry can finish either write.
            if (!isset($record['url_group_id'])) {
                $record['url_group_id'] = $group;
                self::store($path,$record);
            }
            if (!$reserved) { self::store($family,$pin); }
        } finally { fclose($lock); }
    }

    private static function recoverOriginal(string $directory,array $family,array $owner,Entry $example,User $actor): void
    {
        $sites = Craft::$app->getSites()->getAllSites(false);
        $matches = [];
        foreach ($sites as $site) {
            if ($site->id === $example->siteId || !$site->hasUrls) { continue; }
            if (!self::acceptsLanguage($family['primary_language'],$site,$sites)) { continue; }
            $base = rtrim($site->getBaseUrl(),'/').'/';
            $primary = $family['primary_url'];
            if (!preg_match('~^https?://~i',$primary)) {
                $basePath = parse_url($base,PHP_URL_PATH) ?: '/';
                $primary = substr($base,0,-strlen($basePath)).'/'.ltrim($primary,'/');
            }
            $primary = rtrim($primary,'/');
            if (!str_starts_with($primary,$base) || !self::siteOwnsUrl($site->id,$primary,$sites)) { continue; }
            $uri = substr($primary,strlen($base));
            $path = $directory.'/'.hash('sha256',json_encode([$site->id,$uri],JSON_THROW_ON_ERROR));
            if (!is_file($path)) { continue; }
            $record = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
            if (array_slice($record['owner'] ?? [],0,5) === [...array_slice($owner,0,4),$family['primary_url_id']]) {
                $matches[] = [$path,$primary,$site->id,$uri];
            }
        }
        if (!$matches) { throw new WaitingForOriginal($family); }
        if (count($matches) !== 1) { throw new RuntimeException('Multiple retained entries match the original URL.'); }
        [[$path,$url,$siteId,$uri]] = $matches;
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) { throw new RuntimeException('The original entry is being updated.'); }
        try {
            $record = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
            if (empty($record['committed'])) { throw new WaitingForOriginal($family); }
            $entry = Entry::find()->uid($record['uid'])->siteId($siteId)->drafts(null)->status(null)->one();
            $native = strtolower(str_replace('_','-',$entry?->getSite()->language ?? ''));
            if (!$entry || $entry->uri !== $uri || $entry->sectionId != $example->sectionId || $entry->typeId != $example->typeId
                || !NativeField::canView($entry,$actor) || !$actor->can('editSite:'.$entry->getSite()->uid)
                || (!$entry->getIsUnpublishedDraft() && (!$entry->getIsCanonical() || $entry->getStatus() !== Entry::STATUS_LIVE))
                || isset($record['original_uid']) || (isset($record['language'])
                    ? $record['language'] !== strtolower($family['primary_language'])
                    : !in_array(strtolower($family['primary_language']),[$native,explode('-',$native)[0]],true))) {
                throw new RuntimeException('The retained original entry no longer matches its URL family.');
            }
            self::pinOriginal($path,$record,$family['url_group_id'],$record['owner'],$url,strtolower($family['primary_language']));
        } finally { fclose($lock); }
    }

    private static function bindFamily(string $path,array &$record,array $delivery,?string $group,array $owner,string $url,string $language,Entry $example,User $actor): void
    {
        $record['language'] = $language;
        $family = $delivery['url_family'] ?? null;
        if ($group !== null || $family === null) {
            if (isset($record['original_uid'])) { throw new RuntimeException('The localized entry requires its original URL family.'); }
            self::pinOriginal($path,$record,$group,$owner,$url,$language);
            return;
        }
        $index = dirname($path).'/family-'.hash('sha256',json_encode([$owner[0],$owner[1],$family['url_group_id']],JSON_THROW_ON_ERROR));
        if (!is_file($index)) { self::recoverOriginal(dirname($path),$family,$owner,$example,$actor); }
        $pin = json_decode(file_get_contents($index),true,flags:JSON_THROW_ON_ERROR);
        if (array_slice($pin['owner'],0,4) !== array_slice($owner,0,4) || $pin['owner'][4] !== $family['primary_url_id']
            || $pin['language'] !== strtolower($family['primary_language']) || !self::matchesPrimaryUrl($family['primary_url'],$pin['url'])) {
            throw new RuntimeException('The original Craft entry differs from the delivery family identity.');
        }
        $saved = json_decode(file_get_contents(dirname($path).'/'.$pin['destination']),true,flags:JSON_THROW_ON_ERROR);
        if (empty($saved['committed'])) { throw new WaitingForOriginal($family); }
        $original = Entry::find()->uid($pin['uid'])->site('*')->drafts(null)->status(null)->one();
        $sites = Craft::$app->getSites()->getAllSites(false);
        if (!$original || $original->siteId == $example->siteId || $original->sectionId != $example->sectionId || $original->typeId != $example->typeId
            || $saved['owner'] !== $pin['owner'] || $saved['uid'] !== $original->uid || $saved['url_group_id'] !== $family['url_group_id']
            || (!$original->getIsUnpublishedDraft() && (!$original->getIsCanonical() || $original->getStatus() !== Entry::STATUS_LIVE))
            || rtrim($original->getSite()->getBaseUrl(),'/').'/'.$original->uri !== $pin['url']
            || !self::siteOwnsUrl($original->siteId,$pin['url'],$sites) || !self::acceptsLanguage($pin['language'],$original->getSite(),$sites)
            || !NativeField::canView($original,$actor) || !$actor->can('editSite:'.$original->getSite()->uid)) {
            throw new RuntimeException('The original entry, its site or its posting permissions changed.');
        }
        if (isset($record['url_group_id']) && ($record['url_group_id'] !== $family['url_group_id'] || ($record['original_uid'] ?? null) !== $original->uid)) {
            throw new RuntimeException('This entry already belongs to another URL family.');
        }
        if (!isset($record['original_uid']) && !empty($record['committed'])) {
            throw new RuntimeException('An independent entry already owns this destination.');
        }
        $slot = $index.'-site-'.$example->siteId;
        $binding = ['uid'=>$record['uid'],'destination'=>basename($path),'owner'=>$owner,'original_uid'=>$original->uid];
        $lock = fopen($slot.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock the localized entry.'); }
        try {
            if (is_file($slot) && json_decode(file_get_contents($slot),true,flags:JSON_THROW_ON_ERROR) !== $binding) {
                throw new RuntimeException('A different entry owns this site in the URL family.');
            }
            $record['original_uid'] = $original->uid;
            $record['url_group_id'] = $family['url_group_id'];
            self::store($path,$record);
            if (!is_file($slot)) { self::store($slot,$binding); }
        } finally { fclose($lock); }
    }

    public static function canSaveDraft(Entry $entry, User $actor): bool
    {
        if (method_exists($entry, 'canSave')) {
            return $entry->canSave($actor);
        }
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        try {
            $user->setIdentity($actor);
            return Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->drafts(null)->editable()->exists();
        } finally {
            $user->setIdentity($previous);
        }
    }

    private static function now(): \DateTime
    {
        return method_exists(\craft\helpers\DateTimeHelper::class, 'now')
            ? \craft\helpers\DateTimeHelper::now()
            : new \DateTime('now',new \DateTimeZone(Craft::$app->getTimeZone()));
    }

    private static function canPublish(Entry $entry, User $actor): bool
    {
        $elements = Craft::$app->getElements();
        if (method_exists($elements, 'canSaveCanonical')) {
            return $elements->canSave($entry,$actor) && $elements->canSaveCanonical($entry,$actor);
        }
        $section = $entry->getSection()->uid;
        $own = (int)$entry->authorId === (int)$actor->id;
        if (version_compare(Craft::$app->getVersion(),'4.0','<')) {
            return $actor->can("publishEntries:$section") && ($own || $actor->can("publishPeerEntries:$section"));
        }
        return $actor->can("saveEntries:$section") && ($own || $actor->can("savePeerEntries:$section"));
    }

    private static function mayCopyExample(Entry $example, User $actor, int $exampleId): bool
    {
        if (method_exists($example, 'canDuplicateAsDraft')) {
            return $example->canView($actor) && $example->canDuplicateAsDraft($actor);
        }
        $source = Entry::find()->id($exampleId)->siteId($example->siteId)->sectionId($example->sectionId)
            ->typeId($example->typeId)->status(null)->drafts(null)->one();
        if (!$source || !self::canSaveDraft($source, $actor)) {
            return false;
        }
        if (method_exists($source, 'canDuplicate')) {
            return $source->canView($actor) && $source->canDuplicate($actor);
        }
        return $actor->can('createEntries:'.$source->getSection()->uid);
    }

    /** Resolve native ownership before creating or updating a delivery target. */
    public static function create(string $directory, array $delivery, array $plan, string $actorId, bool $allowPublish = false, bool $allowLiveUpdates = false, ?bool &$updated = null, ?array &$verifiedRich = null): string
    {
        $updated = false;
        $verifiedRich = [];
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $identity) {
            if (!DeliveryPage::decimalId($delivery[$identity] ?? null)) { throw new RuntimeException('Missing native delivery source identity.'); }
        }
        $intent = PublicationPolicy::resolve($delivery,'draft');
        $publish = $intent === 'publish' && $allowPublish;
        if (!is_int($delivery['version_number'] ?? null) || $delivery['version_number'] < 1
            || (!$publish && $intent !== 'draft')) {
            throw new RuntimeException('This delivery requires another publication policy or has no source identity.');
        }
        $group = self::primaryFamily($delivery);
        [$siteId,$sectionId,$typeId,$exampleId] = $plan['scope'];
        $liveDesignFields = !empty($plan['example']['nativeDuplicate']) ? $plan['example']['fields'] : [];
        $rich = RichText::groups($plan);
        $articleHashes = [];
        $initialArticleHashes = [];
        foreach ($plan['article_fields'] ?? [] as $handle) {
            if (!in_array($plan['example']['fields'][$handle]['type'] ?? '',NativeField::RICH_TEXT_TYPES,true) || isset($rich[$handle])) {
                throw new RuntimeException('The complete article requires its own captured CKEditor field.');
            }
            if (array_key_exists($handle,$plan['values'])) {
                $articleHashes[$handle] = hash('sha256',$plan['values'][$handle]);
            } else {
                // An optional body can be supplied later if the copied example is still intact.
                $initialArticleHashes[$handle] = hash('sha256',(string)$plan['example']['fields'][$handle]['value']);
            }
        }
        $original = [];
        foreach ($rich as $parent=>$changes) {
            $saved = $plan['example']['fields'][$parent] ?? [];
            if (!in_array($saved['type'] ?? null,NativeField::RICH_TEXT_TYPES,true) || isset($plan['values'][$parent]) || in_array($parent,$plan['omit_on_create'],true)) {
                throw new RuntimeException('The formatted field needs its own captured design without a whole-field rule.');
            }
            $html = $saved['value'];
            $original[$parent] = RichText::fields($parent,$html);
            $plan['values'][$parent] = RichText::replace($parent,$html,$changes,$original[$parent],null);
            $plan['example']['fields'][$parent]['value'] = $plan['values'][$parent];
            $plan['values'] = array_diff_key($plan['values'],$changes);
            $plan['omit_on_create'] = array_diff($plan['omit_on_create'],array_keys($changes));
            $verifiedRich[$parent] = $plan['values'][$parent];
        }
        $matrix = MatrixTargets::applyToExample($plan);
        $captured = isset($plan['example']) && empty($plan['example']['nativeDuplicate']);
        $example = $captured ? self::restoreExample($plan['example'],$siteId,$sectionId,$typeId)
            : Entry::find()->id($exampleId)->siteId($siteId)->sectionId($sectionId)->typeId($typeId)->one();
        $actor = User::find()->id($actorId)->status('active')->one();
        foreach ($plan['instances'] ?? [] as $handle=>$instance) {
            $mappedField = $example?->getFieldLayout()->getFieldByHandle($handle);
            if (!$mappedField || NativeField::instanceId($example,$mappedField) !== $instance) {
                throw new RuntimeException('The mapped field instance changed. Review the layout and sync again.');
            }
        }
        if (!$example || !$actor || !self::mayCopyExample($example,$actor,$exampleId)
            || !$actor->can('editSite:'.$example->getSite()->uid)) {
            throw new RuntimeException('The example or the authorized posting user is unavailable.');
        }
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $nativeLanguage = strtolower(str_replace('_','-',$example->getSite()->language));
        if (!self::acceptsLanguage($language,$example->getSite(),Craft::$app->getSites()->getAllSites(false))) {
            throw new RuntimeException('The delivery language does not match the Craft site of this layout.');
        }
        self::requireWritableDesign($example);
        $url = $delivery['url'] ?? null;
        if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL)) { throw new RuntimeException('A native destination URL is required.'); }
        if (!self::siteOwnsUrl($siteId,$url,Craft::$app->getSites()->getAllSites(false))) {
            throw new RuntimeException('The destination URL does not identify the Craft site of this layout.');
        }
        $base = rtrim($example->getSite()->getBaseUrl(),'/').'/';
        $url = rtrim($url,'/');
        $slug = basename($url);
        if (!str_starts_with($url,$base) || !preg_match('/^[\pL\pN]+(?:[-_][\pL\pN]+)*$/uD',$slug)) {
            throw new RuntimeException('Invalid URL for the native site.');
        }
        $uri = substr($url,strlen($base));
        $attributes = ['slug'=>$slug,...self::authorAttributes([$actor->id]),'expiryDate'=>null,'postDate'=>null];
        $values = $plan['values'];
        foreach ($plan['omit_on_create'] as $handle) { $values[$handle] = null; }
        foreach ($values as $handle=>$value) {
            if (isset($matrix[$handle])) { continue; }
            if (str_starts_with($handle,'label:')) { continue; }
            if ($handle === 'title' && $example->getType()->hasTitleField && is_string($value) && trim($value) !== '') {
                $attributes['title'] = $value;
                continue;
            }
            $field = $example->getFieldLayout()->getFieldByHandle($handle);
            if ($field && NativeField::optionalRelation($example,$field) && $value === null) {
                $attributes['fieldValues'][$handle] = [];
                if (isset($plan['example']['fields'][$handle])) { $plan['example']['fields'][$handle]['value'] = []; }
                continue;
            }
            if ($value !== null && isset($plan['asset_volumes'][$handle])) {
                $id = NativeField::resolveImage($field,$plan['asset_volumes'][$handle],$value,$actor,$siteId);
                $attributes['fieldValues'][$handle] = $plan['asset_ids'][$handle] = [$id];
                if (isset($plan['example']['fields'][$handle])) { $plan['example']['fields'][$handle]['value'] = [$id]; }
                continue;
            }
            $type = NativeField::valueType($field);
            if ($field instanceof \verbb\hyper\fields\HyperField) {
                if (!HyperLink::available($example,$field) || ($value === null && (NativeField::layoutElement($example,$field)->required || $field->minLinks))
                    || ($value !== null && !in_array($handle,$plan['url_fields'] ?? [],true))) {
                    throw new RuntimeException('The mapped Hyper field changed or cannot be omitted.');
                }
                $attributes['fieldValues'][$handle] = $value === null ? [] : HyperLink::change($example,$field,'linkValue',$value);
                continue;
            }
            if ($type === 'rich_text' && isset($articleHashes[$handle])) {
                $attributes['fieldValues'][$handle] = $plan['example']['fields'][$handle]['value'] = $value;
                continue;
            }
            if ($type === 'rich_text' && $value === null && !NativeField::layoutElement($example,$field)->required) {
                $attributes['fieldValues'][$handle] = null;
                if (isset($plan['example']['fields'][$handle])) { $plan['example']['fields'][$handle]['value'] = null; }
                continue;
            }
            if ($type === 'rich_text' && isset($rich[$handle])) {
                $attributes['fieldValues'][$handle] = $value;
                continue;
            }
            $expected = in_array($handle,$plan['url_fields'] ?? [],true) ? 'url' : 'text';
            if (in_array($handle,$plan['email_fields'] ?? [],true)) { $expected = 'email'; }
            if (!$type || ($value !== null && $type !== $expected) || ($value === null && NativeField::layoutElement($example,$field)->required)) {
                throw new RuntimeException('A destination field changed or cannot be omitted.');
            }
            if ($value !== null && $type === 'email') {
                if (!NativeField::validEmail($value)) { throw new RuntimeException('Invalid address for the native Email field.'); }
                if (!$field instanceof \craft\fields\Link) { $plan['values'][$handle] = $value = StringHelper::idnToUtf8Email($value); }
            }
            if ($value !== null && $field instanceof \craft\fields\Link) {
                $value = self::linkAttributes($example,$handle,$type,$value);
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
            $owner = [$plan['origin'] ?? null,$delivery['site_id'],$delivery['client_id'],$delivery['domain_id'],$delivery['url_id'],$delivery['content_item_id']];
            if (is_file($path)) {
                $record = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
                if (isset($record['owner']) && $record['owner'] !== $owner) { throw new RuntimeException('This URL belongs to another source.'); }
                // Older records predate regional fallback and could only have used the native locale or its base.
                $previousLanguage = $record['language'] ?? $nativeLanguage;
                $aliases = [$nativeLanguage,explode('-',$nativeLanguage)[0]];
                if ($language !== $previousLanguage && (!in_array($language,$aliases,true) || !in_array($previousLanguage,$aliases,true))) {
                    throw new RuntimeException('The retained entry belongs to another delivery language.');
                }
                $existing = Entry::find()->uid($record['uid'])->siteId($siteId)->drafts(null)->status(null)->one();
                if ($record['identity'] !== $identity || isset($record['pending'])) {
                    if (!$existing || empty($record['committed']) || ($record['owner'] ?? null) !== $owner ||
                        $delivery['version_number'] <= $record['version'] || $record['identity'][3] === $identity[3] ||
                        (isset($record['pending']) && $record['pending']['identity'] !== $identity)) {
                        throw new RuntimeException('Another version owns this target or requires recovery.');
                    }
                    if (!self::writesToSingleSite($existing)) {
                        throw new RuntimeException('This entry is now shared across Craft sites. Review its site assignments before updating it.');
                    }
                    $live = !$existing->getIsDraft() && $existing->getIsCanonical() && $existing->getStatus() === Entry::STATUS_LIVE;
                    $state = $live ? 'publish' : 'draft';
                    $publish = PublicationPolicy::resolve($delivery,$state,$state) === 'publish';
                    if ($live && !$publish) { throw new RuntimeException('This delivery would withdraw a live entry.'); }
                    if (($live || $publish) && !$allowLiveUpdates) { throw new RuntimeException('This connection does not allow live entry updates.'); }
                    $route = Craft::$app->getElements()->getElementByUri($uri,$siteId,false);
                    if (($route && $route->uid !== $existing->uid) || ($live && !$route)) {
                        throw new RuntimeException('The native entry no longer owns this site URL.');
                    }
                    if ((!$live && !$existing->getIsUnpublishedDraft()) || $existing->uri !== $uri || $existing->typeId != $typeId
                        || $existing->sectionId != $sectionId || !self::canSaveDraft($existing,$actor)
                        || ($publish && !self::canPublish($existing,$actor))) {
                        throw new RuntimeException('The native update target or posting permission changed.');
                    }
                    $verifiedRich = [];
                    foreach ($articleHashes as $handle=>$hash) {
                        $current = hash('sha256',(string)self::fieldValue($existing,$handle,$plan));
                        $prior = $record['article_hashes'][$handle] ?? null;
                        if ($current !== $hash && $current !== $prior) {
                            throw new RuntimeException('The formatted article changed outside NOVA. Review the body before updating it.');
                        }
                    }
                    foreach ($rich as $parent=>$changes) {
                        $mapped = array_filter($changes,static fn ($value)=>$value !== null);
                        if (!$mapped) { unset($plan['values'][$parent]); continue; }
                        $current = (string)self::fieldValue($existing,$parent,$plan);
                        $next = $record['pending']['rich'][$parent] ?? RichText::replace($parent,$current,$mapped,$original[$parent],$record['rich_text'][$parent] ?? []);
                        $verifiedRich[$parent] = $plan['values'][$parent] = $next;
                    }
                    $plan['rich_verification'] = $verifiedRich;
                    self::bindFamily($path,$record,$delivery,$group,$owner,$url,$language,$example,$actor);
                    $existing = self::update($path,$record,$identity,$existing,$plan,$live,$publish);
                    foreach ($rich as $parent=>$changes) {
                        if (isset($verifiedRich[$parent])) {
                            $record['rich_text'][$parent] = RichText::checkpoint($parent,$verifiedRich[$parent],$changes,$original[$parent],$record['rich_text'][$parent] ?? []);
                        }
                    }
                    $record['verified_rich'] = $verifiedRich;
                    $record['article_hashes'] = $articleHashes + ($record['article_hashes'] ?? []);
                    unset($record['pending']);
                    $record['identity'] = $identity;
                    $record['version'] = $delivery['version_number'];
                    $record['published'] = $publish;
                    self::store($path,$record);
                    $updated = true;
                    return (string)$existing->id;
                }
                if ($existing) {
                    if (isset($record['version']) && $record['version'] !== $delivery['version_number']) { throw new RuntimeException('Delivery version changed.'); }
                    $updated = isset($record['published']);
                    $publish = $record['published'] ?? $publish;
                    $correctState = $publish ? !$existing->getIsDraft() && $existing->getIsCanonical() && $existing->getStatus() === Entry::STATUS_LIVE : $existing->getIsUnpublishedDraft();
                    if (!$correctState || $existing->uri !== $uri || $existing->typeId != $typeId
                        || $existing->sectionId != $sectionId || !self::canSaveDraft($existing,$actor)) { throw new RuntimeException('The retained draft requires review.'); }
                    self::bindFamily($path,$record,$delivery,$group,$owner,$url,$language,$example,$actor);
                    $verifiedRich = $record['verified_rich'] ?? [];
                    if (empty($record['committed'])) { self::store($path,$record + ['committed'=>true]); }
                    return (string)$existing->id;
                }
                if (!empty($record['committed'])) { throw new RuntimeException('The previously saved native draft was removed.'); }
            } else {
                $record = ['uid'=>StringHelper::UUID(),'identity'=>$identity,'version'=>$delivery['version_number'],'owner'=>$owner];
            }
            foreach ($liveDesignFields as $handle=>$saved) {
                $field = $example->getFieldLayout()->getFieldByHandle($handle);
                if (!$field || $field::class !== $saved['type'] || !in_array($field::class,NativeField::RICH_TEXT_TYPES,true) || $field->uid !== $saved['uid']
                    || NativeField::instanceId($example,$field) !== $saved['instance']
                    || ($example->getFieldValue($handle)?->getRawContent() !== $saved['value']
                        && self::captureHtml($example,$field) !== $saved['value'])) {
                    throw new RuntimeException('The formatted example changed. Review its fields and sync again.');
                }
            }
            $elements = Craft::$app->getElements();
            $labels = array_filter(array_diff_key($values,$matrix),static fn ($handle)=>str_starts_with($handle,'label:'),ARRAY_FILTER_USE_KEY);
            foreach ($labels as $handle=>$value) {
                $parent = substr($handle,6);
                $attributes['fieldValues'][$parent] = self::withLabel($example,$parent,$value,$attributes['fieldValues'] ?? []);
            }
            if ($elements->getElementByUri($uri,$siteId,false) || Entry::find()->siteId($siteId)->uri($uri)->status(null)->drafts(null)->exists()) {
                if (is_file($path)) { throw new RuntimeException('The destination URL is already in use.'); }
                throw new DestinationOccupied('The destination URL is already in use.');
            }
            foreach ($rich as $parent=>$changes) {
                $record['rich_text'][$parent] = RichText::checkpoint($parent,$verifiedRich[$parent],$changes,$original[$parent]);
            }
            $record['verified_rich'] = $verifiedRich;
            if ($articleHashes || $initialArticleHashes) { $record['article_hashes'] = $articleHashes + $initialArticleHashes; }
            self::bindFamily($path,$record,$delivery,$group,$owner,$url,$language,$example,$actor);
            self::store($path,$record);
            $matrixFields = array_filter($plan['example']['fields'] ?? [],static fn ($field)=>$field['type'] === \craft\fields\Matrix::class);
            $draft = Craft::$app->getDb()->transaction(function () use ($elements,$example,$attributes,$record,$uri,$actor,$captured,$publish,$url,$matrixFields,$plan,$labels) {
                if ($captured) {
                    $draft = $example;
                    Craft::configure($draft,$attributes+['uid'=>$record['uid']]);
                    if ($matrixFields && !empty($plan['example']['matrixSources'])) {
                        $draft->setFieldValues(self::restoreFields($draft,$matrixFields,$plan['example']['matrixSources']));
                    }
                    if (!Craft::$app->getDrafts()->saveElementAsDraft($draft,$actor->id)) {
                        throw self::saveError($draft,'Craft could not save the captured design as a draft.');
                    }
                } else {
                    if (!method_exists($example, 'canDuplicateAsDraft')) {
                        // Older duplicateElement() takes a tracking flag and needs explicit unpublished draft metadata.
                        $name = Craft::t('app','First draft');
                        $attributes['draftId'] = Craft::$app->getDrafts()->insertDraftRow($name,null,$actor->id);
                        $attributes['behaviors']['draft'] = ['class'=>\craft\behaviors\DraftBehavior::class,
                            'creatorId'=>$actor->id,'draftName'=>$name,'markAsSaved'=>true];
                    }
                    $draft = $elements->duplicateElement($example,$attributes+['uid'=>$record['uid']],false,true);
                    if (version_compare(Craft::$app->getVersion(),'4.0','>=') && version_compare(Craft::$app->getVersion(),'5.0','<')) {
                        // Craft 4 shares Matrix ownership when duplicating into a draft. NOVA creates a new independent entry.
                        foreach (Plugin::layoutFields($example->getFieldLayout()) as $field) {
                            if ($field instanceof \craft\fields\Matrix) {
                                Craft::$app->getMatrix()->duplicateBlocks($field,$example,$draft,force:true);
                            }
                        }
                    }
                }
                if (!$draft->getIsUnpublishedDraft() || $draft->uri !== $uri || $draft->uid !== $record['uid'] || !self::canSaveDraft($draft,$actor)) {
                    throw new RuntimeException('Craft could not create the requested unpublished entry at the exact URI.');
                }
                if ($publish) {
                    if (!self::canPublish($draft,$actor)) {
                        throw new RuntimeException('The posting user cannot publish entries in this section.');
                    }
                    $draft->setScenario(Entry::SCENARIO_LIVE);
                    $draft->enabled = true;
                    $draft->setEnabledForSite(true);
                    $draft->postDate = self::now();
                    if (!$draft->validate()) { throw self::saveError($draft,'Craft validation failed for the live entry.'); }
                    $published = Craft::$app->getDrafts()->applyDraft($draft);
                    $draft = Entry::find()->id($published->id)->siteId($example->siteId)->one();
                    if (!$draft || !$draft->getIsCanonical() || $draft->getStatus() !== Entry::STATUS_LIVE) {
                        throw new RuntimeException('The published entry did not become live.');
                    }
                    if ($draft->uid !== $record['uid']) { throw new RuntimeException('Craft changed the published entry identity.'); }
                    if (rtrim((string)$draft->getUrl(),'/') !== $url) {
                        throw new RuntimeException('Craft could not publish the entry at the requested URL.');
                    }
                }
                $structured = $matrixFields + array_filter($plan['example']['fields'] ?? [],static fn ($field)=>
                    in_array($field['type'],[...NativeField::RELATION_TYPES,...self::OPTION_FIELDS,...NativeField::RICH_TEXT_TYPES],true));
                if ($structured) {
                    $saved = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts(null)->status(null)->one();
                    $stored = !$saved ? [] : (!empty($plan['example']['nativeDuplicate'])
                        ? self::captureRichFields($saved) : self::captureFields($saved));
                    foreach ($structured as $handle=>$field) {
                        if (json_encode(TemplateSync::canonical($stored[$handle] ?? null),JSON_THROW_ON_ERROR)
                            !== json_encode(TemplateSync::canonical($field),JSON_THROW_ON_ERROR)) {
                            throw new RuntimeException('Craft did not retain the synchronized field content.');
                        }
                    }
                }
                if ($labels) {
                    $saved = Entry::find()->id($draft->id)->siteId($draft->siteId)->drafts(null)->status(null)->one();
                    foreach ($labels as $handle=>$value) {
                        if (self::fieldValue($saved,$handle,$plan) !== ($value ?? '')) { throw new RuntimeException('Craft did not retain the link text.'); }
                    }
                }
                return $draft;
            });
            self::store($path,$record + ['committed'=>true]);
            return (string)$draft->id;
        } finally { $user->setIdentity($previous); flock($lock,LOCK_UN); fclose($lock); }
    }

    private static function update(string $path,array &$record,array $identity,Entry $entry,array $plan,bool $live,bool $publish): Entry
    {
        $values = $plan['values'];
        $current = self::mappedValues($entry,$plan);
        $changed = $current !== $values || $live !== $publish;
        if ($changed) {
            $digest = hash('sha256',json_encode([$current,$live],JSON_THROW_ON_ERROR));
            if (isset($record['pending']) && $record['pending']['before'] !== $digest) {
                throw new RuntimeException('The mapped fields changed during update recovery.');
            }
            $blockEdits = [];
            foreach ($values as $handle=>$value) {
                if (str_starts_with($handle,'label:')) { continue; }
                if (str_starts_with($handle,'matrix:')) {
                    if ($current[$handle] === $value) { continue; }
                    [$source,$child] = array_slice(explode(':',$handle),-2);
                    $block = $blockEdits[$source] ??= MatrixTargets::block($entry,$handle,$plan);
                    if (!$block->canSave(Craft::$app->getUser()->getIdentity())) { throw new RuntimeException('The posting user cannot edit this Matrix block.'); }
                    if ($child === 'title') { $block->title = $value; }
                    else {
                        if ($block->getFieldLayout()->getFieldByHandle($child) instanceof \craft\fields\Link) {
                            $link = $block->getFieldValue($child);
                            if ($link && $link->getValue() && $link->getType() !== 'url') {
                                throw new RuntimeException('The mapped Matrix link now uses another destination type.');
                            }
                            $value = self::linkAttributes($block,$child,'url',$value);
                        }
                        $block->setFieldValue($child,$value);
                    }
                    continue;
                }
                if ($handle === 'title') { $entry->title = $value; continue; }
                if (isset($plan['asset_ids'][$handle])) {
                    $entry->setFieldValue($handle,$plan['asset_ids'][$handle]);
                    continue;
                }
                $field = $entry->getFieldLayout()->getFieldByHandle($handle);
                if ($field instanceof \verbb\hyper\fields\HyperField) {
                    $value = HyperLink::change($entry,$field,'linkValue',$value);
                } elseif ($field instanceof \craft\fields\Link) {
                    $type = in_array($handle,$plan['email_fields'] ?? [],true) ? 'email' : 'url';
                    $value = self::linkAttributes($entry,$handle,$type,$value);
                }
                $entry->setFieldValue($handle,$value);
            }
            foreach ($values as $handle=>$value) {
                if (!str_starts_with($handle,'label:')) { continue; }
                $parent = substr($handle,6);
                if (str_starts_with($parent,'matrix:')) {
                    [$source,$child] = array_slice(explode(':',$parent),-2);
                    $block = $blockEdits[$source] ??= MatrixTargets::block($entry,$parent,$plan);
                    if (!$block->canSave(Craft::$app->getUser()->getIdentity())) { throw new RuntimeException('The posting user cannot edit this Matrix block.'); }
                    $block->setFieldValue($child,self::withLabel($block,$child,$value));
                    continue;
                }
                $entry->setFieldValue($parent,self::withLabel($entry,$parent,$value));
            }
            if ($publish) {
                $entry->setScenario(Entry::SCENARIO_LIVE);
                if (!$live) {
                    $entry->enabled = true;
                    $entry->setEnabledForSite(true);
                    $entry->postDate = self::now();
                }
            }
            if (!$entry->validate()) { throw self::saveError($entry,'Craft validation failed for the updated entry.'); }
            $record['pending'] = ['identity'=>$identity,'before'=>$digest,'rich'=>$plan['rich_verification'] ?? []];
            self::store($path,$record);
            return Craft::$app->getDb()->transaction(static function () use ($entry,$publish,$live,$plan,$blockEdits) {
                $uri = $entry->uri;
                foreach ($blockEdits as $block) {
                    if (!Craft::$app->getElements()->saveElement($block)) { throw self::saveError($block,'Craft could not save the Matrix block.'); }
                }
                if (!Craft::$app->getElements()->saveElement($entry)) { throw self::saveError($entry,'Craft could not save the updated entry.'); }
                if ($publish && !$live) { Craft::$app->getDrafts()->applyDraft($entry); }
                return self::verifyUpdate($entry,$uri,$plan,$publish);
            });
        }
        return self::verifyUpdate($entry,$entry->uri,$plan,$publish);
    }

    private static function verifyUpdate(Entry $entry,string $uri,array $plan,bool $publish): Entry
    {
        $saved = Entry::find()->uid($entry->uid)->siteId($entry->siteId)->drafts(null)->status(null)->one();
        if (!$saved || $saved->uri !== $uri || self::mappedValues($saved,$plan) !== $plan['values']
            || ($publish ? !$saved->getIsCanonical() || $saved->getStatus() !== Entry::STATUS_LIVE : !$saved->getIsUnpublishedDraft())) {
            throw new RuntimeException('Cannot verify updated Craft fields, status and URL.');
        }
        return $saved;
    }

    private static function withLabel(Entry $entry,string $parent,?string $value,array $pending = []): ?array
    {
        $field = $entry->getFieldLayout()->getFieldByHandle($parent);
        if ($field instanceof \verbb\hyper\fields\HyperField) {
            return HyperLink::change($entry,$field,'linkText',$value,$pending);
        }
        if (!$field instanceof \craft\fields\Link || !$field->showLabelField) { throw new RuntimeException('The Craft link no longer supports custom text.'); }
        $settings = array_key_exists($parent,$pending) ? $pending[$parent] : $entry->getFieldValue($parent)?->serialize();
        return NativeField::labelAttributes($field,$settings,$value,$entry);
    }

    private static function linkAttributes(Entry $entry,string $handle,string $type,string $value): array
    {
        $settings = $entry->getFieldValue($handle)?->serialize() ?? [];
        if ($type === 'url') { return NativeField::urlAttributes($entry->getFieldLayout()->getFieldByHandle($handle),$settings,$value); }
        if ($type === 'email') {
            $raw = $settings['value'] ?? '';
            $recipient = strtr($value,['%'=>'%25','?'=>'%3F','#'=>'%23','"'=>'%22',' '=>'%20']);
            $value = 'mailto:'.$recipient.substr($raw,strcspn($raw,'?#'));
            if (strlen($value) > $entry->getFieldLayout()->getFieldByHandle($handle)->maxLength) {
                throw new RuntimeException('Email destination exceeds the Link field length.');
            }
        }
        return ['type'=>$type,'value'=>$value] + $settings;
    }

    public static function mappedValues(Entry $entry,array $plan): array
    {
        $values = [];
        foreach ($plan['values'] as $handle=>$value) {
            $native = self::fieldValue($entry,$handle,$plan);
            if (isset($plan['asset_volumes'][$handle])) {
                $assets = $native instanceof \craft\elements\db\AssetQuery ? (clone $native)->all() : [];
                $native = count($assets) === 1 && $assets[0]->getVolume()->uid === $plan['asset_volumes'][$handle] ? NativeField::imageUrl($assets[0],$entry->siteId) : null;
            } elseif (in_array($handle,$plan['url_fields'] ?? [],true)) {
                $native = $native instanceof \verbb\hyper\models\LinkCollection ? $native->first()?->linkValue
                    : ($native instanceof \craft\fields\data\LinkData && $native->getType() === 'url' ? $native->getValue() : null);
            } elseif ($native instanceof \craft\fields\data\LinkData && in_array($handle,$plan['email_fields'] ?? [],true)) {
                $href = $native->getValue();
                $native = $native->getType() === 'email' && strncasecmp($href,'mailto:',7) === 0
                    ? rawurldecode(substr($href,7,strcspn(substr($href,7),'?#'))) : null;
            } elseif (in_array($handle,$plan['email_fields'] ?? [],true) && is_string($native)
                && StringHelper::idnToUtf8Email($value) === $native) {
                $native = $value;
            }
            $values[$handle] = $native;
        }
        return $values;
    }

    public static function fieldValue(Entry $entry,string $handle,array $plan): mixed
    {
        if (str_starts_with($handle,'label:')) {
            $link = self::fieldValue($entry,substr($handle,6),$plan);
            if ($link instanceof \verbb\hyper\models\LinkCollection) { return $link->first()?->linkText ?? ''; }
            return $link instanceof \craft\fields\data\LinkData ? ($link->getLabel(true) ?? '') : '';
        }
        if (str_starts_with($handle,'matrix:')) {
            $entry = MatrixTargets::block($entry,$handle,$plan);
            $handle = substr($handle,strrpos($handle,':')+1);
        }
        if ($handle === 'title') { return $entry->title; }
        $value = $entry->getFieldValue($handle);
        return ($value instanceof \craft\ckeditor\data\FieldData || $value instanceof \craft\htmlfield\HtmlFieldData) ? $value->getRawContent() : $value;
    }
}
