<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

final class AdminHttp
{
    private array $cookies = [];

    public function login(string $login, string $password): void
    {
        $page = $this->request('/bitrix/admin/');
        $this->request('/bitrix/admin/', [
            'AUTH_FORM' => 'Y',
            'TYPE' => 'AUTH',
            'USER_LOGIN' => $login,
            'USER_PASSWORD' => $password,
            'Login' => 'Y',
            'sessid' => self::csrf($page),
        ]);
        $page = $this->request('/bitrix/admin/');
        if (self::input($page, 'USER_LOGIN') !== null) {
            throw new \RuntimeException('Compatibility HTTP login failed; credentials and response withheld');
        }
    }

    public function request(string $path, ?array $fields = null, int $redirects = 0): string
    {
        if (class_exists(\EventHub\Content\ContentLock::class)) {
            \EventHub\Content\ContentLock::finish();
        }
        if (!str_starts_with($path, '/bitrix/admin/')) {
            throw new \InvalidArgumentException('Compatibility HTTP client is restricted to the CMS administrator');
        }
        $headers = ['Host: ' . getenv('CMS_HOST')];
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(
                static fn(string $name, string $value): string => $name . '=' . $value,
                array_keys($this->cookies),
                $this->cookies,
            ));
        }
        if ($fields !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $fields === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $fields === null ? '' : http_build_query($fields),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 15,
        ]]);
        $body = file_get_contents('http://cms-web:8080' . $path, false, $context);
        $location = null;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^Set-Cookie: ([^=;]+)=([^;]*)/i', $header, $match)) {
                $this->cookies[$match[1]] = $match[2];
            }
            if (stripos($header, 'Location: ') === 0) {
                $location = substr($header, 10);
            }
        }
        if (!is_string($body) || !preg_match('/^HTTP\/\S+ [23]\d\d\b/', $http_response_header[0] ?? '')) {
            throw new \RuntimeException('Compatibility HTTP request failed; session and response withheld');
        }
        if ($location !== null) {
            $target = parse_url($location);
            if ($target === false
                || isset($target['host']) && $target['host'] !== getenv('CMS_HOST')) {
                throw new \RuntimeException('Compatibility HTTP redirect host rejected; response withheld');
            }
            $next = $target['path'] ?? '';
            if (!str_starts_with($next, '/')) {
                $next = '/bitrix/admin/' . $next;
            }
            $next .= isset($target['query']) ? '?' . $target['query'] : '';
            if ($redirects >= 5 || !str_starts_with($next, '/bitrix/admin/')) {
                throw new \RuntimeException('Compatibility HTTP redirect rejected; response withheld');
            }

            return $this->request($next, null, $redirects + 1);
        }

        return $body;
    }

    public static function input(string $html, string $name): ?string
    {
        if ($html === '') {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
            foreach ($document->getElementsByTagName('input') as $input) {
                if ($input->getAttribute('name') === $name) {
                    return $input->getAttribute('value');
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return null;
    }

    public static function csrf(string $html): string
    {
        $input = self::input($html, 'sessid');
        if ($input !== null) {
            return $input;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
            foreach ($document->getElementsByTagName('a') as $link) {
                $query = parse_url($link->getAttribute('href'), PHP_URL_QUERY);
                if (is_string($query)) {
                    parse_str($query, $parameters);
                    if (isset($parameters['sessid']) && is_string($parameters['sessid'])) {
                        return $parameters['sessid'];
                    }
                }
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        throw new \RuntimeException('Compatibility page has no CSRF context; response withheld');
    }

}
