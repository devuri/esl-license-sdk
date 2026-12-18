<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Isolation;

use ESL\SDK\Tests\Support\Isolation;
use PHPUnit\Framework\TestCase;

/**
 * Plugins bundling SDK copies, loaded together in a separate PHP process:
 * copies of one release, other releases, and copies installed with
 * `esl-sdk install` in plugin namespaces.
 */
final class BootstrapTest extends TestCase
{
    private static array $report;
    private static string $plugins;

    public static function setUpBeforeClass(): void
    {
        self::$plugins = Isolation::tempDir('plugins');
        $files = [];
        $id    = 100;

        // Three plugins bundling the same release, as copied from the package.
        foreach (['alpha', 'beta', 'gamma'] as $slug) {
            $files[] = Isolation::plugin(self::$plugins, $slug, ++$id);
            Isolation::copySdk(self::$plugins . "/{$slug}/lib/esl");
        }
        // Two other releases.
        foreach (['delta' => '1.4.2', 'epsilon' => '2.0.0'] as $slug => $version) {
            $files[] = Isolation::plugin(self::$plugins, $slug, ++$id, 'delta' === $slug ? 'acme' : 'other');
            Isolation::copySdk(self::$plugins . "/{$slug}/lib/esl", $version);
        }
        // Two plugins installed with the copy utility, each in its own namespace.
        foreach (['eta' => 'Eta\\EslSdk', 'theta' => 'Theta\\Licensing'] as $slug => $namespace) {
            $files[] = Isolation::plugin(self::$plugins, $slug, ++$id);
            [$code, $output] = Isolation::install(self::$plugins . "/{$slug}", 'lib/esl', $namespace);
            if (0 !== $code) {
                throw new \RuntimeException($output);
            }
        }

        self::$report = Isolation::load($files);
    }

    public static function tearDownAfterClass(): void
    {
        Isolation::removeDir(self::$plugins);
    }

    public function testEveryPluginRegisters(): void
    {
        $this->assertSame(['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'eta', 'theta'], array_keys(self::$report['plugins']));
        $this->assertSame([], self::$report['wrong']);
    }

    public function testCopiesOfOneReleaseShareItsClassesLoadedOnce(): void
    {
        foreach (['alpha', 'beta', 'gamma'] as $slug) {
            $this->assertSame('ESL\\SDK\\V0_2_0\\LicenseSDK', self::$report['plugins'][$slug]['class'], $slug);
            $this->assertStringContainsString('/alpha/lib/esl/', self::$report['plugins'][$slug]['file'], 'loaded from the first copy');
        }
        $this->assertCount(1, array_filter(self::$report['new']['classes'], static fn ($c) => 'ESL\\SDK\\V0_2_0\\LicenseSDK' === $c));
    }

    public function testOtherReleasesUseTheirOwnClasses(): void
    {
        $this->assertSame(['ESL\\SDK\\V1_4_2\\LicenseSDK', '1.4.2'], [self::$report['plugins']['delta']['class'], self::$report['plugins']['delta']['version']]);
        $this->assertSame(['ESL\\SDK\\V2_0_0\\LicenseSDK', '2.0.0'], [self::$report['plugins']['epsilon']['class'], self::$report['plugins']['epsilon']['version']]);
        $this->assertStringContainsString('/delta/lib/esl/', self::$report['plugins']['delta']['file']);
    }

    public function testInstalledCopiesUseThePluginsNamespace(): void
    {
        $this->assertSame('Eta\\EslSdk\\LicenseSDK', self::$report['plugins']['eta']['class']);
        $this->assertSame('Theta\\Licensing\\LicenseSDK', self::$report['plugins']['theta']['class']);
        $this->assertStringContainsString('/eta/lib/esl/', self::$report['plugins']['eta']['file']);
        $this->assertStringContainsString('/theta/lib/esl/', self::$report['plugins']['theta']['file']);
    }

    public function testEachPluginHasItsOwnPingRoute(): void
    {
        $routes = self::$report['routes'];

        $this->assertCount(7, $routes);
        $this->assertCount(7, array_unique($routes));
        foreach (self::$report['plugins'] as $plugin) {
            $this->assertContains('esl-client/v1/ping/' . $plugin['route'], $routes);
        }
    }

    public function testTheSdkAddsNoGlobalSymbols(): void
    {
        $this->assertSame([], self::$report['new']['functions']);
        $this->assertSame([], self::$report['new']['constants']);

        $outside = array_filter(self::$report['new']['classes'], static function (string $class): bool {
            foreach (['ESL\\SDK\\V', 'Eta\\EslSdk\\', 'Theta\\Licensing\\', 'class@anonymous'] as $prefix) {
                if (0 === strpos($class, $prefix)) {
                    return false;
                }
            }

            return true;
        });
        $this->assertSame([], array_values($outside));
    }

    public function testInitStopsOutsideWordPress(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ESL_SDK_FIXTURES . '/isolation/direct-access.php') . ' ' . escapeshellarg(ESL_SDK_ROOT . '/lib/esl/init.php'), $output, $code);

        $this->assertSame(0, $code);
        $this->assertSame('{"declared":[]}', implode('', $output));
    }
}
