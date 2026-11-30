<?php
namespace InSpace\NovaCraft;

use craft\elements\Entry;
use craft\fields\Link;
use craft\fields\PlainText;

final class NativeField
{
    public static function sectionSeoSources(\craft\elements\Entry $entry): array
    {
        if (!\Craft::$app->getPlugins()->isPluginEnabled('seomatic')) { return []; }
        $bundle = \nystudio107\seomatic\Seomatic::$plugin->metaBundles->getContentMetaBundleForElement($entry);
        $sources = [];
        foreach (['seoTitle'=>'SEO title','seoDescription'=>'meta description'] as $property=>$label) {
            $expression = $bundle->metaGlobalVars->$property ?? null;
            // Describe only direct field expressions and ordered Twig fallback chains.
            $reference = 'entry\.[a-zA-Z_][a-zA-Z0-9_]*';
            if (!is_string($expression) || !preg_match('/^\s*\{\{\s*('.$reference.'(?:\s*\?:\s*'.$reference.')*)\s*\}\}\s*$/D',$expression,$matches)) { continue; }
            $fields = [];
            $handles = [];
            foreach (preg_split('/\s*\?:\s*/',$matches[1]) as $referenceName) {
                $handle = substr($referenceName,6);
                $name = $handle === 'title' ? 'Entry title' : $entry->getFieldLayout()->getFieldByHandle($handle)?->name;
                if ($name === null) { continue 2; }
                $fields[] = $name.' ('.$handle.')';
                $handles[] = $handle;
            }
            $sources[] = ['property'=>$label,'fields'=>$fields,'handles'=>$handles];
        }
        return $sources;
    }

    public static function initialSeoMappings(array $suggested,array $sections,array $overrides): array
    {
        foreach (['SEO title'=>'title','meta description'=>'meta_description'] as $property=>$purpose) {
            $overridden = in_array($property,array_column($overrides,'property'),true);
            $fields = array_column($sections,'handles','property')[$property] ?? null;
            if (!$overridden && $fields === null) { continue; }
            foreach ($suggested as $handle=>$role) {
                if ($role === $purpose && ($overridden || $handle !== $fields[0])) { unset($suggested[$handle]); }
            }
        }
        return $suggested;
    }

    public static function customSeoSources(\craft\elements\Entry $entry): array
    {
        $sources = [];
        foreach (Plugin::layoutFields($entry->getFieldLayout()) as $field) {
            if (!$field instanceof \nystudio107\seomatic\fields\SeoSettings) { continue; }
            $bundle = $entry->getFieldValue($field->handle);
            foreach (['seoTitle'=>'SEO title','seoDescription'=>'meta description'] as $property=>$label) {
                if (($bundle->metaBundleSettings->{$property.'Source'} ?? null) === 'fromCustom'
                    && is_string($bundle->metaGlobalVars->$property ?? null) && trim($bundle->metaGlobalVars->$property) !== '') {
                    $sources[] = ['field'=>$field->name,'property'=>$label];
                }
            }
        }
        return $sources;
    }

    public const RICH_TEXT_TYPES = [\craft\ckeditor\Field::class, \craft\redactor\Field::class];

    public const RELATION_TYPES = [\craft\fields\Entries::class,\craft\fields\Categories::class,\craft\fields\Assets::class];

    public static function isRelation(?\craft\base\FieldInterface $field): bool
    {
        return $field && in_array($field::class,self::RELATION_TYPES,true);
    }

    public static function canView(\craft\base\ElementInterface $element, \craft\elements\User $actor): bool
    {
        if (method_exists($element,'canView')) { return $element->canView($actor); }
        if ($element instanceof Entry) { return DraftWriter::canSaveDraft($element,$actor); }
        if ($element instanceof \craft\elements\Category) { return $actor->can('editCategories:'.$element->getGroup()->uid); }
        if ($element instanceof \craft\elements\Asset) {
            $uid = $element->getVolume()->uid;
            return $actor->can("viewVolume:$uid") && ($actor->id == $element->uploaderId || $actor->can("viewPeerFilesInVolume:$uid"));
        }
        return false;
    }

    public static function imageVolume(?\craft\base\FieldInterface $field): ?string
    {
        if (!$field instanceof \craft\fields\Assets || $field->maxRelations !== 1 || !method_exists($field,'getSelectionCondition') || ($field->restrictLocation ?? false)
            || ($field->restrictFiles && $field->allowedKinds && !in_array('image',$field->allowedKinds,true))
            || !is_array($field->sources) || count($field->sources) !== 1) { return null; }
        $source = array_values($field->sources)[0];
        return is_string($source) && str_starts_with($source,'volume:') ? substr($source,7) : null;
    }

