<?php

namespace InSpace\NovaCraft;

final class PublicationPolicy
{
    /** Resolve delivery intent before translating it into a CMS-native state. */
    public static function resolve(array $content, string $configured, string $existing = ''): string
    {
        $url = $content['url'] ?? '';
        $path = is_string($url) ? parse_url($url, PHP_URL_PATH) : null;
        $demo = is_string($path) && preg_match(
            '#/(?:lorem-ipsum-demo-informative|lorem-ipsum-demo-service|lorem-ipsum-demo-category)(?:/|$)#i',
            rawurldecode($path)
        ) === 1;
        if (!array_key_exists('publication_status', $content)) {
            return $demo ? 'draft' : $configured;
        }
        $intent = $content['publication_status'];
        if (!in_array($intent, ['draft', 'publish'], true)) {
            return 'unsupported';
        }
        if ($existing !== '' && ($demo || $intent === 'draft')) {
            return $existing;
        }
        return $demo ? 'draft' : $intent;
    }
}
