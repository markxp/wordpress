<?php

declare(strict_types=1);

namespace Tests\Sapi;

use PHPUnit\Framework\TestCase;

class BedrockStackSapiTest extends TestCase
{
    /**
     * @param array<int|string, string> $headers
     * @return array{0: int, 1: string, 2: string}
     */
    private function request(string $path, string $method = 'GET', array $headers = []): array
    {
        $baseUrl = rtrim((string) (getenv('SAPI_STACK_BASE_URL') ?: 'http://127.0.0.2:18080'), '/');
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
        $body = file_get_contents($baseUrl . $path, false, $ctx);
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        preg_match('/HTTP\/\S+\s+(\d{3})/', $responseHeaders[0] ?? '', $m);

        return [(int) ($m[1] ?? 0), implode("\n", $responseHeaders), (string) $body];
    }

    public function test_bedrock_homepage_renders_with_custom_plugins_active(): void
    {
        [$status, $headers, $body] = $this->request('/');

        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('X-Pingback:', $headers);
        $this->assertStringContainsString('<meta name="description"', $body);
    }

    public function test_public_rest_posts_endpoint_remains_accessible_and_feeds_are_blocked(): void
    {
        [$postsStatus, , $postsBody] = $this->request('/wp-json/wp/v2/posts');
        $this->assertSame(200, $postsStatus, $postsBody);
        $posts = json_decode($postsBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($posts);
        $this->assertNotEmpty($posts);
        $this->assertSame('Hello World', $posts[0]['title']['rendered'] ?? null);

        [$feedStatus] = $this->request('/feed/');
        $this->assertSame(404, $feedStatus);
    }

    public function test_security_hardening_blocks_anonymous_rest_users_endpoint(): void
    {
        [$status] = $this->request('/wp-json/wp/v2/users');

        $this->assertContains($status, [401, 403]);
    }

    public function test_reader_stack_rejects_anonymous_rest_comments_post(): void
    {
        [$status] = $this->request('/wp-json/wp/v2/comments', 'POST');

        $this->assertContains($status, [401, 403, 404, 405]);
    }

    public function test_security_hardening_blocks_rest_options_method_overrides_and_route_collisions(): void
    {
        [$optionsUsersStatus] = $this->request('/wp-json/wp/v2/users', 'OPTIONS');
        $this->assertSame(401, $optionsUsersStatus);

        [$optionsUsersMethodStatus] = $this->request('/wp-json/wp/v2/users?_method=GET', 'OPTIONS');
        $this->assertSame(401, $optionsUsersMethodStatus);

        [$optionsBatchOverrideStatus] = $this->request(
            '/wp-json/batch/v1',
            'OPTIONS',
            ['X-HTTP-Method-Override' => 'POST'],
        );
        $this->assertSame(401, $optionsBatchOverrideStatus);

        [$postsMethodOverrideStatus] = $this->request('/wp-json/wp/v2/posts?_method=POST');
        $this->assertSame(401, $postsMethodOverrideStatus);

        [$postsEvilStatus] = $this->request('/wp-json/wp/v2/posts-evil');
        $this->assertSame(401, $postsEvilStatus);
    }

    public function test_security_hardening_blocks_embed_jsonp_author_name_and_mangled_query_keys(): void
    {
        [$embedStatus] = $this->request('/wp-json/wp/v2/posts?_embed=author');
        $this->assertSame(403, $embedStatus);

        [$jsonpStatus] = $this->request('/wp-json/wp/v2/posts?_jsonp=cb');
        $this->assertSame(403, $jsonpStatus);

        [$authorNameStatus] = $this->request('/?author_name=admin');
        $this->assertSame(404, $authorNameStatus);

        [$mangledMethodStatus] = $this->request('/?.method=POST');
        $this->assertSame(400, $mangledMethodStatus);

        [$mangledRestRouteStatus] = $this->request('/?rest.route=/wp/v2/users');
        $this->assertSame(400, $mangledRestRouteStatus);

        [$benignSearchStatus] = $this->request('/?s=hello+world');
        $this->assertSame(200, $benignSearchStatus);
    }

    public function test_security_hardening_disables_users_sitemap_while_preserving_sitemap_index_and_embeds(): void
    {
        [$usersSitemapXmlStatus] = $this->request('/wp-sitemap-users-1.xml');
        $this->assertSame(404, $usersSitemapXmlStatus);

        [$usersSitemapQueryStatus] = $this->request('/?sitemap=users');
        $this->assertSame(404, $usersSitemapQueryStatus);

        [$sitemapIndexStatus, , $sitemapIndexBody] = $this->request('/wp-sitemap.xml');
        $this->assertSame(200, $sitemapIndexStatus);
        $this->assertStringNotContainsString('wp-sitemap-users', $sitemapIndexBody);

        [$embedPageStatus] = $this->request('/hello-world/embed/');
        $this->assertSame(200, $embedPageStatus);
    }
}
