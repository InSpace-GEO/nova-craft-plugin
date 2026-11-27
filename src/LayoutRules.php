<?php

namespace InSpace\NovaCraft;

use InvalidArgumentException;
use RuntimeException;

final class LayoutRules
{
    /** Supported destinations are scalar text. Legacy IDs h1, title and content retain their stored meaning. */
    private static function purposes(string $handle, string $type, bool $optional = true, string $valueType = 'text'): array
    {
        $roles = self::textPurposes($handle,$type,$optional,$valueType);
        if ($valueType !== 'text') { return $roles; }
        if (preg_match('/^rich:[^:]+:(?:run-)?h[1-6]:[0-9]+$/D',$handle)) {
            return array_diff_key($roles,array_flip(['intro','content','faq_answer','banner','top_content','bottom_content']));
        }
        $key = strtolower(str_replace('_','',$handle));
        $sources = match ($key) {
            'title' => ['h1','title'],
            'seotitle','metatitle' => ['title'],
            'seodescription','metadescription' => ['meta_description'],
            default => null,
        };
        if ($sources !== null) {
            return array_intersect_key($roles,array_flip(array_merge(['unmapped','omit','custom'],$sources)));
        }
        return $roles;
    }

    private static function textPurposes(string $handle, string $type, bool $optional = true, string $valueType = 'text'): array
    {
        if ($valueType === 'url' && preg_match('/^rich:[^:]+:src:[0-9]+$/D',$handle)) {
            return ['unmapped'=>'Keep existing image','omit'=>'Remove the image from new entries','image_url'=>'Image URL','custom'=>'Custom purpose'];
        }
        if ($valueType === 'url' && str_starts_with($handle,'rich:')) {
            return ['unmapped'=>'Keep existing destination','omit'=>'Remove the destination from new entries','link_url'=>'Link URL','custom'=>'Custom purpose'];
        }
        if (preg_match('/^rich:[^:]+:alt:[0-9]+$/D',$handle)) {
            return ['unmapped'=>'Keep existing description','omit'=>'Leave the image description empty on new entries','image_alt'=>'Image description','custom'=>'Custom purpose'];
        }
        if (in_array($valueType,['rich_text','formatted_example'],true)) {
            return ['unmapped'=>'Keep formatted content'] + ($optional ? ['omit'=>'Omit formatted content from new entries'] : [])
                + ($valueType === 'rich_text' ? ['content'=>'Complete formatted article'] : []);
        }
        if (str_starts_with($valueType,'asset_url:')) {
            return ['unmapped'=>'Keep selected asset'] + ($optional ? ['omit'=>'Omit this image from new pages'] : [])
                + ['image_url'=>'Image URL (existing volume image)'];
        }
        if ($valueType === 'assets') {
            return ['unmapped'=>'Keep selected assets'] + ($optional ? ['omit'=>'Omit these assets from new pages'] : []);
        }
        if ($valueType === 'relation') {
            return ['unmapped'=>'Keep selected relationships'] + ($optional ? ['omit'=>'Omit these relationships from new pages'] : []);
        }
        if (str_starts_with($handle,'label:')) {
            return ['unmapped'=>'Keep existing label','omit'=>'Use Craftâ€™s default link text on new entries',
                'button_text'=>'Button text','custom'=>'Custom purpose'];
        }
        if (in_array($valueType,['url','email'],true)) {
            return ['unmapped'=>'Keep existing content'] + ($optional ? ['omit'=>'Omit this field from new pages'] : [])
                + ($valueType === 'email' ? ['email'=>'Email address'] : ['link_url'=>'Link URL','image_url'=>'Image URL']) + ['custom'=>'Custom purpose'];
        }
        $roles = ['unmapped' => 'Keep existing content', 'h1' => 'Title', 'title' => 'SEO title (NOVA title)',
            'meta_description' => 'Meta description', 'intro' => 'Introduction', 'content' => 'Rich text',
            'image_alt' => 'Image description', 'button_text' => 'Button text', 'faq_question' => 'FAQ question',
            'faq_answer' => 'FAQ answer', 'banner' => 'Banner content', 'cta' => 'Call to action',
            'custom' => 'Custom purpose'];
        if ($optional && !in_array($handle, ['title', 'slug'], true)) {
            $roles = ['unmapped' => $roles['unmapped'], 'omit' => 'Omit this field from new pages'] + $roles;
        }
        if (preg_match('/heading|button|tab_title|question/i', $handle)) {
            return array_diff_key($roles, array_flip(['intro', 'content', 'faq_answer', 'banner']));
        }
        if ($type === 'category') {
            $roles = array_slice($roles, 0, 5, true) + ['top_content' => 'Top category content',
                'bottom_content' => 'Bottom category content'] + $roles;
        }
        return $roles;
    }

