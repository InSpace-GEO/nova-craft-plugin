<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class RichText
{
    public static function validArticle(string $html): bool
    {
        if (strlen($html) > 1048576 || str_contains(html_entity_decode($html,ENT_QUOTES|ENT_HTML5,'UTF-8'),'{')) { return false; }
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed','p,h1,h2,h3,h4,h5,h6,strong,b,em,i,ul,ol,li,blockquote,a[href|title],br');
        $config->set('URI.AllowedSchemes',['https'=>true,'http'=>true,'mailto'=>true]);
        $config->set('Cache.DefinitionImpl',null);
        return (new \HTMLPurifier($config))->purify($html) === $html;
    }

    private const TEXT_TAGS = ['h1','h2','h3','h4','h5','h6','p','li','strong','em','a','figcaption','th','td'];

    /** Inspect leaf elements and direct text around inline formatting. Offsets refer to the original HTML, including its formatting. */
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
            $container = end($stack);
            $leaf = $m[1] === '/' && $container === $tag && $openedAt[count($stack)] === $i-2;
            [$raw,$offset] = $tokens[$i-1];
            if (!$leaf && in_array($container,self::TEXT_TAGS,true) && !str_contains($raw,'{') && !str_contains($raw,'<')) {
                $trimmed = trim($raw);
                $text = html_entity_decode($trimmed,ENT_QUOTES|ENT_HTML5,'UTF-8');
                if (preg_match('/\S/u',$text)) {
                    $kind = 'run-'.$container;
                    $number = $counts[$kind] = ($counts[$kind] ?? 0)+1;
                    $startText = $offset+strlen($raw)-strlen(ltrim($raw));
                    $fields["rich:$parent:$kind:$number"] = ['tag'=>$kind,'text'=>$text,'number'=>$number,
                        'start'=>$startText,'end'=>$startText+strlen($trimmed),'offset'=>$startText,'length'=>strlen($trimmed)];
                }
            }
            if ($m[1] === '/') {
                if (array_pop($stack) !== $tag) { return []; }
                continue;
            }
            if ($tag === 'img') {
                $number = $counts['alt'] = ($counts['alt'] ?? 0)+1;
                $attributes = self::attributes($token,$start,4);
                if ($attributes !== null && isset($attributes['src']) && $attributes['src']['text'] !== '') {
                    $src = $attributes['src']['text'];
                    $preview = preg_match('~^\{asset:[0-9]+:url\|\|([^{}]+)\}$~D',$src,$reference) ? $reference[1] : $src;
                    if (!in_array('picture',$stack,true) && !isset($attributes['alternate'])
                        && !preg_match('~[{}]|^(?!https?:)[a-z][a-z0-9+.\-]*:~i',$preview)) {
                        $fields["rich:$parent:src:$number"] = ['tag'=>'src','number'=>$number,'previewSrc'=>$preview,'alt'=>$attributes['alt']['text'] ?? '',
                            'start'=>$start,'end'=>$start+strlen($token)]+$attributes['src'];
                    }
                    $alt = $attributes['alt'] ?? ['text'=>'','offset'=>$start+4,'length'=>0,'insert'=>true];
                    $fields["rich:$parent:alt:$number"] = ['tag'=>'alt','number'=>$number,'src'=>$src,'previewSrc'=>$preview]+$alt;
                }
                continue;
            }
            if (in_array($tag,['br','hr','source','wbr','col','input','embed','area','track'],true)) { continue; }
            $stack[] = $tag;
            $openedAt[count($stack)] = $i;
            if ($tag === 'a') {
                $counts['href'] = ($counts['href'] ?? 0)+1;
                $href = self::attributes($token,$start,2)['href'] ?? null;
                if ($href && $href['text'] !== '' && !preg_match('~[\x00-\x20\x7f{}]|^(?!https?:)[a-z][a-z0-9+.\-]*:~i',$href['text'])) {
                    $number = $counts['href'];
                    $fields["rich:$parent:href:$number"] = ['tag'=>'href','number'=>$number]+$href;
                }
            }
            if (!in_array($tag,self::TEXT_TAGS,true)
                || strtolower($tokens[$i+2][0] ?? '') !== '</'.$tag.'>') { continue; }
            [$raw,$offset] = $tokens[$i+1];
            $text = html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if (trim($text) === '' || str_contains($raw,'<') || str_contains($raw,'{')) { continue; }
            $counts[$tag] = ($counts[$tag] ?? 0)+1;
            $key = "rich:$parent:$tag:".$counts[$tag];
            $fields[$key] = ['tag'=>$tag,'text'=>$text,'number'=>$counts[$tag],'start'=>$start,'end'=>$tokens[$i+2][1]+strlen($tokens[$i+2][0]),
                'offset'=>$offset,'length'=>strlen($raw)];
            if ($tag === 'a' && isset($fields[$urlKey = "rich:$parent:href:".$counts['href']])) {
                $fields[$urlKey]['labelField'] = $key;
            }
        }
        return $stack ? [] : $fields;
    }

    /** Return byte ranges for quoted attributes without matching text inside other values. */
    private static function attributes(string $tag,int $start,int $cursor): ?array
    {
        $attributes = [];
        $attribute = '~\G\s+([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~';
        while (preg_match($attribute,$tag,$match,PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,$cursor)) {
            $cursor += strlen($match[0][0]);
            $name = strtolower($match[1][0]);
            if (in_array($name,['srcset','data-src','data-srcset','data-lazy-src','data-lazy-srcset','data-asset-id'],true)) {
                $attributes['alternate'] = true;
                continue;
            }
            if (!in_array($name,['src','alt','href'],true)) { continue; }
            if (isset($attributes[$name])) { return null; }
            [$raw,$offset] = $match[2][1] >= 0 ? $match[2] : $match[3];
            if ($offset < 0) { return null; }
            $attributes[$name] = ['text'=>html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8'),'start'=>$start+$match[0][1],'end'=>$start+$cursor,
                'offset'=>$start+$offset,'length'=>strlen($raw)];
        }
        return in_array(trim(substr($tag,$cursor)),['>','/>'],true) ? $attributes : null;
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
            $key = $field['tag']."\0".($field['src'] ?? '')."\0".$field['text'];
            $counts[$key] = ($counts[$key] ?? 0)+1;
        }
        foreach ($changes as $key=>$text) {
            if ($text === null) { continue; }
            $source = $original[$key];
            $src = $source['src'] ?? null;
            if ($source['tag'] === 'alt') {
                $imageKey = "rich:$parent:src:".$source['number'];
                $src = $changes[$imageKey] ?? $last[$imageKey]['text'] ?? $src;
            }
            $last[$key] = ['text'=>$text,'source'=>$source['text'],'src'=>$source['src'] ?? null,'currentSrc'=>$src,
                'unique'=>($counts[$source['tag']."\0".($src ?? '')."\0".$text] ?? 0) === 1];
        }
        foreach ($changes as $key=>$value) {
            if ($value === null || $original[$key]['tag'] !== 'src') { continue; }
            $altKey = "rich:$parent:alt:".$original[$key]['number'];
            if (isset($last[$altKey]) && !array_key_exists($altKey,$changes)) {
                $last[$altKey]['currentSrc'] = $value;
                $last[$altKey]['unique'] = $last[$altKey]['unique'] && ($counts['alt'."\0".$value."\0".$last[$altKey]['text']] ?? 0) === 1;
            }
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
                if (!$saved || ($field['src'] ?? null) !== ($saved['src'] ?? null) || !$saved['unique'] || $saved['source'] !== $field['text']) {
                    throw new RuntimeException('The formatted element has no unique retained mapping. Review the destination.');
                }
                $expected = $saved['text'];
                $matches = array_filter($fields,static fn ($item)=>$item['tag'] === $field['tag'] && ($item['src'] ?? null) === ($saved['currentSrc'] ?? $field['src'] ?? null) && $item['text'] === $expected);
                if (count($matches) !== 1) { throw new RuntimeException('The formatted text changed or is ambiguous. Review its mapping.'); }
                $field = reset($matches);
            }
            if ($field['tag'] === 'alt') {
                $imageKey = "rich:$parent:src:".$original[$key]['number'];
                if (array_key_exists($imageKey,$changes) && $changes[$imageKey] === null && $last === null) {
                    if ($value !== null) { throw new RuntimeException('Keep the image to map its description.'); }
                    continue;
                }
                if ($value !== null && (!is_string($value) || str_contains($value,'{'))) { throw new RuntimeException('Supply plain text for the image description.'); }
                $text = htmlspecialchars($value ?? '',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $edits[$field['offset']] = [$field['length'],empty($field['insert']) ? $text : ' alt="'.$text.'"'];
                continue;
            }
            if ($value !== null && (!is_string($value) || trim($value) === '' || str_contains($value,'{'))) {
                throw new RuntimeException('A formatted element needs nonempty text without Craft reference tags.');
            }
            $url = in_array($field['tag'],['href','src'],true);
            if ($url && $value !== null && !NativeField::validUrl($value)) {
                throw new RuntimeException('Supply an HTTP or HTTPS URL for the formatted element.');
            }
            $offset = $value === null ? $field['start'] : $field['offset'];
            if (isset($edits[$offset])) { throw new RuntimeException('Two mappings point to the same formatted element.'); }
            $edits[$offset] = [$value === null ? $field['end']-$offset : $field['length'],htmlspecialchars($value ?? '',($url ? ENT_QUOTES : ENT_NOQUOTES)|ENT_SUBSTITUTE,'UTF-8')];
        }
        ksort($edits,SORT_NUMERIC);
        $end = 0;
        foreach ($edits as $offset=>[$length,$text]) {
            if ($offset < $end) {
                if ($text !== '' || $offset+$length > $end) { throw new RuntimeException('A removed link cannot also have a mapped destination.'); }
                unset($edits[$offset]);
                continue;
            }
            $end = $offset+$length;
        }
        foreach (array_reverse($edits,true) as $offset=>[$length,$text]) { $html = substr_replace($html,$text,$offset,$length); }
        return $html;
    }
}
