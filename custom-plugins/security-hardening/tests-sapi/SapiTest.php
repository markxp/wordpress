<?php

declare(strict_types=1);

namespace SecurityHardening\TestsSapi;

use PHPUnit\Framework\TestCase;

class SapiTest extends TestCase
{
    /**
     * @param array<int|string, string> $headers
     * @return array{0: int, 1: string, 2: string}
     */
    private function request(string $path, string $method = 'GET', array $headers = []): array
    {
        $httpOptions = [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 10,
        ];
        if ($headers !== []) {
            $formatted = [];
            foreach ($headers as $key => $value) {
                $formatted[] = is_int($key) ? $value : "{$key}: {$value}";
            }
            $httpOptions['header'] = implode("\r\n", $formatted) . "\r\n";
        }

        $ctx = stream_context_create(['http' => $httpOptions]);
        $body = file_get_contents(getenv('SAPI_BASE_URL') . $path, false, $ctx);
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        preg_match('/HTTP\/\S+\s+(\d{3})/', $responseHeaders[0] ?? '', $m);

        return [(int) ($m[1] ?? 0), implode("\n", $responseHeaders), (string) $body];
    }

    public function test_enforces_rest_feed_and_author_404_over_nginx_and_php_fpm(): void
    {
        [$restStatus, $restHeaders, $restBody] = $this->request('/wp-json/wp/v2/users?scenario=rest');
        $this->assertSame(401, $restStatus, "Unexpected body: {$restBody}");
        $this->assertStringContainsString('X-PHP-SAPI: fpm-fcgi', $restHeaders);
        $this->assertSame('rest_cannot_access', $restBody);

        [$feedStatus] = $this->request('/?scenario=feed');
        $this->assertSame(404, $feedStatus);

        [$authorStatus] = $this->request('/?scenario=author');
        $this->assertSame(404, $authorStatus);
    }

    public function test_enforces_rest_options_method_overrides_and_route_boundaries(): void
    {
        $restHeaders = ['X-Sapi-Scenario' => 'rest'];

        [$usersOptionsStatus, , $usersOptionsBody] = $this->request('/wp-json/wp/v2/users', 'OPTIONS', $restHeaders);
        $this->assertSame(401, $usersOptionsStatus);
        $this->assertSame('rest_cannot_access', $usersOptionsBody);

        [$postsOptionsStatus, , $postsOptionsBody] = $this->request('/wp-json/wp/v2/posts', 'OPTIONS', $restHeaders);
        $this->assertSame(200, $postsOptionsStatus);
        $this->assertSame('allowed', $postsOptionsBody);

        [$usersOverrideStatus, , $usersOverrideBody] = $this->request('/wp-json/wp/v2/users?_method=GET', 'OPTIONS', $restHeaders);
        $this->assertSame(401, $usersOverrideStatus);
        $this->assertSame('rest_cannot_access', $usersOverrideBody);

        [$batchOverrideStatus, , $batchOverrideBody] = $this->request(
            '/wp-json/batch/v1',
            'OPTIONS',
            [
                'X-Sapi-Scenario' => 'rest',
                'X-HTTP-Method-Override' => 'POST',
            ],
        );
        $this->assertSame(401, $batchOverrideStatus);
        $this->assertSame('rest_cannot_access', $batchOverrideBody);

        [$postsMethodOverrideStatus, , $postsMethodOverrideBody] = $this->request('/wp-json/wp/v2/posts?_method=POST', 'GET', $restHeaders);
        $this->assertSame(401, $postsMethodOverrideStatus);
        $this->assertSame('rest_cannot_access', $postsMethodOverrideBody);

        [$prefixCollisionStatus, , $prefixCollisionBody] = $this->request('/wp-json/wp/v2/posts-evil', 'GET', $restHeaders);
        $this->assertSame(401, $prefixCollisionStatus);
        $this->assertSame('rest_cannot_access', $prefixCollisionBody);
    }