    /** Compile one saved scalar layout into the V3 request and its private native write map. */
    private static function projection(array $layout, array $available, string $type, string $name, array $valueTypes, array $labels): array
    {
        if (!$layout['revision'] || trim($name) === '' || mb_strlen($name) > 200) {
            throw new InvalidArgumentException('Choose a saved layout and a template name.');
        }
        $destinations = $hints = $targets = $omissions = $volumes = [];
        $rules = $layout['fields'];
        ksort($rules, SORT_STRING);
        foreach ($rules as $handle => $rule) {
            if (!array_key_exists($handle, $available)) {
                throw new InvalidArgumentException('A saved destination no longer exists: ' . $handle);
            }
            $purpose = $rule['purpose'];
            if (str_starts_with($handle,'label:') && $purpose !== 'omit' && ($rules[substr($handle,6)]['purpose'] ?? '') === 'omit') {
                throw new InvalidArgumentException('Keep or map the link destination to use a custom label.');
            }
            // Retain the meaning of previously saved scalar purposes when the editor narrows its menu.
            $roles = self::textPurposes($handle, $type, $available[$handle], $valueTypes[$handle] ?? 'text');
            if (!isset($roles[$purpose])) {
                throw new InvalidArgumentException('Review the saved purpose for ' . $handle);
            }
            if ($purpose === 'omit') {
                $omissions[] = $handle;
                continue;
            }
            $id = 'field_' . hash('sha256', $handle);
            $targets[$id] = $handle;
            $valueType = $valueTypes[$handle] ?? 'text';
            if (str_starts_with($valueType,'asset_url:')) {
                $volumes[$handle] = substr($valueType,strlen('asset_url:'));
                $valueType = 'url';
            }
            $destinations[] = ['id'=>$id, 'label'=>mb_substr($labels[$handle] ?? $handle,0,200), 'purpose'=>$rule['label'] ?? $roles[$purpose],
                'value_type'=>$valueType, 'required'=>(!$available[$handle] || ($rule['required'] ?? false)), 'instructions'=>$rule['instructions']];
            if (in_array($purpose, ['title','h1','meta_description','content','top_content','bottom_content','image_alt','image_url'], true)) {
                $hints[] = ['field_id'=>$id, 'source_fields'=>[$purpose]];
            }
        }
        if (!$destinations || count($destinations) > 500) {
            throw new InvalidArgumentException('A synchronized layout needs between one and 500 mapped destinations.');
        }
        $template = ['name'=>trim($name), 'page_type'=>$type, 'enabled'=>true,
            'definition'=>['version'=>3, 'instructions'=>['mode'=>($layout['templateInstructions'] ?? '') === '' ? 'inherit' : 'set','text'=>$layout['templateInstructions'] ?? ''], 'fields'=>$destinations,'groups'=>[]],
            'mapping'=>['version'=>3, 'source_hints'=>$hints]];
        if (strlen(json_encode($template, JSON_THROW_ON_ERROR)) > 262144) {
            throw new InvalidArgumentException('This layout exceeds the posting-service template size limit.');
        }
        return ['revision'=>$layout['revision'], 'template'=>$template, 'targets'=>$targets, 'omissions'=>$omissions] + ($volumes ? ['asset_volumes'=>$volumes] : []);
    }

