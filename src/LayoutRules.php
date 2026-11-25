<?php

namespace InSpace\NovaCraft;

use InvalidArgumentException;
use RuntimeException;

final class LayoutRules
{
    /** Supported destinations are scalar text. Legacy IDs h1, title and content retain their stored meaning. */
    private static function purposes(string $handle, string $type, bool $optional = true): array
    {
        $roles = ['unmapped' => 'Keep existing content', 'h1' => 'Title', 'title' => 'SEO title (NOVA title)',
            'meta_description' => 'Meta description', 'intro' => 'Introduction', 'content' => 'Rich text',
            'image_alt' => 'Image description', 'button_text' => 'Button text', 'faq_question' => 'FAQ question',
            'faq_answer' => 'FAQ answer', 'banner' => 'Banner content', 'cta' => 'Call to action',
            'custom' => 'Custom purpose'];
        if ($optional && !in_array($handle, ['title', 'slug'], true)) {
            $roles = ['unmapped' => $roles['unmapped'], 'omit' => 'Omit this field from new pages'] + $roles;
        }
        if (preg_match('/heading|button|tab_title|question/i', $handle)) {
            return array_diff_key($roles, array_flip(['intro', 'content', 'faq_answer', 'banner', 'cta']));
        }
        if ($type === 'category') {
            $roles = array_slice($roles, 0, 5, true) + ['top_content' => 'Top category content',
                'bottom_content' => 'Bottom category content'] + $roles;
        }
        return $roles;
    }

    /** A scope is a native design and locale/store binding supplied by the CMS. */
    public static function handle(string $directory, array $scope, string $field, array $input, ?array $available = null): array
    {
        $available ??= [$field => true];
        $type = $input['contentType'] ?? null;
        if (!in_array($type, ['service', 'informative', 'category'], true)) {
            throw new InvalidArgumentException('Choose a NOVA content type.');
        }
        $directory .= '/' . hash('sha256', json_encode([$scope, $type], JSON_THROW_ON_ERROR));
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
            if ($operation === 'save' || $operation === 'saveLayout') {
                if ((string)$layout['revision'] !== ($input['revision'] ?? null)) {
                    return ['conflict' => true, 'revision' => $layout['revision']];
                }
                $changes = [$field => $input];
                if ($operation === 'saveLayout') {
                    $changes = json_decode((string)($input['changes'] ?? ''), true);
                    if (!is_array($changes) || count($changes) > count($available)) {
                        throw new InvalidArgumentException('Invalid layout changes.');
                    }
                }
                $next = $layout['fields'];
                foreach ($changes as $handle => $change) {
                    if (!isset($available[$handle]) || !is_array($change)) {
                        throw new InvalidArgumentException('A destination field is no longer available.');
                    }
                    $purpose = $change['purpose'] ?? null;
                    $instructions = $change['instructions'] ?? '';
                    $supported = is_string($purpose) && (array_key_exists($purpose, self::purposes($handle, $type, $available[$handle]))
                        || ($purpose !== 'omit' && ($next[$handle]['purpose'] ?? null) === $purpose)
                        || ($operation === 'save' && in_array($purpose, ['content', 'h1', 'title', 'meta_description'], true)));
                    if (!$supported ||
                        !is_string($instructions) || mb_strlen($instructions) > 1000) {
                        throw new InvalidArgumentException('Invalid field purpose or instructions.');
                    }
                    if ($purpose === 'unmapped') {
                        unset($next[$handle]);
                        continue;
                    }
                    $rule = ['purpose' => $purpose, 'instructions' => $purpose === 'omit' ? '' : trim($instructions)];
                    if ($purpose === 'custom') {
                        $label = $change['label'] ?? '';
                        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 160 || $rule['instructions'] === '') {
                            throw new InvalidArgumentException('A custom purpose needs a name and guidance.');
                        }
                        $rule['label'] = trim($label);
                    }
                    $next[$handle] = $rule;
                }
                if ($next !== $layout['fields'] || ($operation === 'saveLayout' && $layout['revision'] === 0)) {
                    $layout['fields'] = $next;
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
            return ['revision' => $layout['revision'], 'rule' => $layout['fields'][$field] ?? null, 'mappedFields' => array_keys(array_filter($layout['fields'], fn ($rule) => $rule['purpose'] !== 'omit')),
                'omittedFields' => array_keys(array_filter($layout['fields'], fn ($rule) => $rule['purpose'] === 'omit')),
                'fields' => $layout['fields'], 'purposes' => array_combine(array_keys($available),
                    array_map(fn ($handle) => self::purposes($handle, $type, $available[$handle]), array_keys($available)))];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
