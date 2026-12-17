<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Isolation;

use ESL\SDK\Tests\Support\Isolation;
use PHPUnit\Framework\TestCase;

/**
 * The example plugin (examples/acme-chirp): its bundled copy is what
 * `esl-sdk install` produces, and it registers in its own namespace.
 */
final class ExamplePluginTest extends TestCase
{
    private const EXAMPLE = ESL_SDK_ROOT . '/examples/acme-chirp';

    public function testTheBundledCopyIsCurrent(): void
    {
        $fresh = Isolation::tempDir('example');
        copy(self::EXAMPLE . '/composer.json', $fresh . '/composer.json');
        [$code, $output] = Isolation::install($fresh);
        $this->assertSame(0, $code, $output);

        foreach (glob($fresh . '/lib/esl/*') as $file) {
            $this->assertSame(
                (string) file_get_contents($file),
                (string) @file_get_contents(self::EXAMPLE . '/lib/esl/' . basename($file)),
                basename($file) . ': run `composer sdk:sync` in examples/acme-chirp'
            );
        }
        $this->assertCount(count(glob($fresh . '/lib/esl/*')), glob(self::EXAMPLE . '/lib/esl/*'));
        Isolation::removeDir($fresh);
    }

    public function testTheExampleLoadsTheSdkOnlyFromItsLibrary(): void
    {
        $main     = (string) file_get_contents(self::EXAMPLE . '/acme-chirp.php');
        $composer = json_decode((string) file_get_contents(self::EXAMPLE . '/composer.json'), true);

        $this->assertStringContainsString("require __DIR__ . '/lib/esl/init.php';", $main);
        $this->assertSame(0, preg_match('#vendor/|autoload#i', $main), 'nothing from Composer at runtime');
        $this->assertArrayNotHasKey('devuri/esl-license-sdk', $composer['require'], 'the SDK is not a runtime dependency');
        $this->assertArrayHasKey('devuri/esl-license-sdk', $composer['require-dev'], 'Composer only fetches it during development');
        $this->assertArrayNotHasKey('autoload', $composer);
        $this->assertSame(['sdk:sync' => 'esl-sdk install lib/esl'], $composer['scripts'], 'an explicit maintenance command, not an install hook');
    }

    /**
     * Loaded from the plugin's files alone: no vendor/ directory, no Composer autoloader.
     */
    public function testTheExampleRegistersInItsOwnNamespace(): void
    {
        $plugins = Isolation::tempDir('example-site');
        $dir     = $plugins . '/acme-chirp';
        mkdir($dir . '/lib/esl', 0777, true);
        copy(self::EXAMPLE . '/acme-chirp.php', $dir . '/acme-chirp.php');
        foreach (glob(self::EXAMPLE . '/lib/esl/*') as $file) {
            copy($file, $dir . '/lib/esl/' . basename($file));
        }

        $report = Isolation::load([$dir . '/acme-chirp.php']);
        Isolation::removeDir($plugins);

        $this->assertSame('Acme\\Chirp\\EslSdk_' . substr(hash('sha256', 'acme/chirp'), 0, 12) . '\\LicenseSDK', $report['plugins']['acme-chirp']['class']);
        $this->assertSame([], $report['wrong'], 'no integration warnings');
        $this->assertSame(['acme_chirp'], $report['shortcodes']);
        $this->assertSame(['esl-client/v1/ping/' . md5('acme-chirp42')], $report['routes']);
    }
}
