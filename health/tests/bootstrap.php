<?php

declare(strict_types=1);

$localAutoload = dirname(__DIR__) . '/vendor/autoload.php';
$rootAutoload = dirname(__DIR__, 2) . '/vendor/autoload.php';

if (file_exists($localAutoload)) {
    require_once $localAutoload;
} elseif (file_exists($rootAutoload)) {
    require_once $rootAutoload;
} else {
    throw new RuntimeException('Composer autoload.php not found. Run `composer install`.');
}
