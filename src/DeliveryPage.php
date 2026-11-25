<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class DeliveryPage
{
    public static function decimalId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/D', $id)
            && (strlen($id) < 19 || strcmp($id, '9223372036854775807') <= 0);
    }

    public static function parse(string $body, ?string $cursor): array
    {
        $page = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
        if (!is_object($page) || count(get_object_vars($page)) !== 2 || !property_exists($page, 'next_cursor')
            || !is_array($page->items ?? null) || count($page->items) > 100) {
            throw new RuntimeException('Invalid delivery discovery page.');
        }
        $next = $page->next_cursor;
        if ($next !== null && !self::decimalId($next)) {
            throw new RuntimeException('Invalid discovery cursor.');
        }
        $advanced = $next !== null && ($cursor === null || strlen($next) > strlen($cursor)
            || (strlen($next) === strlen($cursor) && strcmp($next, $cursor) > 0));
        if ($page->items ? !$advanced : $next !== $cursor) {
            throw new RuntimeException('Unexpected discovery checkpoint.');
        }
        $items = [];
        foreach ($page->items as $item) {
            if (!is_object($item) || count(get_object_vars($item)) !== 4 || !is_string($item->id ?? null)
                || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $item->id)
                || isset($items[strtolower($item->id)]) || !self::decimalId($item->content_item_version_id ?? null)
                || !is_string($item->source_sha256 ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $item->source_sha256)
                || !is_string($item->created_at ?? null)
                || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $item->created_at)
                || strtotime($item->created_at) === false) {
                throw new RuntimeException('Unexpected or duplicate delivery discovery item.');
            }
            $items[strtolower($item->id)] = (array)$item;
        }
        return ['items'=>array_values($items), 'next_cursor'=>$next];
    }
}
