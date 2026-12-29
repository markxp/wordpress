<?php

/**
 * Your base production configuration goes in this file. Environment-specific
 * overrides go in their respective config/environments/{{WP_ENV}}.php file.
 *
 * A good default policy is to deviate from the production config as little as
 * possible. Try to define as much of your configuration in this file as you
 * can.
 */

use Roots\WPConfig\Config;

use function Env\env;

// USE_ENV_ARRAY + CONVERT_* + STRIP_QUOTES
Env\Env::$options = 31;

/**
 * Directory containing all of the site's files
 *
 * @var string
 */
$root_dir = dirname(__DIR__);

/**
 * Document Root
 *
 * @var string
 */
$webroot_dir = $root_dir . '/web';

/**
 * Use Dotenv to set required environment variables and load .env file in root
 * .env.local will override .env if it exists
 */
$config_key_groups = [
    'bedrock' => [
        'WP_ENV',
        'WP_ENVIRONMENT_TYPE',
        'WP_HOME',
        'WP_SITEURL',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_HOST',
        'DB_PREFIX',
        'DB_SSL',
        'DATABASE_URL',
        'AUTH_KEY',
        'SECURE_AUTH_KEY',
        'LOGGED_IN_KEY',
        'NONCE_KEY',
        'AUTH_SALT',
        'SECURE_AUTH_SALT',
        'LOGGED_IN_SALT',
        'NONCE_SALT',
        'DISABLE_WP_CRON',
        'DISALLOW_FILE_MODS',
        'DISALLOW_INDEXING',
        'WP_POST_REVISIONS',
        'WP_DEBUG_LOG',
    ],
    'google-site-kit' => [
        'GOOGLESITEKIT_ENCRYPTION_KEY',
        'GOOGLESITEKIT_ENCRYPTION_SALT',
    ],
    'iap-auth-shield' => [
        'IAP_AUTH_ENABLED',
        'IAP_AUDIENCE',
    ],
    'env-smtp-mailer' => [
        'SMTP_ENABLED',
        'SMTP_HOST',
        'SMTP_PORT',
        'SMTP_ENCRYPTION',
        'SMTP_AUTH',
        'SMTP_USERNAME',
        'SMTP_PASSWORD',
        'SMTP_FROM',
        'SMTP_FROM_NAME',
        'SMTP_HOSTNAME',
        'SMTP_TIMEOUT',
    ],
    'wp-stateless' => [
        'WP_STATELESS_MEDIA_JSON_KEY',
    ],
];

$dotenv_loaded_vars = [];
if (file_exists($root_dir . '/.env')) {
    $env_files = file_exists($root_dir . '/.env.local')
        ? ['.env', '.env.local']
        : ['.env'];

    $dotenv = Dotenv\Dotenv::createImmutable($root_dir, $env_files, false);

    $dotenv_loaded_vars = $dotenv->load();
}

foreach (array_unique(array_merge(array_keys($_ENV), array_keys($_SERVER))) as $key) {
    if (preg_match('/^WP_STATELESS_[A-Z0-9_]+$/', (string) $key) === 1) {
        $config_key_groups['wp-stateless'][] = (string) $key;
    }
}
$config_key_groups['wp-stateless'] = array_values(array_unique($config_key_groups['wp-stateless']));

$managed_config_keys = array_values(array_unique(array_merge(...array_values($config_key_groups))));

foreach ($managed_config_keys as $key) {
    if (!array_key_exists($key, $_ENV) && array_key_exists($key, $_SERVER) && is_scalar($_SERVER[$key])) {
        $_ENV[$key] = (string) $_SERVER[$key];
    }
}

if (isset($dotenv) && !env('DATABASE_URL')) {
    $dotenv->required(['DB_NAME', 'DB_USER', 'DB_PASSWORD']);
}

/**
 * Set up our global environment constant and load its config first
 * Default: production
 */
define('WP_ENV', env('WP_ENV') ?: 'production');

/**
 * Infer WP_ENVIRONMENT_TYPE based on WP_ENV
 */
if (!env('WP_ENVIRONMENT_TYPE') && in_array(WP_ENV, ['production', 'staging', 'development', 'local'])) {
    Config::define('WP_ENVIRONMENT_TYPE', WP_ENV);
}

if (isset($_SERVER['HTTP_X_FORWARDED_HOST']) && is_string($_SERVER['HTTP_X_FORWARDED_HOST']) && $_SERVER['HTTP_X_FORWARDED_HOST'] !== '') {
    $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_X_FORWARDED_HOST'];
} else {
    unset($_SERVER['HTTP_X_FORWARDED_HOST']);
}

