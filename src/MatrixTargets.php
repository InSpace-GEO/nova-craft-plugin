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

    public static function fields(array $capture): array
    {
        $fields = [];
        foreach ($capture['matrixSources'] ?? [] as $parent=>$sources) {
            foreach ($sources as $i=>$source) {
                $block = $capture['fields'][$parent]['value'][$i];
                if (!$block['enabled']) { continue; }
                $type = Craft::$app->getEntries()->getEntryType($block['typeUid']);
                if (!$type) { continue; }
                $prefix = "matrix:$parent:$source:";
                $name = $parent.' · '.($i+1).' · ';
                if ($type->hasTitleField) {
                    $fields[$prefix.'title'] = ['label'=>$name.'Title','sample'=>$block['title'],'optional'=>false];
                }
                foreach ($block['fields'] as $child=>$saved) {
                    $field = $type->getFieldLayout()->getFieldByHandle($child);
                    if ($saved['type'] === PlainText::class && $field instanceof PlainText && $field->layoutElement->uid === $saved['instance']) {
                        $fields[$prefix.$child] = ['label'=>$name.$field->name,'sample'=>$saved['value'],'optional'=>!$field->layoutElement->required];
                    }
                }
            }
        }
        return $fields;
    }

    public static function applyToExample(array &$plan): array
    {
        $changes = $plan['values'] + array_fill_keys($plan['omit_on_create'],null);
        $matrix = array_filter($changes,static fn ($key)=>str_starts_with($key,'matrix:'),ARRAY_FILTER_USE_KEY);
        if (!$matrix) { return []; }
        $allowed = self::fields($plan['example'] ?? []);
        foreach ($matrix as $handle=>$value) {
            if (!isset($allowed[$handle]) || ($value === null && !$allowed[$handle]['optional']) || ($value !== null && !is_string($value))) {
                throw new RuntimeException('The synchronized Matrix field changed or cannot be omitted.');
            }
            [, $parent,$source,$child] = explode(':',$handle);
            $index = array_search($source,$plan['example']['matrixSources'][$parent],true);
            $block = &$plan['example']['fields'][$parent]['value'][$index];
            if ($child === 'title') {
                if (trim((string)$value) === '') { throw new RuntimeException('A Matrix entry title is required.'); }
                $block['title'] = $value;
            } else { $block['fields'][$child]['value'] = $value; }
            unset($block);
        }
        return array_fill_keys(array_keys($matrix),true);
    }

    public static function block(Entry $owner,string $handle,array $plan): Entry
    {
        [, $parent,$source,$child] = explode(':',$handle);
        $field = $owner->getFieldLayout()->getFieldByHandle($parent);
        $index = array_search($source,$plan['example']['matrixSources'][$parent] ?? [],true);
        $expected = $index === false ? null : $plan['example']['fields'][$parent]['value'][$index];
        $block = $expected && $field instanceof Matrix ? Entry::find()->uid(self::uid($owner->uid,$source))
            ->owner($owner)->fieldId($field->id)->siteId($owner->siteId)->status(null)->one() : null;
        if (!$block || !$block->enabled || !$block->getEnabledForSite() || $block->primaryOwnerId != $owner->id || $block->getType()->uid !== $expected['typeUid']) {
            throw new RuntimeException('The mapped Matrix block was removed, disabled or changed. Review the destination entry.');
        }
        return $block;
    }
}
