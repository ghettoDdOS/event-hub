<?php

declare(strict_types=1);

namespace EventHub\Content;

final class RichText extends \CBXSanitizer
{
    public function __construct()
    {
        parent::__construct();
        $this->DelAllTags();
        $this->AddTags([
            'p' => [], 'br' => [], 'strong' => [], 'em' => [],
            'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [], 'a' => ['href'],
        ]);
        $this->ApplyDoubleEncode(false);
        $this->DeleteSanitizedTags(true);
    }

    /** @param array<int, string> $arAttr */
    protected function IsValidAttr(&$arAttr): bool
    {
        if (strtolower($arAttr[1] ?? '') !== 'href') {
            return false;
        }
        $url = $this->Decode($arAttr[3] ?? '');
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', rawurldecode($url))) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (($parts['scheme'] ?? '') === 'https') {
            return isset($parts['host']) && filter_var($url, FILTER_VALIDATE_URL) !== false;
        }
        if (($parts['scheme'] ?? '') === 'mailto') {
            return !isset($parts['query']) && !isset($parts['fragment'])
                && filter_var($parts['path'] ?? '', FILTER_VALIDATE_EMAIL) !== false;
        }

        return false;
    }
}
