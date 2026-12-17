<?php

/*
 * PHPUnit bootstrap. No WordPress, database, web server or ESL server: the SDK
 * reaches WordPress through injected adapters, and the few pure WordPress
 * helpers it calls directly (translation, escaping, WP_Error) are stubbed in
 * Support/wordpress.php.
 */

declare(strict_types=1);

define('ABSPATH', sys_get_temp_dir() . '/esl-sdk-tests/');
define('ESL_SDK_ROOT', dirname(__DIR__));
define('ESL_SDK_FIXTURES', __DIR__ . '/Fixtures');

require __DIR__ . '/Support/wordpress.php';

if (is_file(ESL_SDK_ROOT . '/vendor/autoload.php')) {
    require ESL_SDK_ROOT . '/vendor/autoload.php';
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'ESL\\SDK\\Tests\\';
    if (0 === strpos($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require ESL_SDK_ROOT . '/lib/esl/init.php';

// ESL's own classes, when ESL_REFERENCE points at an ESL plugin checkout.
$reference = getenv('ESL_REFERENCE') ?: '';
if ('' !== $reference && is_file($reference . '/vendor/autoload.php')) {
    require $reference . '/vendor/autoload.php';
}
