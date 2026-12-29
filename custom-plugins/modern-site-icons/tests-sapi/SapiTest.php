<?php

declare(strict_types=1);

namespace ModernSiteIcons\TestsSapi;

use PHPUnit\Framework\TestCase;

class SapiTest extends TestCase
{
    public function test_renders_site_icon_tags_over_nginx_and_php_fpm(): void
    {
        $body = file_get_contents(getenv('SAPI_BASE_URL') . '/');
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        $headers = implode("\n", $responseHeaders);

        $this->assertStringContainsString('X-PHP-SAPI: fpm-fcgi', $headers);
        $this->assertStringContainsString('rel="icon"', (string) $body);
        $this->assertStringContainsString('site.webmanifest', (string) $body);
    }
}
