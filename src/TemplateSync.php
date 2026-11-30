<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class TemplateSync
{
    public static function sectionRoute(\craft\elements\Entry $entry, ?array &$capture = null): ?array
    {
        $section = $entry->getSection();
        $settings = $section->getSiteSettings()[$entry->siteId] ?? null;
        if ($section->type !== \craft\models\Section::TYPE_CHANNEL || !$settings?->hasUrls
            || !preg_match('~^((?:[A-Za-z0-9_-]+/)+)\{slug\}$~D',(string)$settings->uriFormat,$match)) { return null; }
        $base = rtrim($entry->getSite()->getBaseUrl(),'/');
        if ($entry->getUrl() !== $base.'/'.$match[1].$entry->slug
            || !DraftWriter::siteOwnsUrl($entry->siteId,$entry->getUrl(),\Craft::$app->getSites()->getAllSites(false))) { return null; }
        if (!DraftWriter::writesToSingleSite($entry)) {
            if ($section->propagationMethod !== 'custom' && (!enum_exists(\craft\enums\PropagationMethod::class) || $section->propagationMethod !== \craft\enums\PropagationMethod::Custom)) { return null; }
            // A captured design creates a fresh entry with its own native site assignments.
            $capture ??= DraftWriter::captureExample($entry);
            $target = new \craft\elements\Entry(['sectionId'=>$entry->sectionId,'typeId'=>$entry->typeId,'siteId'=>$entry->siteId]);
            if ($capture === null || !DraftWriter::writesToSingleSite($target)) { return null; }
        }
        $path = parse_url($base,PHP_URL_PATH) ?? '';
        if (!preg_match('~^(?:/[A-Za-z0-9_-]+)*$~D',$path)) { return null; }
        $prefix = $path.'/'.$match[1];
        return strlen($prefix) <= 512 ? ['path_prefix'=>$prefix,'installation_path'=>$path.'/'] : null;
    }

    private static function store(string $path, array $data): void
    {
        $bytes = json_encode($data, JSON_THROW_ON_ERROR);
        $tmp = tempnam(dirname($path), 'pending-');
        try {
            if (!$tmp || file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
                throw new RuntimeException('Could not persist the template synchronization state.');
            }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }

    public static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) { return $value; }
        if (!array_is_list($value)) { ksort($value, SORT_STRING); }
        return array_map([self::class,'canonical'], $value);
    }

    private static function routeSet(array $routes): array
    {
        // Posting-service matches the longest prefix regardless of the order returned by its API.
        $rows = array_map(static fn ($row)=>json_encode(self::canonical($row),JSON_THROW_ON_ERROR),$routes);
        sort($rows,SORT_STRING);
        return $rows;
    }

    private static function request(array $connection, string $method, string $path, ?array $data = null, ?string $etag = null): array
    {
        $url = $connection['base_url'].'/v1/sites/'.$connection['site_id'].$path;
        $headers = ['Authorization: Bearer '.$connection['token'], 'Accept: application/json'];
        if ($path === '/template-defaults') { $headers[] = 'X-Nova-Include-Template-Routes: 1'; }
        if ($etag !== null) { $headers[] = 'If-Match: '.$etag; }
        $curl = curl_init($url);
        $response = '';
        $tag = null;
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
        }
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>15,
            CURLOPT_HEADERFUNCTION=>static function ($handle, $line) use (&$tag) {
                if (stripos($line, 'ETag:') === 0) { $tag = trim(substr($line, 5)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($handle, $chunk) use (&$response) {
                if (strlen($response) + strlen($chunk) > 2097152) { return 0; }
                $response .= $chunk;
                return strlen($chunk);
            }]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$ok || $status !== ($method === 'POST' ? 201 : 200)) {
            $reason = json_decode($response,true)['error']['code'] ?? '';
            if ($reason === 'site_template_managed' && $status === 409) {
                throw new RuntimeException('This site uses NOVA-managed content templates. The legacy template API refused the change.',409);
            }
            throw new RuntimeException("Template synchronization failed ($method $path, HTTP $status).", $ok ? $status : 0);
        }
        $record = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        if (!is_int($record['revision'] ?? null) || $record['revision'] < 1 || $tag !== '"'.$record['revision'].'"') {
            throw new RuntimeException('Posting-service returned an unconfirmed revision.');
        }
        return [$record, $tag];
    }

    /** The caller holds the owning connection lock through confirmation and local persistence. */
    public static function run(string $root, array $connection, array $scope, array $projection): array
    {
        $input = $projection['template'];
        $type = $input['page_type'];
        $exampleHash = isset($projection['example']) ? hash('sha256', json_encode($projection['example'], JSON_THROW_ON_ERROR)) : null;
        $owner = hash('sha256', json_encode([$connection['base_url'], $connection['site_id']], JSON_THROW_ON_ERROR));
        $dir = "$root/templates/$owner";
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { throw new RuntimeException('Cannot create template storage.'); }
        $route = $projection['route'] ?? null;
        $binding = [$projection['design'] ?? $scope,$type];
        if ($route !== null) { $binding[] = $route; }
        $file = $dir.'/layout-'.hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR)).'.json';
        $local = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
        if (($local['layout_revision'] ?? 0) > $projection['revision']) {
            throw new RuntimeException('A newer local layout revision was already synchronized.');
        }
        [$settings, $settingsTag] = self::request($connection, 'GET', '/template-defaults');
        if (!is_array($settings['defaults'] ?? null)) { throw new RuntimeException('Invalid remote template defaults.'); }
        if (array_key_exists('routes',$settings) && !is_array($settings['routes'])) { throw new RuntimeException('Invalid remote template routes.'); }
        $selected = $settings['defaults'][$type] ?? null;
        $id = $local['id'] ?? null;
        if ($route !== null) {
            if (!is_array($settings['routes'] ?? null)) { throw new RuntimeException('Posting-service did not return URL routing settings.'); }
            $selected = null;
            foreach ($settings['routes'] as $row) {
                if ($row['page_type'] !== $type || $row['path_prefix'] !== $route['path_prefix']) { continue; }
                if ($row['template_id'] !== $id || ($row['installation_path'] ?? null) !== $route['installation_path']) {
                    throw new RuntimeException('Another mapping owns this section URL. Review the existing route before synchronizing.');
                }
                $selected = $id;
            }
        } elseif ($selected !== null && $selected !== $id) { throw new RuntimeException('Another template is the default for this content type. Review that assignment first.'); }
        if (!$id) {
            if (!empty($local['creating'])) { throw new RuntimeException('A previous creation has no confirmed template ID. Reconcile it before retrying.'); }
            self::store($file, ['creating'=>true,'projection'=>$projection,'scope'=>$scope]);
            try {
                [$remote] = self::request($connection, 'POST', '/templates', $input);
            } catch (RuntimeException $error) {
                // These service responses reject the mutation before committing a template.
                if (in_array($error->getCode(), [400,401,403,404,409,412,413,422,429], true)) {
                    self::store($file, []);
                }
                throw $error;
            }
        } else {
            [$remote, $tag] = self::request($connection, 'GET', '/templates/'.$id);
            if (($remote['id'] ?? '') !== $id || !array_key_exists('retired_at',$remote) || $remote['retired_at'] !== null) {
                throw new RuntimeException('The synchronized template is unavailable.');
            }
            $matches = self::canonical(array_intersect_key($remote,$input)) === self::canonical($input);
            if ($remote['revision'] !== $local['revision']) {
                if (!$matches || ($local['pending'] ?? null) !== $projection || $remote['revision'] !== $local['revision'] + 1) {
                    throw new RuntimeException('The remote template changed. Review it before synchronizing.');
                }
            } elseif (!$matches || ($local['omissions'] ?? []) !== $projection['omissions']
                || self::canonical($local['asset_volumes'] ?? []) !== self::canonical($projection['asset_volumes'] ?? [])
                || self::canonical($local['instances'] ?? []) !== self::canonical($projection['instances'] ?? [])
                || ($local['example_hash'] ?? null) !== $exampleHash
                || (isset($projection['design']) && ($local['source'] ?? null) !== $scope)) {
                self::store($file, array_merge($local, ['pending'=>$projection]));
                [$remote] = self::request($connection, 'PUT', '/templates/'.$id, $input, $tag);
                if ($remote['revision'] !== $local['revision'] + 1) { throw new RuntimeException('Unexpected template update revision.'); }
            }
        }
        if (!is_string($remote['id'] ?? null) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $remote['id'])
            || ($id && $remote['id'] !== $id) || !array_key_exists('retired_at',$remote) || $remote['retired_at'] !== null
            || self::canonical(array_intersect_key($remote,$input)) !== self::canonical($input)) {
            throw new RuntimeException('Posting-service returned a different publishing template.');
        }
        $id = $remote['id'];
        $authority = ['scope'=>$scope,'type'=>$type,'template'=>$input,'targets'=>$projection['targets'],'omissions'=>$projection['omissions']];
        if (isset($projection['example'])) { $authority['example'] = $projection['example']; }
        if (isset($projection['asset_volumes'])) { $authority['asset_volumes'] = $projection['asset_volumes']; }
        if (isset($projection['instances'])) { $authority['instances'] = $projection['instances']; }
        $frozen = "$dir/$id-".$remote['revision'].'.json';
        if (is_file($frozen)) {
            if (self::canonical(json_decode(file_get_contents($frozen),true,flags:JSON_THROW_ON_ERROR)) !== self::canonical($authority)) {
                throw new RuntimeException('This remote revision already identifies a different native layout.');
            }
        } else { self::store($frozen, $authority); }
        self::store($file, ['id'=>$id,'revision'=>$remote['revision'],'layout_revision'=>$projection['revision'],'omissions'=>$projection['omissions'],'source'=>$scope,'asset_volumes'=>$projection['asset_volumes'] ?? [],'example_hash'=>$exampleHash,'instances'=>$projection['instances'] ?? []]);
        if ($selected === null) {
            if ($route === null) { $settings['defaults'][$type] = $id; }
            else { $settings['routes'][] = $route + ['page_type'=>$type,'template_id'=>$id]; }
            $change = ['defaults'=>(object)$settings['defaults']];
            if (isset($settings['routes'])) { $change['routes'] = $settings['routes']; }
            try {
                [$confirmed] = self::request($connection,'PUT','/template-defaults',$change,$settingsTag);
            } catch (RuntimeException|\JsonException $error) {
                // A lost acknowledgment can follow a committed assignment. Reconcile without a second PUT.
                if ($error instanceof RuntimeException && $error->getCode() >= 400 && $error->getCode() < 500) { throw $error; }
                [$confirmed] = self::request($connection,'GET','/template-defaults');
            }
            if ($confirmed['revision'] !== $settings['revision'] + 1
                || self::canonical($confirmed['defaults'] ?? null) !== self::canonical($settings['defaults'])
                || (array_key_exists('routes',$confirmed) && !is_array($confirmed['routes']))
                || (isset($settings['routes']) && !isset($confirmed['routes']))
                || self::routeSet($confirmed['routes'] ?? []) !== self::routeSet($settings['routes'] ?? [])) {
                throw new RuntimeException('Posting-service did not confirm the selected defaults and routes.');
            }
        }
        return ['template_id'=>$id,'template_revision'=>$remote['revision'],'layout_revision'=>$projection['revision']];
    }
}
