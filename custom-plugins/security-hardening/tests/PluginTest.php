<?php

declare(strict_types=1);

namespace SecurityHardening\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use SecurityHardening\Plugin;
use Tests\TestCase;
use WP_Error;

class PluginTest extends TestCase
{
    public function test_hooks_registered_on_instantiation(): void
    {
        Functions\when('is_admin')->justReturn(false);

        Actions\expectAdded('init')->once();
        Filters\expectAdded('rest_authentication_errors')->once();
        Actions\expectAdded('do_feed')->once();
        Actions\expectAdded('do_feed_rss2')->once();
        Filters\expectAdded('request')->once();
        Actions\expectAdded('template_redirect')->once();
        Filters\expectAdded('wp_sitemaps_add_provider')->once()->with(Mockery::type('array'), 9999, 2);
        Filters\expectAdded('oembed_response_data')->once()->with(Mockery::type('array'), 9999);
        Filters\expectAdded('pings_open')->once();
        Actions\expectAdded('pre_trackback_post')->once();
        Filters\expectAdded('xmlrpc_enabled')->once()->with('__return_false', 9999);
        Filters\expectAdded('xmlrpc_methods')->once()->with('__return_empty_array', 9999);
        Filters\expectAdded('wp_headers')->once()->with(Mockery::type('array'), 9999);
        Filters\expectAdded('wp_is_application_passwords_available')->once()->with('__return_false', 9999);
        Filters\expectAdded('the_generator')->once();
        Filters\expectAdded('style_loader_src')->once();
        Filters\expectAdded('script_loader_src')->once();

        Actions\expectRemoved('wp_head')->with('feed_links', 2);
        Actions\expectRemoved('wp_head')->with('feed_links_extra', 3);
        Actions\expectRemoved('wp_head')->with('wp_generator');

        $plugin = new Plugin();
        $this->assertInstanceOf(Plugin::class, $plugin);
    }

    public function test_admin_hooks_registered_when_is_admin(): void
    {
        Functions\when('is_admin')->justReturn(true);
        Functions\when('plugin_basename')->justReturn('security-hardening/security-hardening.php');

        Actions\expectAdded('admin_menu')->once();
        Filters\expectAdded('plugin_action_links_security-hardening/security-hardening.php')->once();
        Actions\expectAdded('after_plugin_row_security-hardening/security-hardening.php')->once();

        $plugin = new Plugin();
        $this->assertInstanceOf(Plugin::class, $plugin);
    }

    public function test_block_author_query_vars_strips_author_for_guests(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);

        $plugin = new Plugin();
        $vars = ['author' => '1', 'author_name' => 'admin', 'p' => '123'];
        $filtered = $plugin->block_author_query_vars($vars);

