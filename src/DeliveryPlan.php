<?php
namespace InSpace\NovaCraft;

use RuntimeException;

final class DeliveryPlan
{
    /** Only the authority retained for this site's exact remote revision may supply native handles. */
    public static function resolve(string $directory, string $origin, string $site, array $delivery): array
    {
        $config = $delivery['configuration'] ?? null;
        if (($delivery['site_id'] ?? null) !== $site || !is_array($config)
            || !is_string($config['id'] ?? null) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $config['id'])
            || !is_int($config['revision'] ?? null) || $config['revision'] < 1) {
            throw new RuntimeException('Delivery has no confirmed template identity for this site.');
        }
        $owner = hash('sha256', json_encode([$origin,$site], JSON_THROW_ON_ERROR));
        $file = sprintf('%s/templates/%s/%s-%d.json', $directory,$owner,$config['id'],$config['revision']);
        if (!is_file($file)) { throw new RuntimeException(sprintf('The exact synchronized template revision is missing. Template %s, revision %d.',$config['id'],$config['revision'])); }
        $authority = json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
        $template = $authority['template'];
        if (($config['page_type'] ?? null) !== $template['page_type'] || ($config['name'] ?? null) !== $template['name']
            || ($config['groups'] ?? null) !== [] || !is_array($config['fields'] ?? null) || !array_is_list($config['fields'])) {
            throw new RuntimeException('Delivery configuration differs from the synchronized template.');
        }
        $content = $delivery['content'] ?? null;
        if (!is_array($content) || array_diff_key($content,$authority['targets'])) {
            throw new RuntimeException('Delivery contains unknown native destinations.');
        }
        $fields = array_column($template['definition']['fields'],null,'id');
        $seen = $values = $urlFields = $emailFields = $articleFields = [];
        foreach ($config['fields'] as $field) {
            $id = $field['id'] ?? null;
            if (!is_string($id) || !isset($fields[$id]) || isset($seen[$id])) {
                throw new RuntimeException('Unknown or repeated configuration field.');
            }
            $target = $fields[$id]['label'];
            foreach (['label','required','value_type','constraints'] as $key) {
                if (($field[$key] ?? null) !== ($fields[$id][$key] ?? null)) {
                    throw new RuntimeException(sprintf('Field "%s" differs from template revision %d (setting "%s").',$target,$config['revision'],$key));
                }
            }
            $seen[$id] = true;
            if (!array_key_exists($id,$content)) {
                if ($field['required']) { throw new RuntimeException(sprintf('A required delivery value is missing for "%s" in template revision %d.',$target,$config['revision'])); }
                continue;
            }
            $type = $field['value_type'];
            if (!is_string($content[$id]) || !match ($type) {
                'url' => NativeField::validUrl($content[$id]), 'email' => NativeField::validEmail($content[$id]),
                'rich_text' => RichText::validArticle($content[$id]), 'text' => true, default => false,
            }) {
                throw new RuntimeException(sprintf('Invalid value for "%s" in template revision %d. Expected %s.',$target,$config['revision'],$fields[$id]['value_type']));
            }
            $limit = $field['constraints']['max_length'] ?? null;
            if ($limit !== null && mb_strlen($content[$id],'UTF-8') > $limit) {
                throw new RuntimeException(sprintf('Field "%s" exceeds its %d-character limit in template revision %d.',$target,$limit,$config['revision']));
            }
            if ($type === 'url') { $urlFields[] = $authority['targets'][$id]; }
            if ($type === 'email') { $emailFields[] = $authority['targets'][$id]; }
            if ($type === 'rich_text') { $articleFields[] = $authority['targets'][$id]; }
            $values[$authority['targets'][$id]] = $content[$id];
        }
        if (count($seen) !== count($fields)) {
            $missing = array_key_first(array_diff_key($fields,$seen));
            throw new RuntimeException(sprintf('The delivery configuration is missing field "%s" from template revision %d.',$fields[$missing]['label'],$config['revision']));
        }
        $scope = $authority['scope'];
        if (isset($delivery['url_family']) && DraftWriter::primaryFamily($delivery) === null && isset($authority['example'])) {
            $sites = \Craft::$app->getSites()->getAllSites(false);
            $section = \Craft::$app->getEntries()->getSectionById($scope[1]);
            foreach ($section?->getSiteSettings() ?? [] as $settings) {
                if (DraftWriter::siteOwnsUrl($settings->siteId,$delivery['url'],$sites)) {
                    $scope[0] = $settings->siteId;
                    break;
                }
            }
        }
        return ['origin'=>$origin,'scope'=>$scope,'values'=>$values,'omit_on_create'=>$authority['omissions']]
            + ($urlFields ? ['url_fields'=>$urlFields] : []) + ($emailFields ? ['email_fields'=>$emailFields] : [])
            + ($articleFields ? ['article_fields'=>$articleFields] : [])
            + array_intersect_key($authority,['example'=>true,'instances'=>true,'asset_volumes'=>true]);
    }
}
