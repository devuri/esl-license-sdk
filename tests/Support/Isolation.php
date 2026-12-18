<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Support;

/**
 * Temporary plugins with bundled SDK copies, loaded in a separate PHP process.
 */
final class Isolation
{
    public static function tempDir(string $name): string
    {
        $dir = sys_get_temp_dir() . '/esl-sdk-' . $name . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($dir, 0777, true);

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if ( ! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /**
     * A plugin main file that loads its bundled SDK and registers, with the
     * fixture store key as a PEM or, given $key_id, a bundled key ID.
     */
    public static function plugin(string $plugins_dir, string $slug, int $product_id, string $vendor = 'acme', ?string $key_id = null): string
    {
        $dir = $plugins_dir . '/' . $slug;
        if ( ! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $key = null === $key_id
            ? "'public_key' => " . var_export((string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-public.pem'), true)
            : "'public_key_id' => " . var_export($key_id, true);
        file_put_contents($dir . '/' . $slug . '.php', <<<PHP
<?php
/**
 * Plugin Name: {$slug}
 * Text Domain: {$slug}
 * Update URI:  https://store.example.com/
 */
\$esl = require __DIR__ . '/lib/esl/init.php';
\$license = \$esl->register(__FILE__, ['product_id' => {$product_id}, 'vendor' => '{$vendor}', {$key}]);
PHP);

        return $dir . '/' . $slug . '.php';
    }

    /**
     * Copy the SDK as-is, or as another release by renaming its release
     * namespace. Bundled key files are copied unchanged; $keys adds or replaces
     * some (ID => fixture key file name).
     */
    public static function copySdk(string $target, ?string $version = null, array $keys = []): void
    {
        if ( ! is_dir($target)) {
            mkdir($target, 0777, true);
        }
        foreach (self::sdkFiles(ESL_SDK_ROOT . '/lib/esl') as $path) {
            $code = (string) file_get_contents(ESL_SDK_ROOT . '/lib/esl/' . $path);
            if (null !== $version && '.php' === substr($path, -4)) {
                $code = str_replace(['V0_2_0', "SDK_VERSION = '0.2.0'"], ['V' . str_replace('.', '_', $version), "SDK_VERSION = '{$version}'"], $code);
            }
            if ( ! is_dir(dirname($target . '/' . $path))) {
                mkdir(dirname($target . '/' . $path), 0777, true);
            }
            file_put_contents($target . '/' . $path, $code);
        }
        self::addKeys($target, $keys);
    }

    /**
     * Write fixture keys into an SDK directory's keys/ as bundled keys.
     *
     * @param array<string, string> $keys ID => fixture key file name, e.g. ['esl_pk_999' => 'store-public.pem'].
     */
    public static function addKeys(string $dir, array $keys): void
    {
        if ([] !== $keys && ! is_dir($dir . '/keys')) {
            mkdir($dir . '/keys', 0777, true);
        }
        foreach ($keys as $id => $fixture) {
            copy(ESL_SDK_FIXTURES . '/keys/' . $fixture, $dir . '/keys/' . $id . '.pem');
        }
    }

    /**
     * Every file of an SDK copy, relative to it and sorted: the top-level files
     * and the bundled keys in keys/ (for example 'init.php', 'keys/esl_pk_001.pem').
     *
     * @return list<string>
     */
    public static function sdkFiles(string $dir): array
    {
        $files = [];
        foreach (glob($dir . '/*') ?: [] as $path) {
            if (is_file($path)) {
                $files[] = basename($path);
            }
        }
        foreach (glob($dir . '/keys/*') ?: [] as $path) {
            $files[] = 'keys/' . basename($path);
        }
        sort($files);

        return $files;
    }

    /**
     * A copy of the SDK package (bin/esl-sdk and lib/esl) with extra bundled
     * keys, as a maintainer would release it after adding key files.
     *
     * @param array<string, string> $keys ID => fixture key file name.
     *
     * @return string The package root.
     */
    public static function package(array $keys): string
    {
        $root = self::tempDir('package');
        mkdir($root . '/bin');
        copy(ESL_SDK_ROOT . '/bin/esl-sdk', $root . '/bin/esl-sdk');
        self::copySdk($root . '/lib/esl', null, $keys);

        return $root;
    }

    /**
     * Run `esl-sdk install` from a plugin directory, using the installer of
     * this package or of a copy made with package().
     *
     * @return array{0: int, 1: string}
     */
    public static function install(string $plugin_dir, string $target = 'lib/esl', ?string $namespace = null, string $package = ESL_SDK_ROOT): array
    {
        $command = 'cd ' . escapeshellarg($plugin_dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($package . '/bin/esl-sdk') . ' install ' . escapeshellarg($target)
            . (null !== $namespace ? ' ' . escapeshellarg('--namespace=' . $namespace) : '') . ' 2>&1';
        exec($command, $output, $code);

        return [$code, implode("\n", $output)];
    }

    /**
     * Load plugin main files in a fresh PHP process; returns the fixture's report.
     */
    public static function load(array $main_files): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ESL_SDK_FIXTURES . '/isolation/load-plugins.php') . ' ' . escapeshellarg(json_encode($main_files)) . ' 2>&1';
        exec($command, $output, $code);
        $report = json_decode(implode("\n", $output), true);

        if (0 !== $code || ! is_array($report)) {
            throw new \RuntimeException("Fixture failed ({$code}):\n" . implode("\n", $output));
        }

        return $report;
    }
}