    public static function imageUrl(\craft\elements\Asset $asset,int $siteId): ?string
    {
        $url = $asset->getUrl();
        if (!$url) { return null; }
        $base = \Craft::$app->getSites()->getSiteById($siteId)->getBaseUrl();
        return (string)\GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($base),new \GuzzleHttp\Psr7\Uri($url));
    }

    public static function resolveImage(?\craft\base\FieldInterface $field,string $volumeUid,string $url,\craft\elements\User $actor,int $siteId): int
    {
        $volume = \Craft::$app->getVolumes()->getVolumeByUid($volumeUid);
        if (!$volume || self::imageVolume($field) !== $volumeUid || !self::validUrl($url) || !$actor->can("viewAssets:$volumeUid")) {
            throw new \RuntimeException('Check the image URL, synchronized volume and posting user permissions.');
        }
        $file = rawurldecode(basename(parse_url($url,PHP_URL_PATH) ?? ''));
        if ($file !== '' && basename($file) === $file) {
            $targetSite = $field->targetSiteId ? \Craft::$app->getSites()->getSiteByUid($field->targetSiteId) : null;
            if ($field->targetSiteId && !$targetSite) { throw new \RuntimeException('The image field target site changed.'); }
            $candidates = \craft\elements\Asset::find()->volumeId($volume->id)->siteId($targetSite?->id ?? $siteId)
                ->filename(\craft\helpers\Db::escapeParam($file))->kind('image');
            $user = \Craft::$app->getUser();
            $previous = $user->getIdentity();
            try {
                $user->setIdentity($actor);
                $selectable = \craft\elements\Asset::find()->siteId($targetSite?->id ?? $siteId);
                \Craft::configure($selectable,$field->getInputSelectionCriteria());
                $field->getSelectionCondition()?->modifyQuery($selectable);
                $found = null;
                foreach ($candidates->all() as $asset) {
                    if (self::imageUrl($asset,$siteId) !== $url || !$asset->canView($actor)) { continue; }
                    if (!(clone $selectable)->andWhere(['elements.id'=>$asset->id,'elements_sites.siteId'=>$asset->siteId])->exists()) { continue; }
                    if ($found !== null) { throw new \RuntimeException('The image URL identifies more than one Craft asset.'); }
                    $found = (int)$asset->id;
                }
                if ($found !== null) { return $found; }
            } finally { $user->setIdentity($previous); }
        }
        throw new \RuntimeException('Choose an existing image URL from the selected Craft volume.');
    }

    public static function layoutElement(Entry $entry, \craft\base\FieldInterface $field)
    {
        if (version_compare(\Craft::$app->getVersion(), '5.0', '>=')) {
            return $field->layoutElement;
        }
        foreach ($entry->getFieldLayout()->getCustomFieldElements() as $element) {
            if ($element->getFieldUid() === $field->uid) {
                return $element;
            }
        }
        throw new \RuntimeException('The mapped field is missing from the entry layout.');
    }

    public static function instanceId(Entry $entry, \craft\base\FieldInterface $field): string
    {
        $element = self::layoutElement($entry, $field);
        // Craft 3 layouts use the field UID for a custom field that occurs once.
        if (version_compare(\Craft::$app->getVersion(), '4.0', '<')) {
            return $element->uid ?? $field->uid;
        }
        return $element->uid;
    }

    public static function optionalRelation(Entry $entry, \craft\base\FieldInterface $field): bool
    {
        return self::isRelation($field) && !self::layoutElement($entry,$field)->required && !$field->minRelations;
    }

    public static function valueType(?\craft\base\FieldInterface $field): ?string
    {
        if ($field && in_array($field::class,self::RICH_TEXT_TYPES,true)) { return 'rich_text'; }
        if ($field instanceof Link && isset($field->getLinkTypes()['url'])) { return 'url'; }
        if ($field instanceof Link && array_keys($field->getLinkTypes()) === ['email']) { return 'email'; }
        if ($field instanceof \craft\fields\Email) { return 'email'; }
        return $field instanceof PlainText ? 'text' : null;
    }

    public static function characterLimit(?\craft\base\FieldInterface $field): ?int
    {
        // Craft gives byte limits precedence. Posting-service limits are measured in characters.
        if (!$field instanceof PlainText || ($field->byteLimit ?? null) !== null) { return null; }
        $limit = $field->charLimit;
        return $limit !== null && $limit > 0 && $limit <= 100000 ? $limit : null;
    }

    public static function validUrl(string $value): bool
    {
        $parts = parse_url($value);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['https','http'],true)
            && !isset($parts['user']) && !isset($parts['pass'])
            && !preg_match('~[\x00-\x20\x7f{}<>"\x5c]|%(?![0-9a-f]{2})~i',$value)
            && filter_var($value,FILTER_VALIDATE_URL) !== false;
    }

    public static function urlAttributes(Link $field,array $settings,string $value): array
    {
        if (!self::validUrl($value) || strlen($value) > $field->maxLength) {
            throw new \RuntimeException('Invalid URL for the native Link field.');
        }
        return ['type'=>'url','value'=>$value] + $settings;
    }

    public static function validEmail(string $value): bool
    {
        return strlen($value) <= 254 && filter_var($value,FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n]/',$value);
    }

    public static function labelAttributes(Link $field,?array $settings,?string $value,?\craft\elements\Entry $entry): ?array
    {
        if (!$settings && $value !== null && $value !== '') { throw new \RuntimeException('A custom label needs a populated link destination.'); }
        if (!$settings) { return null; }
        $settings = ['label'=>$value === '' ? null : $value]+$settings;
        if (($field->normalizeValue($settings,$entry)?->serialize()['label'] ?? '') !== ($value ?? '')) {
            throw new \RuntimeException('Craft cannot retain the supplied custom link text.');
        }
        return $settings;
    }
}
