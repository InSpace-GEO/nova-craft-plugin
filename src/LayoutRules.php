<?php

namespace InSpace\NovaCraft;

use InvalidArgumentException;
use RuntimeException;

final class LayoutRules
{
    /** A scope is a native design and locale/store binding supplied by the CMS. */
    public static function handle(string $directory, array $scope, string $field, array $input): array
    {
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
            if (($input['operation'] ?? '') === 'save') {
                $purpose = $input['purpose'] ?? null;
                $instructions = $input['instructions'] ?? '';
                if (!in_array($purpose, ['h1', 'title', 'content', 'meta_description', 'unmapped'], true) ||
                    !is_string($instructions) || mb_strlen($instructions) > 1000) {
                    throw new InvalidArgumentException('Choose a field purpose and keep instructions within 1000 characters.');
                }
                if ((string)$layout['revision'] !== ($input['revision'] ?? null)) {
                    return ['conflict' => true, 'revision' => $layout['revision']];
                }
                $rule = $purpose === 'unmapped' ? null : ['purpose' => $purpose, 'instructions' => trim($instructions)];
                if (($layout['fields'][$field] ?? null) !== $rule) {
                    if ($rule === null) {
                        unset($layout['fields'][$field]);
                    } else {
                        $layout['fields'][$field] = $rule;
                    }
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
            return ['revision' => $layout['revision'], 'rule' => $layout['fields'][$field] ?? null, 'mappedFields' => array_keys($layout['fields'])];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
