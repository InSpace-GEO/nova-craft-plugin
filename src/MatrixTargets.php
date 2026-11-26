<?php
namespace InSpace\NovaCraft;

use Craft;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\fields\PlainText;
use RuntimeException;

final class MatrixTargets
{
    /** UUIDv5, scoped to the new owner so reordering equal-type blocks cannot redirect a write. */
    public static function uid(string $owner,string $source): string
    {
        $bytes = sha1(hex2bin(str_replace('-','',$owner)).$source,true);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 80);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex(substr($bytes,0,16)),4));
    }

    public static function fields(array $capture,string $path = 'matrix:',string $label = '',?\craft\models\FieldLayout $layout = null): array
    {
        $fields = [];
        foreach ($capture['matrixSources'] ?? [] as $parent=>$sources) {
            if ($parent === '@children') { continue; }
            $parentName = $layout?->getFieldByHandle($parent)?->name ?? $parent;
            foreach ($sources as $i=>$source) {
                $block = $capture['fields'][$parent]['value'][$i];
                if (!$block['enabled']) { continue; }
                $type = Craft::$app->getEntries()->getEntryType($block['typeUid']);
                if (!$type) { continue; }
                $prefix = $path.$parent.':'.$source.':';
                $name = $label.$parentName.' · '.($i+1).' · ';
                if ($type->hasTitleField) {
                    $fields[$prefix.'title'] = ['label'=>$name.'Title','sample'=>$block['title'],'optional'=>false];
                }
                $nested = $capture['matrixSources']['@children'][$source] ?? [];
                if ($nested) { $fields += self::fields(['matrixSources'=>$nested,'fields'=>$block['fields']],$prefix,$name,$type->getFieldLayout()); }
                foreach ($block['fields'] as $child=>$saved) {
                    $field = $type->getFieldLayout()->getFieldByHandle($child);
                    if ($field && in_array($saved['type'],[PlainText::class,\craft\fields\Email::class,\craft\fields\Link::class],true)
                        && $field::class === $saved['type'] && $field->uid === $saved['uid'] && $field->layoutElement->uid === $saved['instance']) {
                        $typeName = NativeField::valueType($field);
                        $sample = $saved['value'];
                        if ($field instanceof \craft\fields\Link) {
                            $link = $field->normalizeValue($sample,null);
                            if ($field->showLabelField) {
                                $fields['label:'.$prefix.$child] = ['label'=>$name.$field->name.' · Link text','optional'=>true,
                                    'sample'=>$link?->getUrl() ? ['url'=>$link->getUrl(),'text'=>$link->getLabel() ?: $link->getUrl()] : null];
                            }
                            if ($typeName !== 'url' || ($sample && ($sample['type'] ?? null) !== 'url')) { continue; }
                            $sample = $link?->getUrl();
                        }
                        $fields[$prefix.$child] = ['label'=>$name.$field->name,'sample'=>$sample,
                            'type'=>$typeName,'optional'=>!$field->layoutElement->required,'characterLimit'=>NativeField::characterLimit($field)];
                    }
                }
            }
        }
        return $fields;
    }

    public static function applyToExample(array &$plan): array
    {
        $changes = $plan['values'] + array_fill_keys($plan['omit_on_create'],null);
        $matrix = array_filter($changes,static fn ($key)=>str_starts_with($key,'matrix:'),ARRAY_FILTER_USE_KEY)
            + array_filter($changes,static fn ($key)=>str_starts_with($key,'label:matrix:'),ARRAY_FILTER_USE_KEY);
        if (!$matrix) { return []; }
        $allowed = self::fields($plan['example'] ?? []);
        foreach ($matrix as $handle=>$value) {
            if (!isset($allowed[$handle]) || ($value === null && !$allowed[$handle]['optional']) || ($value !== null && !is_string($value))) {
                throw new RuntimeException('The synchronized Matrix field changed or cannot be omitted.');
            }
            $suppliedType = in_array($handle,$plan['email_fields'] ?? [],true) ? 'email' : 'text';
            if (in_array($handle,$plan['url_fields'] ?? [],true)) { $suppliedType = 'url'; }
            if ($value !== null && ($allowed[$handle]['type'] ?? 'text') !== $suppliedType) {
                throw new RuntimeException('The synchronized Matrix field type changed. Review the layout and sync again.');
            }
            $child = substr($handle,strrpos($handle,':')+1);
            $fields = &$plan['example']['fields'];
            $isLabel = str_starts_with($handle,'label:');
            foreach (self::path($plan['example'],$isLabel ? substr($handle,6) : $handle) as [$parent,$source,$index]) {
                $block = &$fields[$parent]['value'][$index];
                $fields = &$block['fields'];
            }
            if ($child === 'title') {
                if (trim((string)$value) === '') { throw new RuntimeException('A Matrix entry title is required.'); }
                $block['title'] = $value;
            } else {
                if ($isLabel) {
                    $field = Craft::$app->getEntries()->getEntryType($block['typeUid'])->getFieldLayout()->getFieldByHandle($child);
                    $value = NativeField::labelAttributes($field,$block['fields'][$child]['value'],$value,null);
                } elseif ($value !== null && $suppliedType === 'url') {
                    $field = Craft::$app->getEntries()->getEntryType($block['typeUid'])->getFieldLayout()->getFieldByHandle($child);
                    $value = NativeField::urlAttributes($field,$block['fields'][$child]['value'] ?? [],$value);
                }
                $block['fields'][$child]['value'] = $value;
            }
            unset($block,$fields);
        }
        return array_fill_keys(array_keys($matrix),true);
    }

    private static function path(array $capture,string $handle): array
    {
        $parts = array_slice(explode(':',$handle),1,-1);
        if (!$parts || count($parts)%2) { throw new RuntimeException('Invalid Matrix destination.'); }
        $sources = $capture['matrixSources'] ?? [];
        $fields = $capture['fields'];
        $path = [];
        foreach (array_chunk($parts,2) as [$parent,$source]) {
            $index = array_search($source,$sources[$parent] ?? [],true);
            if ($index === false) { throw new RuntimeException('The Matrix destination is missing from the synchronized design.'); }
            $expected = $fields[$parent]['value'][$index];
            $path[] = [$parent,$source,$index,$expected['typeUid']];
            $fields = $expected['fields'];
            $sources = $sources['@children'][$source] ?? [];
        }
        return $path;
    }

    public static function block(Entry $owner,string $handle,array $plan): Entry
    {
        foreach (self::path($plan['example'],$handle) as [$parent,$source,,$typeUid]) {
            $field = $owner->getFieldLayout()->getFieldByHandle($parent);
            $block = $field instanceof Matrix ? Entry::find()->uid(self::uid($owner->uid,$source))
                ->owner($owner)->fieldId($field->id)->siteId($owner->siteId)->status(null)->one() : null;
            if (!$block || !$block->enabled || !$block->getEnabledForSite() || $block->primaryOwnerId != $owner->id || $block->getType()->uid !== $typeUid) {
                throw new RuntimeException('The mapped Matrix block was removed, disabled or changed. Review the destination entry.');
            }
            $owner = $block;
        }
        return $owner;
    }
}
