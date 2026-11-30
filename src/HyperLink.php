<?php
namespace InSpace\NovaCraft;

use craft\elements\Entry;
use RuntimeException;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Url;

final class HyperLink
{
    public static function available(Entry $entry, HyperField $field): bool
    {
        $links = $entry->getFieldValue($field->handle);
        $link = $links?->first();
        return !$field->multipleLinks && $links !== null && count($links->getLinks()) === 1
            && $link instanceof Url && !$link->urlSuffix;
    }

    public static function change(Entry $entry, HyperField $field, string $property, ?string $value, array $pending = []): ?array
    {
        if (!self::available($entry,$field)) { throw new RuntimeException('Choose a populated single Hyper URL without a URL suffix.'); }
        $links = array_key_exists($field->handle,$pending) ? $pending[$field->handle]
            : $field->serializeValue($entry->getFieldValue($field->handle),$entry);
        if (!$links && $value === null) { return null; }
        if (!isset($links[0]) || ($property === 'linkValue' && !NativeField::validUrl($value ?? ''))) {
            throw new RuntimeException('The Hyper URL or its destination changed.');
        }
        $links[0][$property] = $value;
        return $links;
    }
}
