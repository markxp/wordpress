<?php

/**
 * Plugin Name: Env SMTP Mailer
 * Description: Zero-dependency, environment-driven SMTP transport for WordPress wp_mail() controlled by PHP constants or environment variables.
 * Version: 1.0.0
 * Author: markxp
 * Text Domain: env-smtp-mailer
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Requires at least: 7.1
 * Requires PHP: 8.4
 *
 * @package EnvSmtpMailer
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// 1. Include standalone Composer autoloader if bundled locally
$prefixedAutoloadPath = __DIR__ . '/vendor-prefixed/autoload.php';
$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($prefixedAutoloadPath)) {
    require_once $prefixedAutoloadPath;
} elseif (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

// 2. Register Self-Contained PSR-4 Autoloader
spl_autoload_register(static function (string $class): void {
    $prefix = 'EnvSmtpMailer\\';
    $baseDir = __DIR__ . '/src/';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

// 3. Bootstrap the plugin
new \EnvSmtpMailer\Plugin();