        $this->assertArrayNotHasKey('author', $filtered);
        $this->assertArrayNotHasKey('author_name', $filtered);
        $this->assertSame(['p' => '123'], $filtered);
    }

    public function test_block_author_query_vars_dies_on_pretty_permalink_trackback_for_guests(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\expect('wp_die')
            ->once()
            ->with(
                'Trackbacks are disabled on this site.',
                'Forbidden',
                ['response' => 403],
            );

        $plugin = new Plugin();
        $plugin->block_author_query_vars(['name' => 'post-slug', 'tb' => '1']);
        $this->assertTrue(true);
    }

    public function test_block_trackback_execution_dies_with_403(): void
    {
        Functions\expect('wp_die')
            ->once()
            ->with(
                'Trackbacks are disabled on this site.',
                'Forbidden',
                ['response' => 403],
            );

        $plugin = new Plugin();
        $plugin->block_trackback_execution();
        $this->assertTrue(true);
    }

    public function test_block_author_query_vars_retains_author_for_logged_in_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(true);

        $plugin = new Plugin();
        $vars = ['author' => '1', 'p' => '123'];
        $filtered = $plugin->block_author_query_vars($vars);

        $this->assertSame($vars, $filtered);
    }

    public function test_remove_wp_ver_from_assets_hashes_core_version_string(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.8.0');
        Functions\when('wp_salt')->justReturn('test-nonce-salt');
        Functions\when('remove_query_arg')->alias(function ($key, $url) {
            return preg_replace('/([?&])' . preg_quote($key, '/') . '=[^&]*(&?)/', '', $url);
        });
        Functions\when('add_query_arg')->alias(function ($key, $val, $url) {
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . $key . '=' . $val;
        });

        $plugin = new Plugin();
        $src = 'https://example.com/wp-includes/css/dist/block-library/style.min.css?ver=6.8.0';
        $cleaned = $plugin->remove_wp_ver_from_assets($src);

        $this->assertStringNotContainsString('ver=6.8.0', $cleaned);
        $this->assertMatchesRegularExpression('/\?ver=[a-f0-9]{8}$/', $cleaned);

        // Plugin and third-party versions are left untouched
        $pluginSrc = 'https://example.com/app/plugins/custom/app.js?ver=1.2.3';
        $this->assertSame($pluginSrc, $plugin->remove_wp_ver_from_assets($pluginSrc));
    }

    public function test_remove_wp_ver_from_assets_handles_empty_or_non_string_inputs(): void
    {
        $plugin = new Plugin();
        $this->assertSame('', $plugin->remove_wp_ver_from_assets(''));
        $this->assertNull($plugin->remove_wp_ver_from_assets(null));
        $this->assertFalse($plugin->remove_wp_ver_from_assets(false));
    }

    public function test_remove_wp_ver_from_assets_ignores_assets_without_version_query_param(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.8.0');

        $plugin = new Plugin();
        $srcNoVer = 'https://example.com/wp-includes/css/dist/style.min.css';
        $this->assertSame($srcNoVer, $plugin->remove_wp_ver_from_assets($srcNoVer));
    }

    public function test_remove_wp_ver_from_assets_falls_back_to_nonce_salt_constant(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.8.0');
        // wp_salt returns empty string so fallback to NONCE_SALT constant occurs
        Functions\when('wp_salt')->justReturn('');
        Functions\when('remove_query_arg')->alias(function ($key, $url) {
            return preg_replace('/([?&])' . preg_quote($key, '/') . '=[^&]*(&?)/', '', $url);
        });
        Functions\when('add_query_arg')->alias(function ($key, $val, $url) {
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . $key . '=' . $val;
        });

        $plugin = new Plugin();
        $src = 'https://example.com/wp-includes/style.css?ver=6.8.0';
        $cleaned = $plugin->remove_wp_ver_from_assets($src);

        $this->assertStringNotContainsString('ver=6.8.0', $cleaned);
        $this->assertMatchesRegularExpression('/\?ver=[a-f0-9]{8}$/', $cleaned);
    }

    public function test_remove_wp_ver_from_assets_preserves_other_query_parameters(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.8.0');
        Functions\when('wp_salt')->justReturn('test-salt');
        Functions\when('remove_query_arg')->alias(function ($key, $url) {
            $url = preg_replace('/([?&])' . preg_quote($key, '/') . '=[^&]*(&?)/', '$1', $url);
            return rtrim(rtrim($url, '&'), '?');
        });
        Functions\when('add_query_arg')->alias(function ($key, $val, $url) {
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . $key . '=' . $val;
        });

        $plugin = new Plugin();
        $src = 'https://example.com/wp-includes/style.css?media=all&ver=6.8.0&debug=true';
        $cleaned = $plugin->remove_wp_ver_from_assets($src);

        $this->assertStringNotContainsString('ver=6.8.0', $cleaned);
        $this->assertStringContainsString('media=all', $cleaned);
        $this->assertStringContainsString('debug=true', $cleaned);
        $this->assertMatchesRegularExpression('/&ver=[a-f0-9]{8}/', $cleaned);
    }

    public function test_remove_wp_ver_from_assets_avoids_prefix_and_param_name_collisions_and_handles_fragments(): void
    {
        Functions\when('get_bloginfo')->justReturn('6.8');
        Functions\when('wp_salt')->justReturn('test-salt');
        Functions\when('remove_query_arg')->alias(function ($key, $url) {
            return preg_replace('/([?&])' . preg_quote($key, '/') . '=[^&#]*(&?)/', '', $url);
        });
        Functions\when('add_query_arg')->alias(function ($key, $val, $url) {
            if (str_contains($url, '#')) {
                [$base, $frag] = explode('#', $url, 2);
                $sep = str_contains($base, '?') ? '&' : '?';
                return $base . $sep . $key . '=' . $val . '#' . $frag;
            }
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . $key . '=' . $val;
        });

        $plugin = new Plugin();

        // 1. Plugin version '6.8.2' must NOT match when core version is '6.8'
        $pluginPatchVer = 'https://example.com/app/plugins/foo/app.js?ver=6.8.2';
        $this->assertSame($pluginPatchVer, $plugin->remove_wp_ver_from_assets($pluginPatchVer));

        // 2. Query parameter ending in 'ver=' ('?server=6.8') must NOT match 'ver=6.8'
        $paramCollision = 'https://example.com/app/plugins/foo/app.js?server=6.8';
        $this->assertSame($paramCollision, $plugin->remove_wp_ver_from_assets($paramCollision));

        // 3. Exact core version followed by URL fragment ('?ver=6.8#icon') MUST be hashed
        $withFragment = 'https://example.com/wp-includes/images/sprite.svg?ver=6.8#icon';
        $cleanedFragment = $plugin->remove_wp_ver_from_assets($withFragment);
        $this->assertMatchesRegularExpression('/\?ver=[a-f0-9]{8}#icon$/', $cleanedFragment);
    }

    public function test_remove_wp_ver_from_assets_memoizes_version_and_hash_across_multiple_assets(): void
    {
        Functions\expect('get_bloginfo')->once()->with('version')->andReturn('6.8.0');
        Functions\expect('wp_salt')->once()->with('nonce')->andReturn('memoized-salt');
        Functions\when('remove_query_arg')->alias(function ($key, $url) {
            return preg_replace('/([?&])' . preg_quote($key, '/') . '=[^&]*(&?)/', '', $url);
        });
        Functions\when('add_query_arg')->alias(function ($key, $val, $url) {
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . $key . '=' . $val;
        });

        $plugin = new Plugin();
        $first = $plugin->remove_wp_ver_from_assets('https://example.com/wp-includes/a.css?ver=6.8.0');
        $second = $plugin->remove_wp_ver_from_assets('https://example.com/wp-includes/b.js?ver=6.8.0');

        $this->assertMatchesRegularExpression('/\?ver=[a-f0-9]{8}$/', $first);
        $this->assertMatchesRegularExpression('/\?ver=[a-f0-9]{8}$/', $second);
    }

    public function test_restrict_rest_api_allows_logged_in_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(true);

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertNull($result);
    }

    public function test_restrict_rest_api_blocks_anonymous_write_methods(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('rest_cannot_access', $result->get_error_code());

        unset($_SERVER['REQUEST_METHOD']);
    }

    public function test_restrict_rest_api_allows_whitelisted_get_routes(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->justReturn('/wp-json/wp/v2/posts');
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertNull($result);

        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    public function test_restrict_rest_api_supports_custom_filter_prefixes(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->justReturn('/wp-json/my-custom/v1/items');
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');
        Filters\expectApplied('security_hardening_allowed_rest_prefixes')
            ->once()
            ->andReturn(['/wp/v2/posts', '/my-custom/v1']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/my-custom/v1/items';

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertNull($result);

        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    public function test_restrict_rest_api_blocks_sensitive_endpoints_like_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->justReturn('/wp-json/wp/v2/users');
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users';

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('rest_cannot_access', $result->get_error_code());

        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    public function test_block_query_parameter_bypasses_dies_on_rest_route(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        $_GET['rest_route'] = '/wp/v2/users';

        Functions\expect('wp_die')
            ->once()
            ->with(
                'Direct rest_route query parameter access is disabled for security.',
                'Bad Request',
                ['response' => 400],
            );

        $plugin = new Plugin();
        $plugin->block_query_parameter_bypasses();
        $this->assertTrue(true);

        unset($_GET['rest_route']);
    }

    public function test_restrict_rest_api_allows_options_on_whitelisted_route(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertNull($result);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedOptionsRouteProvider(): array
    {
        return [
            'users endpoint' => ['/wp-json/wp/v2/users'],
            'batch endpoint' => ['/wp-json/batch/v1'],
        ];
    }

    #[DataProvider('blockedOptionsRouteProvider')]
    public function test_restrict_rest_api_blocks_options_on_non_whitelisted_routes(string $requestUri): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        $_SERVER['REQUEST_URI'] = $requestUri;

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertInstanceOf(WP_Error::class, $result);
            $this->assertSame('rest_cannot_access', $result->get_error_code());
            $this->assertSame(401, $result->get_error_data()['status']);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function methodOverrideProvider(): array
    {
        return [
            'OPTIONS with GET _method' => ['OPTIONS', 'get'],
            'OPTIONS with POST _method' => ['OPTIONS', 'post'],
            'OPTIONS with X-HTTP-Method-Override header' => ['OPTIONS', 'header'],
            'GET with GET _method' => ['GET', 'get'],
            'GET with POST _method' => ['GET', 'post'],
            'GET with X-HTTP-Method-Override header' => ['GET', 'header'],
        ];
    }

    #[DataProvider('methodOverrideProvider')]
    public function test_restrict_rest_api_blocks_method_overrides_for_anonymous_requests(
        string $method,
        string $overrideSource,
    ): void {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';

        if ($overrideSource === 'get') {
            $_GET['_method'] = 'POST';
        } elseif ($overrideSource === 'post') {
            $_POST['_method'] = 'DELETE';
        } else {
            $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'POST';
        }

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertInstanceOf(WP_Error::class, $result);
            $this->assertSame('rest_cannot_access', $result->get_error_code());
            $this->assertSame(401, $result->get_error_data()['status']);
        } finally {
            unset(
                $_SERVER['REQUEST_METHOD'],
                $_SERVER['REQUEST_URI'],
                $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'],
                $_GET['_method'],
                $_POST['_method'],
            );
        }
    }

    public function test_restrict_rest_api_allows_method_overrides_for_logged_in_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(true);

        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'POST';
        $_GET['_method'] = 'DELETE';
        $_POST['_method'] = 'PUT';

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertNull($result);
        } finally {
            unset(
                $_SERVER['REQUEST_METHOD'],
                $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'],
                $_GET['_method'],
                $_POST['_method'],
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function restrictedRestParamProvider(): array
    {
        return [
            'GET bare _embed' => ['get', '_embed', ''],
            'GET _embed=author' => ['get', '_embed', 'author'],
            'POST _embed' => ['post', '_embed', 'author'],
            'GET _jsonp' => ['get', '_jsonp', 'cb'],
            'POST _jsonp' => ['post', '_jsonp', 'cb'],
        ];
    }

    #[DataProvider('restrictedRestParamProvider')]
    public function test_restrict_rest_api_blocks_embed_and_jsonp_for_anonymous_requests(
        string $source,
        string $param,
        string $value,
    ): void {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
        if ($source === 'get') {
            $_GET[$param] = $value;
        } else {
            $_POST[$param] = $value;
        }

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertInstanceOf(WP_Error::class, $result);
            $this->assertSame('rest_cannot_access', $result->get_error_code());
            $this->assertSame(401, $result->get_error_data()['status']);
        } finally {
            unset(
                $_SERVER['REQUEST_METHOD'],
                $_SERVER['REQUEST_URI'],
                $_GET[$param],
                $_POST[$param],
            );
        }
    }

    public function test_restrict_rest_api_allows_embed_and_jsonp_for_logged_in_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(true);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['_embed'] = 'author';
        $_GET['_jsonp'] = 'cb';

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertNull($result);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_GET['_embed'], $_GET['_jsonp']);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blockedNormalizedRouteProvider(): array
    {
        return [
            'prefix collision posts-evil' => ['/wp-json/wp/v2/posts-evil'],
            'prefix collision types-extra' => ['/wp-json/wp/v2/types-extra'],
            'literal dot-dot traversal' => ['/wp-json/wp/v2/posts/../users'],
            'single-encoded dot-dot traversal' => ['/wp-json/wp/v2/posts/%2e%2e/users'],
            'double-encoded dot-dot traversal' => ['/wp-json/wp/v2/posts/%252e%252e/users'],
            'single-dot path segment' => ['/wp-json/wp/v2/posts/./users'],
            'encoded null byte' => ['/wp-json/wp/v2/posts/%00'],
            'encoded backslash' => ['/wp-json/wp/v2/posts%5c..%5cusers'],
            'rest prefix collision wp-json-extra' => ['/wp-json-extra/wp/v2/posts'],
        ];
    }

    #[DataProvider('blockedNormalizedRouteProvider')]
    public function test_restrict_rest_api_blocks_prefix_boundary_and_normalization_bypasses(string $requestUri): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $requestUri;

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertInstanceOf(WP_Error::class, $result);
            $this->assertSame('rest_cannot_access', $result->get_error_code());
            $this->assertSame(401, $result->get_error_data()['status']);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowedNormalizedRouteProvider(): array
    {
        return [
            'single post item' => ['/wp-json/wp/v2/posts/123'],
            'trailing slash' => ['/wp-json/wp/v2/posts/'],
            'repeated slashes' => ['/wp-json//wp//v2//posts'],
        ];
    }

    #[DataProvider('allowedNormalizedRouteProvider')]
    public function test_restrict_rest_api_allows_normalized_whitelisted_routes(string $requestUri): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $component = -1) => parse_url($url, $component));
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $requestUri;

        try {
            $plugin = new Plugin();
            $result = $plugin->restrict_rest_api(null);

            $this->assertNull($result);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
        }
    }

    public function test_restrict_rest_api_uses_and_normalizes_wp_query_vars_rest_route(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $previousWp = $GLOBALS['wp'] ?? null;

        try {
            $plugin = new Plugin();

            $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '//wp//v2//posts']];
            $this->assertNull($plugin->restrict_rest_api(null));

            $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/wp/v2/posts-evil']];
            $blocked = $plugin->restrict_rest_api(null);
            $this->assertInstanceOf(WP_Error::class, $blocked);
            $this->assertSame(401, $blocked->get_error_data()['status']);

            $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/wp/v2/posts/%252e%252e/users']];
            $doubleEncoded = $plugin->restrict_rest_api(null);
            $this->assertInstanceOf(WP_Error::class, $doubleEncoded);
            $this->assertSame(401, $doubleEncoded->get_error_data()['status']);
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
            if ($previousWp === null) {
                unset($GLOBALS['wp']);
            } else {
                $GLOBALS['wp'] = $previousWp;
            }
        }
    }

    public function test_restrict_rest_api_allows_head_requests_to_whitelisted_routes(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\when('wp_parse_url')->justReturn('/wp-json/wp/v2/pages');
        Functions\when('rest_get_url_prefix')->justReturn('wp-json');
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/pages';

        $plugin = new Plugin();
        $result = $plugin->restrict_rest_api(null);

        $this->assertNull($result);

        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
    }

    public function test_block_query_parameter_bypasses_dies_on_trackback_parameter(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        $_POST['tb'] = '1';

        Functions\expect('wp_die')
            ->once()
            ->with(
                'Trackbacks are disabled on this site.',
                'Forbidden',
                ['response' => 403],
            );

        $plugin = new Plugin();
        $plugin->block_query_parameter_bypasses();
        $this->assertTrue(true);

        unset($_POST['tb']);
    }

    public function test_block_query_parameter_bypasses_allows_all_for_logged_in_users(): void
    {
        Functions\when('is_user_logged_in')->justReturn(true);
        $_SERVER['QUERY_STRING'] = '.method=POST&rest.route=/wp/v2/users&_em%62ed=1';
        $_GET['rest_route'] = '/wp/v2/users';
        $_GET['_embed'] = 'author';
        $_GET['_jsonp'] = 'cb';
        $_GET['author_name'] = 'admin';
        $_GET['tb'] = '1';

        Functions\expect('wp_die')->never();

        try {
            $plugin = new Plugin();
            $plugin->block_query_parameter_bypasses();
            $this->assertTrue(true);
        } finally {
            unset(
                $_SERVER['QUERY_STRING'],
                $_GET['rest_route'],
                $_GET['_embed'],
                $_GET['_jsonp'],
                $_GET['author_name'],
                $_GET['tb'],
            );
        }
    }

    #[DataProvider('restrictedRestParamProvider')]
    public function test_block_query_parameter_bypasses_blocks_embed_and_jsonp_for_guests(
        string $source,
        string $param,
        string $value,
    ): void {
        Functions\when('is_user_logged_in')->justReturn(false);

        if ($source === 'get') {
            $_GET[$param] = $value;
        } else {
            $_POST[$param] = $value;
        }

        Functions\expect('wp_die')
            ->once()
            ->with(
                'Restricted query parameter is disabled for anonymous requests.',
                'Forbidden',
                ['response' => 403],
            );

        try {
            $plugin = new Plugin();
            $plugin->block_query_parameter_bypasses();
            $this->assertTrue(true);
        } finally {
            unset($_GET[$param], $_POST[$param]);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mangledQueryStringProvider(): array
    {
        return [
            'dot-prefixed method' => ['.method=POST'],
            'percent-encoded method' => ['_meth%6fd=POST'],
            'dot in rest.route' => ['rest.route=/wp/v2/users'],
            'percent-encoded bare _embed' => ['_em%62ed'],
            'plus in author+name' => ['author+name=admin'],
            'percent-encoded space in author%20name' => ['author%20name=admin'],
            'raw whitespace in key' => ['author name=admin'],
        ];
    }

    #[DataProvider('mangledQueryStringProvider')]
    public function test_block_query_parameter_bypasses_rejects_mangled_query_parameter_names(string $queryString): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        $_SERVER['QUERY_STRING'] = $queryString;

        Functions\expect('wp_die')
            ->once()
            ->with(
                'Malformed query parameter name.',
                'Bad Request',
                ['response' => 400],
            );

        try {
            $plugin = new Plugin();
            $plugin->block_query_parameter_bypasses();
            $this->assertTrue(true);
        } finally {
            unset($_SERVER['QUERY_STRING']);
        }
    }

    public function test_block_query_parameter_bypasses_allows_benign_special_chars_in_values(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        $_SERVER['QUERY_STRING'] = 's=hello+world&utm_source=example.com&q=a%20b';

        Functions\expect('wp_die')->never();

        try {
            $plugin = new Plugin();
            $plugin->block_query_parameter_bypasses();
            $this->assertTrue(true);
        } finally {
            unset($_SERVER['QUERY_STRING']);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function authorNameSourceProvider(): array
    {
        return [
            'GET author_name' => ['get'],
            'POST author_name' => ['post'],
        ];
    }

    #[DataProvider('authorNameSourceProvider')]
    public function test_block_query_parameter_bypasses_returns_404_on_author_name(string $source): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);

        global $wp_query;
        $wp_query = Mockery::mock();
        $wp_query->shouldReceive('set_404')->once();

        Functions\expect('status_header')->once()->with(404);
        Functions\expect('nocache_headers')->once();
        Functions\when('get_query_template')->justReturn('');
        Functions\expect('wp_die')
            ->once()
            ->with('Resource not found.', 'Not Found', ['response' => 404])
            ->andThrow(new \RuntimeException('wp_die'));

        if ($source === 'get') {
            $_GET['author_name'] = 'admin';
        } else {
            $_POST['author_name'] = 'admin';
        }

        $plugin = new TestablePlugin(false);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('wp_die');
            $plugin->block_query_parameter_bypasses();
        } finally {
            $wp_query = null;
            unset($_GET['author_name'], $_POST['author_name']);
        }
    }

    public function test_disable_users_sitemap_provider(): void
    {
        $plugin = new Plugin();
        $provider = (object) ['name' => 'users'];

        $this->assertFalse($plugin->disable_users_sitemap_provider($provider, 'users'));

        $postsProvider = (object) ['name' => 'posts'];
        $this->assertSame($postsProvider, $plugin->disable_users_sitemap_provider($postsProvider, 'posts'));
    }

    public function test_strip_oembed_author_data_for_guests_and_logged_in_users(): void
    {
        $payload = [
            'title' => 'Hello World',
            'author_name' => 'Admin',
            'author_url' => 'https://example.com/author/admin/',
            'html' => '<blockquote>Hello</blockquote>',
        ];

        Functions\when('is_user_logged_in')->justReturn(false);
        $plugin = new Plugin();
        $guestFiltered = $plugin->strip_oembed_author_data($payload);

        $this->assertArrayNotHasKey('author_name', $guestFiltered);
        $this->assertArrayNotHasKey('author_url', $guestFiltered);
        $this->assertSame('Hello World', $guestFiltered['title']);
        $this->assertSame('<blockquote>Hello</blockquote>', $guestFiltered['html']);
        $this->assertSame('not-an-array', $plugin->strip_oembed_author_data('not-an-array'));

        Functions\when('is_user_logged_in')->justReturn(true);
        $loggedInFiltered = $plugin->strip_oembed_author_data($payload);

        $this->assertSame($payload, $loggedInFiltered);
    }

    public function test_remove_x_pingback_header_case_insensitively(): void
    {
        $plugin = new Plugin();

        $headers = [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Pingback' => 'https://example.com/xmlrpc.php',
            'x-pingback' => 'https://example.com/xmlrpc.php',
            'X-PINGBACK' => 'https://example.com/xmlrpc.php',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];

        $filtered = $plugin->remove_x_pingback_header($headers);

        $this->assertArrayNotHasKey('X-Pingback', $filtered);
        $this->assertArrayNotHasKey('x-pingback', $filtered);
        $this->assertArrayNotHasKey('X-PINGBACK', $filtered);
        $this->assertSame('text/html; charset=UTF-8', $filtered['Content-Type']);
        $this->assertSame('SAMEORIGIN', $filtered['X-Frame-Options']);
        $this->assertSame('invalid', $plugin->remove_x_pingback_header('invalid'));
    }

    public function test_register_admin_menu_calls_add_submenu_page(): void
    {
        Functions\expect('add_submenu_page')
            ->once()
            ->with(
                'options.php',
                'Security Hardening Status',
                'Security Hardening',
                'manage_options',
                'security-hardening',
                Mockery::type('array'),
            );

        $plugin = new Plugin();
        $plugin->register_admin_menu();
        $this->assertTrue(true);
    }

    public function test_add_action_links_prepends_settings_link(): void
    {
        Functions\when('admin_url')->justReturn('https://example.com/wp-admin/admin.php?page=security-hardening');

        $plugin = new Plugin();
        $links = ['<a href="plugins.php?action=deactivate">Deactivate</a>'];
        $updated = $plugin->add_action_links($links);

        $this->assertCount(2, $updated);
        $this->assertStringContainsString('Settings', $updated[0]);
    }

    public function test_disable_feed_handler_forces_html_content_type_on_404(): void
    {
        global $wp_query;
        $wp_query = Mockery::mock();
        $wp_query->shouldReceive('set_404')->once();

        Functions\expect('status_header')->once()->with(404);
        Functions\expect('nocache_headers')->once();
        Functions\when('get_query_template')->justReturn('');
        Functions\expect('wp_die')
            ->once()
            ->with('Resource not found.', 'Not Found', ['response' => 404])
            ->andThrow(new \RuntimeException('wp_die'));

        $plugin = new TestablePlugin(false);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('wp_die');
            $plugin->disable_feed_handler();
        } finally {
            $wp_query = null;
            $this->assertSame(['Content-Type: text/html; charset=UTF-8'], $plugin->sentHeaders);
        }
    }

    public function test_disable_feed_handler_skips_header_when_headers_already_sent(): void
    {
        global $wp_query;
        $wp_query = Mockery::mock();
        $wp_query->shouldReceive('set_404')->once();

        Functions\expect('status_header')->once()->with(404);
        Functions\expect('nocache_headers')->once();
        Functions\when('get_query_template')->justReturn('');
        Functions\expect('wp_die')
            ->once()
            ->with('Resource not found.', 'Not Found', ['response' => 404])
            ->andThrow(new \RuntimeException('wp_die'));

        $plugin = new TestablePlugin(true);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('wp_die');
            $plugin->disable_feed_handler();
        } finally {
            $wp_query = null;
            $this->assertSame([], $plugin->sentHeaders);
        }
    }

    public function test_block_query_parameter_bypasses_returns_404_on_sitemap_users(): void
    {
        global $wp_query;
        $wp_query = Mockery::mock();
        $wp_query->shouldReceive('set_404')->once();

        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\expect('status_header')->once()->with(404);
        Functions\expect('nocache_headers')->once();
        Functions\when('get_query_template')->justReturn('');
        Functions\expect('wp_die')
            ->once()
            ->with('Resource not found.', 'Not Found', ['response' => 404])
            ->andThrow(new \RuntimeException('wp_die'));

        $_GET['sitemap'] = 'users';
        $plugin = new TestablePlugin(true);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('wp_die');
            $plugin->block_query_parameter_bypasses();
        } finally {
            unset($_GET['sitemap']);
            $wp_query = null;
        }
    }

    public function test_block_query_parameter_bypasses_allows_non_users_sitemap_query(): void
    {
        Functions\when('is_user_logged_in')->justReturn(false);
        Functions\expect('wp_die')->never();

        $_GET['sitemap'] = 'posts';
        $plugin = new Plugin();

        try {
            $plugin->block_query_parameter_bypasses();
            $this->assertTrue(true);
        } finally {
            unset($_GET['sitemap']);
        }
    }
}

class TestablePlugin extends Plugin
{
    public array $sentHeaders = [];

    public function __construct(private readonly bool $headersAlreadySent)
    {
        parent::__construct();
    }

    protected function headers_sent(): bool
    {
        return $this->headersAlreadySent;
    }

    protected function send_header(string $header): void
    {
        $this->sentHeaders[] = $header;
    }
}
