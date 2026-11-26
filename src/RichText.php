<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class RichText
{
    /** Inspect complete leaf elements. Offsets refer to the original HTML, including its formatting. */
    public static function fields(string $parent,string $html): array
    {
        if ($html === '' || strlen($html) > 1048576) { return []; }
        $tokens = preg_split('~(<(?:[^<>"\']|"[^"]*"|\'[^\']*\')+>)~',$html,-1,PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        if ($tokens === false) { return []; }
        $stack = $counts = $fields = [];
        for ($i=1;$i<count($tokens);$i+=2) {
            [$token,$start] = $tokens[$i];
            if (!preg_match('~^<(/?)([a-z][a-z0-9-]*)(?:\s|/?>)~i',$token,$m)) { return []; }
            $tag = strtolower($m[2]);
            if (in_array($tag,['script','style','textarea','template','svg','math','craft-entry'],true)) { return []; }
            if ($m[1] === '/') {
                if (array_pop($stack) !== $tag) { return []; }
                continue;
            }
            if (in_array($tag,['br','hr','img','source','wbr','col','input','embed','area','track'],true)) { continue; }
            $stack[] = $tag;
            if (!in_array($tag,['h1','h2','h3','h4','h5','h6','p','li','strong','em','a','figcaption','th','td'],true)
                || strtolower($tokens[$i+2][0] ?? '') !== '</'.$tag.'>') { continue; }
            [$raw,$offset] = $tokens[$i+1];
            $text = html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if (trim($text) === '' || str_contains($raw,'<') || str_contains($raw,'{')) { continue; }
            $counts[$tag] = ($counts[$tag] ?? 0)+1;
            $key = "rich:$parent:$tag:".$counts[$tag];
            $fields[$key] = ['tag'=>$tag,'text'=>$text,'number'=>$counts[$tag],'start'=>$start,'end'=>$tokens[$i+2][1]+strlen($tokens[$i+2][0]),
                'offset'=>$offset,'length'=>strlen($raw)];
        }
        return $stack ? [] : $fields;
    }

    public static function groups(array $plan): array
    {
        $groups = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $key=>$value) {
            if (str_starts_with($key,'rich:')) { $groups[explode(':',$key)[1]][$key] = $value; }
        }
        return $groups;
    }

    public static function checkpoint(string $parent,string $html,array $changes,array $original,array $last = []): array
    {
        $counts = [];
        foreach (self::fields($parent,$html) as $field) {
            $key = $field['tag']."\0".$field['text'];
            $counts[$key] = ($counts[$key] ?? 0)+1;
        }
        foreach ($changes as $key=>$text) {
            if ($text === null) { continue; }
            $source = $original[$key];
            $last[$key] = ['text'=>$text,'source'=>$source['text'],'unique'=>($counts[$source['tag']."\0".$text] ?? 0) === 1];
        }
        return $last;
    }

    public static function replace(string $parent,string $html,array $changes,array $original,?array $last): string
    {
        $fields = self::fields($parent,$html);
        $edits = [];
        foreach ($changes as $key=>$value) {
            $field = $original[$key] ?? null;
            if (!$field) { throw new RuntimeException('The synchronized formatted text element is unavailable.'); }
            if ($last !== null) {
                if ($value === null) { continue; }
                $saved = $last[$key] ?? null;
                if (!$saved || !$saved['unique'] || $saved['source'] !== $field['text']) {
                    throw new RuntimeException('The formatted element has no unique retained mapping. Review the destination.');
                }
                $expected = $saved['text'];
                $matches = array_filter($fields,static fn ($item)=>$item['tag'] === $field['tag'] && $item['text'] === $expected);
                if (count($matches) !== 1) { throw new RuntimeException('The formatted text changed or is ambiguous. Review its mapping.'); }
                $field = reset($matches);
            }
            if ($value !== null && (!is_string($value) || trim($value) === '' || str_contains($value,'{'))) {
                throw new RuntimeException('A formatted element needs nonempty text without Craft reference tags.');
            }
            $offset = $value === null ? $field['start'] : $field['offset'];
            if (isset($edits[$offset])) { throw new RuntimeException('Two mappings point to the same formatted element.'); }
            $edits[$offset] = [$value === null ? $field['end']-$offset : $field['length'],htmlspecialchars($value ?? '',ENT_NOQUOTES|ENT_SUBSTITUTE,'UTF-8')];
        }
        krsort($edits,SORT_NUMERIC);
        foreach ($edits as $offset=>[$length,$text]) { $html = substr_replace($html,$text,$offset,$length); }
        return $html;
    }
}
