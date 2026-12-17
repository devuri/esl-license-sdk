<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source invariants a release depends on: one release namespace matching
 * SDK_VERSION, nothing global, no dependency on ESL's server code, and every
 * file loaded by init.php.
 */
final class ReleaseInvariantsTest extends TestCase
{
    private static function version(): string
    {
        preg_match("/SDK_VERSION = '(\\d+\\.\\d+\\.\\d+)'/", (string) file_get_contents(ESL_SDK_ROOT . '/lib/esl/LicenseSDK.php'), $m);

        return $m[1];
    }

    private static function releaseNamespace(): string
    {
        return 'ESL\\SDK\\V' . str_replace('.', '_', self::version());
    }

    public static function sdkFiles(): array
    {
        $files = [];
        foreach (glob(ESL_SDK_ROOT . '/lib/esl/*.php') as $file) {
            $files[basename($file)] = [$file];
        }

        return $files;
    }

    /** Code without comments, so prose never counts as a reference. */
    private static function code(string $file): string
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    #[DataProvider('sdkFiles')]
    public function testEachFileDeclaresTheReleaseNamespaceOnce(string $file): void
    {
        preg_match_all('/^namespace ([^;]+);/m', self::code($file), $m);

        $this->assertSame([self::releaseNamespace()], $m[1]);
    }

    #[DataProvider('sdkFiles')]
    public function testNothingIsDeclaredGlobally(string $file): void
    {
        $tokens = token_get_all((string) file_get_contents($file));
        $depth  = 0;
        foreach ($tokens as $i => $token) {
            if ('{' === $token || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ('}' === $token) {
                $depth--;
            } elseif (0 === $depth && is_array($token) && in_array($token[0], [T_FUNCTION, T_CONST], true)) {
                $next = $tokens[$i + 2] ?? null;
                $this->assertFalse(is_array($next) && T_STRING === $next[0], 'top-level ' . $token[1] . ' in ' . basename($file));
            }
        }
        $this->assertSame(0, preg_match('/\bdefine\s*\(/', self::code($file)), 'no define()');
    }

    #[DataProvider('sdkFiles')]
    public function testNoDependencyOnEslServerCode(string $file): void
    {
        $code = self::code($file);

        $this->assertStringNotContainsString('LicenseServer', $code);
        $this->assertSame(0, preg_match('/\besl_[a-z_]+\s*\(/', $code), 'no calls to ESL global helpers such as esl_log_error()');
    }

    #[DataProvider('sdkFiles')]
    public function testFilesExitOutsideWordPress(string $file): void
    {
        if ('LicenseVerifier.php' === basename($file)) {
            $this->assertTrue(true, 'ESL\'s file, kept verbatim; it has no side effects');

            return;
        }

        $this->assertMatchesRegularExpression("/\\\\defined\\('ABSPATH'\\) \\|\\| exit;/", self::code($file));
    }

    #[DataProvider('sdkFiles')]
    public function testTheLibraryDoesNotDependOnComposer(string $file): void
    {
        $code = self::code($file);

        $this->assertSame(0, preg_match('#vendor/|autoload\.php|\\bComposer\\\\#', $code), basename($file) . ' loads nothing through Composer');
    }

    public function testComposerCannotLoadTheSdk(): void
    {
        $composer = json_decode((string) file_get_contents(ESL_SDK_ROOT . '/composer.json'), true);

        // Plugins load the SDK only through their lib/esl/init.php copy.
        $this->assertArrayNotHasKey('autoload', $composer);
        $this->assertArrayNotHasKey('autoload-dev', $composer);
        $this->assertSame(['bin/esl-sdk'], $composer['bin']);
    }

    public function testInitLoadsEveryFileExactlyOnce(): void
    {
        $init = (string) file_get_contents(ESL_SDK_ROOT . '/lib/esl/init.php');
        preg_match_all("#require __DIR__ \\. '/([A-Za-z]+\\.php)';#", $init, $m);

        $expected = array_map('basename', glob(ESL_SDK_ROOT . '/lib/esl/*.php'));
        $expected = array_values(array_diff($expected, ['init.php']));
        sort($expected);
        $loaded = $m[1];
        sort($loaded);

        $this->assertSame($expected, $loaded);
        $this->assertSame('LicenseSDK.php', end($m[1]), 'LicenseSDK is loaded last: it marks the copy as loaded');
    }

    public function testTestsTargetTheCurrentRelease(): void
    {
        $stale = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ESL_SDK_ROOT . '/tests', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }
            preg_match_all('/ESL\\\\SDK\\\\(V\d+_\d+_\d+)\\\\/', (string) file_get_contents((string) $file), $m);
            foreach (array_unique($m[1]) as $ns) {
                if ('ESL\\SDK\\' . $ns !== self::releaseNamespace()) {
                    $stale[] = basename((string) $file) . ': ' . $ns;
                }
            }
        }

        $this->assertSame([], $stale, 'replace the old release namespace in tests/ when bumping the version');
    }
}
