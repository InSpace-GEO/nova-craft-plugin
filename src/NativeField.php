<?php
namespace InSpace\NovaCraft;

use craft\fields\Link;
use craft\fields\PlainText;

final class NativeField
{
    public const RELATION_TYPES = [\craft\fields\Entries::class,\craft\fields\Categories::class,\craft\fields\Assets::class];

    public static function isRelation(?\craft\base\FieldInterface $field): bool
    {
        return $field && in_array($field::class,self::RELATION_TYPES,true);
    }

    public static function optionalRelation(\craft\base\FieldInterface $field): bool
    {
        return self::isRelation($field) && !$field->layoutElement->required && !$field->minRelations;
    }

    public static function valueType(?\craft\base\FieldInterface $field): ?string
    {
        if ($field instanceof \craft\ckeditor\Field) { return 'rich_text'; }
        if ($field instanceof Link && isset($field->getLinkTypes()['url'])) { return 'url'; }
        if ($field instanceof Link && array_keys($field->getLinkTypes()) === ['email']) { return 'email'; }
        if ($field instanceof \craft\fields\Email) { return 'email'; }
        return $field instanceof PlainText ? 'text' : null;
    }

    public static function characterLimit(?\craft\base\FieldInterface $field): ?int
    {
        // Craft gives byte limits precedence. Posting-service limits are measured in characters.
        if (!$field instanceof PlainText || $field->byteLimit !== null) { return null; }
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
