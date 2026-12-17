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
     * A plugin main file that loads its bundled SDK and registers.
     */
    public static function plugin(string $plugins_dir, string $slug, int $product_id, string $vendor = 'acme'): string
    {
        $dir = $plugins_dir . '/' . $slug;
        if ( ! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $key = var_export((string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-public.pem'), true);
        file_put_contents($dir . '/' . $slug . '.php', <<<PHP
<?php
/**
 * Plugin Name: {$slug}
 * Text Domain: {$slug}
 * Update URI:  https://store.example.com/
 */
\$esl = require __DIR__ . '/lib/esl/init.php';
\$license = \$esl->register(__FILE__, ['product_id' => {$product_id}, 'vendor' => '{$vendor}', 'public_key' => {$key}]);
PHP);

        return $dir . '/' . $slug . '.php';
    }

    /**
     * Copy the SDK as-is, or as another release by renaming its release namespace.
     */
    public static function copySdk(string $target, ?string $version = null): void
    {
        if ( ! is_dir($target)) {
            mkdir($target, 0777, true);
        }
        foreach (glob(ESL_SDK_ROOT . '/lib/esl/*.php') as $file) {
            $code = (string) file_get_contents($file);
            if (null !== $version) {
                $code = str_replace(['V1_0_0', "SDK_VERSION = '1.0.0'"], ['V' . str_replace('.', '_', $version), "SDK_VERSION = '{$version}'"], $code);
            }
            file_put_contents($target . '/' . basename($file), $code);
        }
    }

    /**
     * Run `esl-sdk install` from a plugin directory.
     *
     * @return array{0: int, 1: string}
     */
    public static function install(string $plugin_dir, string $target = 'lib/esl', ?string $namespace = null): array
    {
        $command = 'cd ' . escapeshellarg($plugin_dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(ESL_SDK_ROOT . '/bin/esl-sdk') . ' install ' . escapeshellarg($target)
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