    public function test_blocks_embed_jsonp_mangled_query_keys_and_author_name(): void
    {
        $initHeaders = ['X-Sapi-Scenario' => 'init'];
        $restHeaders = ['X-Sapi-Scenario' => 'rest'];

        [$embedInitStatus] = $this->request('/wp-json/wp/v2/posts?_embed=author', 'GET', $initHeaders);
        $this->assertSame(403, $embedInitStatus);

        [$embedRestStatus, , $embedRestBody] = $this->request('/wp-json/wp/v2/posts?_embed=author', 'GET', $restHeaders);
        $this->assertSame(401, $embedRestStatus);
        $this->assertSame('rest_cannot_access', $embedRestBody);

        [$jsonpInitStatus] = $this->request('/wp-json/wp/v2/posts?_jsonp=cb', 'GET', $initHeaders);
        $this->assertSame(403, $jsonpInitStatus);

        [$jsonpRestStatus, , $jsonpRestBody] = $this->request('/wp-json/wp/v2/posts?_jsonp=cb', 'GET', $restHeaders);
        $this->assertSame(401, $jsonpRestStatus);
        $this->assertSame('rest_cannot_access', $jsonpRestBody);

        foreach ([
            '/?.method=POST',
            '/?_meth%6fd=POST',
            '/?rest.route=/wp/v2/users',
            '/?_em%62ed=1',
        ] as $mangledPath) {
            [$mangledStatus] = $this->request($mangledPath, 'GET', $initHeaders);
            $this->assertSame(400, $mangledStatus, "Expected 400 for {$mangledPath}");
        }

        [$benignStatus, , $benignBody] = $this->request('/?s=hello+world', 'GET', $initHeaders);
        $this->assertSame(200, $benignStatus);
        $this->assertSame('allowed', $benignBody);

        [$authorNameStatus] = $this->request('/?author_name=admin', 'GET', $initHeaders);
        $this->assertSame(404, $authorNameStatus);

        [$sitemapUsersStatus] = $this->request('/?sitemap=users', 'GET', $initHeaders);
        $this->assertSame(404, $sitemapUsersStatus);

        [$sitemapPostsStatus, , $sitemapPostsBody] = $this->request('/?sitemap=posts', 'GET', $initHeaders);
        $this->assertSame(200, $sitemapPostsStatus);
        $this->assertSame('allowed', $sitemapPostsBody);
    }

    public function test_enforces_sitemap_oembed_headers_xmlrpc_and_app_passwords_filters(): void
    {
        [$usersSitemapStatus, , $usersSitemapBody] = $this->request('/?scenario=sitemap&provider=users');
        $this->assertSame(200, $usersSitemapStatus);
        $this->assertSame(['allowed' => false], json_decode($usersSitemapBody, true));

        [$postsSitemapStatus, , $postsSitemapBody] = $this->request('/?scenario=sitemap&provider=posts');
        $this->assertSame(200, $postsSitemapStatus);
        $this->assertSame(['allowed' => true], json_decode($postsSitemapBody, true));

        [$oembedStatus, , $oembedBody] = $this->request('/?scenario=oembed');
        $this->assertSame(200, $oembedStatus);
        $oembedData = json_decode($oembedBody, true);
        $this->assertIsArray($oembedData);
        $this->assertArrayNotHasKey('author_name', $oembedData);
        $this->assertArrayNotHasKey('author_url', $oembedData);
        $this->assertSame('Hello World', $oembedData['title']);

        [$headersStatus, , $headersBody] = $this->request('/?scenario=headers');
        $this->assertSame(200, $headersStatus);
        $filteredHeaders = json_decode($headersBody, true);
        $this->assertIsArray($filteredHeaders);
        $this->assertArrayNotHasKey('X-Pingback', $filteredHeaders);
        $this->assertArrayNotHasKey('x-pingback', $filteredHeaders);
        $this->assertSame('text/html; charset=UTF-8', $filteredHeaders['Content-Type']);

        [$xmlrpcStatus, , $xmlrpcBody] = $this->request('/?scenario=xmlrpc');
        $this->assertSame(200, $xmlrpcStatus);
        $this->assertSame(['enabled' => false, 'methods' => []], json_decode($xmlrpcBody, true));

        [$appPasswordsStatus, , $appPasswordsBody] = $this->request('/?scenario=app_passwords');
        $this->assertSame(200, $appPasswordsStatus);
        $this->assertSame(['available' => false], json_decode($appPasswordsBody, true));
    }
}