    /** A scope is a native design and locale/store binding supplied by the CMS. */
    public static function handle(string $directory, array $scope, string $field, array $input, ?array $available = null, array $valueTypes = [], bool $shareDesign = false, array $labels = []): array
    {
        $available ??= [$field => true];
        $type = $input['contentType'] ?? null;
        if (!in_array($type, ['service', 'informative', 'category'], true)) {
            throw new InvalidArgumentException('Choose a NOVA content type.');
        }
        $legacy = $directory.'/'.hash('sha256',json_encode([$scope,$type],JSON_THROW_ON_ERROR));
        $design = null;
        // Existing example-specific histories and their remote template IDs retain their original ownership.
        if ($shareDesign && !glob($legacy.'/revision-*.json')) {
            $design = ['destination', ...array_slice($scope,0,-1)];
            $directory .= '/'.hash('sha256',json_encode([$design,$type],JSON_THROW_ON_ERROR));
        } else {
            $directory = $legacy;
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the local layout directory.');
        }
        $lock = fopen($directory . '/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock the local layout.');
        }
        try {
            $versions = glob($directory . '/revision-*.json');
            if ($versions === false) {
                throw new RuntimeException('Could not read the local layout.');
            }
            sort($versions, SORT_STRING);
            $layout = $versions ? json_decode(file_get_contents(end($versions)), true, 64, JSON_THROW_ON_ERROR)
                : ['revision' => 0, 'fields' => []];
            $operation = $input['operation'] ?? '';
            $switchExample = $design !== null && isset($layout['source']) && $layout['source'] !== $scope;
            if ($operation === 'project') {
                if ($switchExample) { throw new InvalidArgumentException('Save this example as the design before synchronizing.'); }
                $projection = self::projection($layout, $available, $type, (string)($input['name'] ?? ''),$valueTypes,$labels);
                return $design === null ? $projection : $projection + ['design'=>$design,'source'=>$scope];
            }
            if ($operation === 'save' || $operation === 'saveLayout') {
                if ((string)$layout['revision'] !== ($input['revision'] ?? null)) {
                    return ['conflict' => true, 'revision' => $layout['revision']];
                }
                if ($switchExample && ($input['replaceExample'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Confirm the new example before replacing the saved design.');
                }
                $changes = [$field => $input];
                if ($operation === 'saveLayout') {
                    $changes = json_decode((string)($input['changes'] ?? ''), true);
                    if (!is_array($changes) || count($changes) > count($available)) {
                        throw new InvalidArgumentException('Invalid layout changes.');
                    }
                }
                $next = $layout['fields'];
                if ($operation === 'saveLayout') {
                    $repairs = json_decode((string)($input['repairs'] ?? '{}'), true);
                    if (!is_array($repairs) || count($repairs) > count($next)) {
                        throw new InvalidArgumentException('Invalid missing-field repairs.');
                    }
                    foreach ($repairs as $missing => $target) {
                        if (!isset($next[$missing]) || array_key_exists($missing,$available) || !is_string($target)) {
                            throw new InvalidArgumentException('Field availability changed. Reload the layout before repairing it.');
                        }
                        if ($target !== '') {
                            $rule = $next[$missing];
                            if (!array_key_exists($target,$available) || isset($next[$target]) || array_key_exists($target,$changes)
                                || !isset(self::purposes($target,$type,$available[$target],$valueTypes[$target] ?? 'text')[$rule['purpose']])) {
                                throw new InvalidArgumentException('Choose an available, unmapped field that supports this purpose.');
                            }
                            $next[$target] = $rule;
                        }
                        unset($next[$missing]);
                    }
                }
                foreach ($changes as $handle => $change) {
                    if (!isset($available[$handle]) || !is_array($change)) {
                        throw new InvalidArgumentException('A destination field is no longer available.');
                    }
                    $purpose = $change['purpose'] ?? null;
                    $instructions = $change['instructions'] ?? '';
                    $supported = is_string($purpose) && (array_key_exists($purpose, self::purposes($handle, $type, $available[$handle],$valueTypes[$handle] ?? 'text'))
                        || ($purpose !== 'omit' && ($next[$handle]['purpose'] ?? null) === $purpose)
                        || ($operation === 'save' && ($valueTypes[$handle] ?? 'text') === 'text' && in_array($purpose, ['content', 'h1', 'title', 'meta_description'], true)));
                    if (!$supported ||
                        !is_string($instructions) || mb_strlen($instructions) > 1000) {
                        throw new InvalidArgumentException('Invalid field purpose or instructions.');
                    }
                    if ($purpose === 'unmapped') {
                        unset($next[$handle]);
                        continue;
                    }
                    $rule = ['purpose' => $purpose, 'instructions' => $purpose === 'omit' ? '' : trim($instructions)];
                    $required = $change['required'] ?? ($next[$handle]['required'] ?? false);
                    if (!is_bool($required)) { throw new InvalidArgumentException('Invalid supplied-value requirement.'); }
                    if ($purpose !== 'omit' && $required && $available[$handle]) { $rule['required'] = true; }
                    if ($purpose === 'custom') {
                        $label = $change['label'] ?? '';
                        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 160 || $rule['instructions'] === '') {
                            throw new InvalidArgumentException('A custom purpose needs a name and guidance.');
                        }
                        $rule['label'] = trim($label);
                    }
                    $next[$handle] = $rule;
                }
                foreach ($next as $handle=>$rule) {
                    if (str_starts_with($handle,'rich:') && isset($next[explode(':',$handle)[1]])) {
                        throw new InvalidArgumentException('Choose the whole formatted field or its individual elements.');
                    }
                }
                $savedInstructions = $layout['templateInstructions'] ?? '';
                $templateInstructions = $savedInstructions;
                if ($operation === 'saveLayout' && array_key_exists('templateInstructions', $input)) {
                    $text = $input['templateInstructions'];
                    if (!is_string($text) || strlen($text) > 8000) {
                        throw new InvalidArgumentException('Template instructions must fit within 8000 UTF-8 bytes.');
                    }
                    $templateInstructions = trim($text);
                }
                if ($templateInstructions !== $savedInstructions || $switchExample || $next !== $layout['fields'] || ($operation === 'saveLayout' && $layout['revision'] === 0)) {
                    $layout['fields'] = $next;
                    $layout['templateInstructions'] = $templateInstructions;
                    if ($design !== null) { $layout['source'] = $scope; }
                    ++$layout['revision'];
                    $file = sprintf('%s/revision-%012d.json', $directory, $layout['revision']);
                    $temp = tempnam($directory, 'pending-');
                    try {
                        $bytes = json_encode($layout, JSON_THROW_ON_ERROR);
                        if (!$temp || file_put_contents($temp, $bytes) !== strlen($bytes) || !rename($temp, $file)) {
                            throw new RuntimeException('Could not save the local layout revision.');
                        }
                    } finally {
                        if ($temp && is_file($temp)) { unlink($temp); }
                    }
                }
            } elseif (($input['operation'] ?? '') !== 'read') {
                throw new InvalidArgumentException('Unknown layout operation.');
            }
            // An installation may give its SEO fields custom handles and localized display names.
            $seoSources = [];
            foreach ($available as $handle => $optional) {
                if (($valueTypes[$handle] ?? 'text') !== 'text' || $handle === 'title' || str_contains($handle, ':')) { continue; }
                foreach ([$handle, $labels[$handle] ?? ''] as $name) {
                    $source = match (strtolower(preg_replace('/[ _-]+/', '', trim($name)))) {
                        'seotitle', 'metatitle', 'seotitel', 'metatitel' => 'title',
                        'seodescription', 'metadescription', 'seobeschrijving', 'metabeschrijving' => 'meta_description',
                        default => null,
                    };
                    if ($source !== null) {
                        $seoSources[$handle] = $source;
                        break;
                    }
                }
            }
            return ['differentExample'=>$switchExample && $layout['source'] !== $scope, 'revision' => $layout['revision'], 'templateInstructions' => $layout['templateInstructions'] ?? '', 'rule' => $layout['fields'][$field] ?? null, 'mappedFields' => array_keys(array_filter($layout['fields'], fn ($rule) => $rule['purpose'] !== 'omit')),
                'omittedFields' => array_keys(array_filter($layout['fields'], fn ($rule) => $rule['purpose'] === 'omit')),
                'seoSources' => $seoSources,
                'requiredFields' => array_keys(array_filter($available,fn ($optional) => !$optional)),
                'fields' => $layout['fields'], 'purposes' => array_combine(array_keys($available),
                    array_map(fn ($handle) => self::purposes($handle, $type, $available[$handle],$valueTypes[$handle] ?? 'text'), array_keys($available)))];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