if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) && preg_match('/^(?:\[[a-f0-9:]+\]|[a-z0-9.-]+)(?::\d+)?\z/i', $_SERVER['HTTP_HOST']) === 1) {
    $http_host = $_SERVER['HTTP_HOST'];
    $protocol = (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ? 'https' : 'http';
    $dynamic_home = "{$protocol}://{$http_host}";
    Config::define('WP_HOME', $dynamic_home);
    Config::define('WP_SITEURL', "{$dynamic_home}/wp");
} else {
    unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_FORWARDED_HOST']);

    if (env('WP_HOME')) {
        Config::define('WP_HOME', env('WP_HOME'));
        Config::define('WP_SITEURL', env('WP_SITEURL') ?: env('WP_HOME') . '/wp');
    } else {
        throw new \RuntimeException('Environment variable WP_HOME is required for CLI commands when HTTP_HOST is not available.');
    }
}

/**
 * Custom Content Directory
 */
Config::define('CONTENT_DIR', '/app');
Config::define('WP_CONTENT_DIR', $webroot_dir . Config::get('CONTENT_DIR'));
Config::define('WP_CONTENT_URL', Config::get('WP_HOME') . Config::get('CONTENT_DIR'));

/**
 * DB settings
 */
if (env('DB_SSL')) {
    Config::define('MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_SSL);
}

Config::define('DB_NAME', env('DB_NAME'));
Config::define('DB_USER', env('DB_USER'));
Config::define('DB_PASSWORD', env('DB_PASSWORD'));
Config::define('DB_HOST', env('DB_HOST') ?: 'localhost');
Config::define('DB_CHARSET', 'utf8mb4');
Config::define('DB_COLLATE', 'utf8mb4_unicode_ci');
$table_prefix = env('DB_PREFIX') ?: 'wp_';

if (env('DATABASE_URL')) {
    $dsn = (object) parse_url(env('DATABASE_URL'));

    Config::define('DB_NAME', substr($dsn->path, 1));
    Config::define('DB_USER', $dsn->user);
    Config::define('DB_PASSWORD', isset($dsn->pass) ? $dsn->pass : null);
    Config::define('DB_HOST', isset($dsn->port) ? "{$dsn->host}:{$dsn->port}" : $dsn->host);
}

/**
 * Authentication Unique Keys and Salts
 */
Config::define('AUTH_KEY', env('AUTH_KEY'));
Config::define('SECURE_AUTH_KEY', env('SECURE_AUTH_KEY'));
Config::define('LOGGED_IN_KEY', env('LOGGED_IN_KEY'));
Config::define('NONCE_KEY', env('NONCE_KEY'));
Config::define('AUTH_SALT', env('AUTH_SALT'));
Config::define('SECURE_AUTH_SALT', env('SECURE_AUTH_SALT'));
Config::define('LOGGED_IN_SALT', env('LOGGED_IN_SALT'));
Config::define('NONCE_SALT', env('NONCE_SALT'));

/**
 * Google Site Kit Encryption Keys
 */
if (env('GOOGLESITEKIT_ENCRYPTION_KEY')) {
    Config::define('GOOGLESITEKIT_ENCRYPTION_KEY', env('GOOGLESITEKIT_ENCRYPTION_KEY'));
}
if (env('GOOGLESITEKIT_ENCRYPTION_SALT')) {
    Config::define('GOOGLESITEKIT_ENCRYPTION_SALT', env('GOOGLESITEKIT_ENCRYPTION_SALT'));
}

/**
 * GCP IAP Auth & API Shield Settings
 */
if (env('IAP_AUTH_ENABLED') !== null) {
    Config::define('IAP_AUTH_ENABLED', (bool) env('IAP_AUTH_ENABLED'));
}
if (env('IAP_AUDIENCE')) {
    Config::define('IAP_AUDIENCE', env('IAP_AUDIENCE'));
}

/**
 * Environment-Driven SMTP Mailer Settings
 */
$smtp_enabled = env('SMTP_ENABLED');
if ($smtp_enabled !== null && (!is_string($smtp_enabled) || trim($smtp_enabled) !== '')) {
    Config::define('SMTP_ENABLED', filter_var($smtp_enabled, FILTER_VALIDATE_BOOLEAN));
}
$smtp_auth = env('SMTP_AUTH');
if ($smtp_auth !== null && (!is_string($smtp_auth) || trim($smtp_auth) !== '')) {
    Config::define('SMTP_AUTH', filter_var($smtp_auth, FILTER_VALIDATE_BOOLEAN));
}
foreach (['SMTP_PORT', 'SMTP_TIMEOUT'] as $smtp_int_key) {
    $smtp_int_val = env($smtp_int_key);
    if (is_int($smtp_int_val) || (is_string($smtp_int_val) && filter_var($smtp_int_val, FILTER_VALIDATE_INT) !== false)) {
        Config::define($smtp_int_key, (int) $smtp_int_val);
    }
}
foreach (['SMTP_HOST', 'SMTP_ENCRYPTION', 'SMTP_FROM', 'SMTP_FROM_NAME', 'SMTP_HOSTNAME'] as $smtp_str_key) {
    $smtp_str_val = env($smtp_str_key);
    if ($smtp_str_val !== null && $smtp_str_val !== '') {
        Config::define(
            $smtp_str_key,
            is_bool($smtp_str_val) ? ($smtp_str_val ? 'true' : 'false') : (string) $smtp_str_val
        );
    }
}
// Read SMTP credentials verbatim from $_ENV (already hydrated from $_SERVER) so oscarotero/env
// never strips leading zeros, quotes, or alters case on numeric/boolean-like passwords.
foreach (['SMTP_USERNAME', 'SMTP_PASSWORD'] as $smtp_secret_key) {
    if (array_key_exists($smtp_secret_key, $_ENV) && is_scalar($_ENV[$smtp_secret_key])) {
        $smtp_secret_val = is_bool($_ENV[$smtp_secret_key])
            ? ($_ENV[$smtp_secret_key] ? 'true' : 'false')
            : (string) $_ENV[$smtp_secret_key];
        if ($smtp_secret_val !== '') {
            Config::define($smtp_secret_key, $smtp_secret_val);
        }
    }
}
unset(
    $smtp_enabled,
    $smtp_auth,
    $smtp_int_key,
    $smtp_int_val,
    $smtp_str_key,
    $smtp_str_val,
    $smtp_secret_key,
    $smtp_secret_val
);

/**
 * WP-Stateless Configuration
 * Map any valid WP_STATELESS_* environment variables from $_ENV / $_SERVER to WordPress constants.
 */
foreach ($config_key_groups['wp-stateless'] as $key) {
    $value = env($key);
    if ($value !== null && $value !== '') {
        Config::define($key, $value);
    }
}
unset($key, $value);

/**
 * Custom Settings
 */
Config::define('AUTOMATIC_UPDATER_DISABLED', true);
Config::define('DISABLE_WP_CRON', env('DISABLE_WP_CRON') ?: false);

// Disable the plugin and theme file editor in the admin
Config::define('DISALLOW_FILE_EDIT', true);

// Disable plugin and theme updates and installation from the admin
Config::define('DISALLOW_FILE_MODS', env('DISALLOW_FILE_MODS') ?? true);

// Limit the number of post revisions
Config::define('WP_POST_REVISIONS', env('WP_POST_REVISIONS') ?? 3);

/**
 * Debugging Settings
 */
Config::define('WP_DEBUG_DISPLAY', false);
Config::define('WP_DEBUG_LOG', false);
Config::define('SCRIPT_DEBUG', false);
ini_set('display_errors', '0');

/**
 * Allow WordPress to detect HTTPS when used behind a reverse proxy or a load balancer
 * See https://codex.wordpress.org/Function_Reference/is_ssl#Notes
 */
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
    $_SERVER['HTTPS'] = 'on';
}

$env_config = __DIR__ . '/environments/' . WP_ENV . '.php';

if (file_exists($env_config)) {
    require_once $env_config;
}

Config::apply();

/**
 * Scrub sensitive configuration and .env-loaded credentials from $_ENV and $_SERVER
 * after WordPress constants have been defined, preserving only non-secret OTEL_* runtime keys.
 */
$scrub_keys = array_unique(array_merge(
    array_keys($dotenv_loaded_vars),
    $managed_config_keys
));
foreach ($scrub_keys as $key) {
    if (!str_starts_with((string) $key, 'OTEL_')) {
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
unset($dotenv, $dotenv_loaded_vars, $config_key_groups, $managed_config_keys, $scrub_keys, $key, $value);

/**
 * Bootstrap WordPress
 */
if (!defined('ABSPATH')) {
    define('ABSPATH', $webroot_dir . '/wp/');
}
