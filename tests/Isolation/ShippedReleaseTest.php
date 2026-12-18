<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Isolation;

use ESL\SDK\Tests\Support\Isolation;
use PHPUnit\Framework\TestCase;

/**
 * A plugin bundling the SDK exactly as v0.1.1 shipped it (release namespace
 * ESL\SDK\V1_0_0), loaded on one site with plugins bundling this release. Each
 * loads its own classes, whichever loads first. Needs the v0.1.1 tag in the
 * git history; skipped otherwise.
 */
final class ShippedReleaseTest extends TestCase
{
    private const TAG = 'v0.1.1';

    private static ?string $plugins = null;

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$plugins) {
            Isolation::removeDir(self::$plugins);
        }
    }

    private function shippedCopy(string $target): void
    {
        $git = 'git -C ' . escapeshellarg(ESL_SDK_ROOT);
        exec($git . ' rev-parse --show-toplevel 2>/dev/null', $top, $code);
        if (0 !== $code || realpath($top[0] ?? '') !== realpath(ESL_SDK_ROOT)) {
            $this->markTestSkipped('no SDK git history');
        }
        exec($git . ' rev-parse --verify --quiet ' . escapeshellarg(self::TAG . '^{commit}'), $out, $code);
        if (0 !== $code) {
            $this->markTestSkipped(self::TAG . ' is not in this checkout (git fetch --tags)');
        }

        mkdir($target, 0777, true);
        exec($git . ' archive ' . escapeshellarg(self::TAG) . ' lib/esl | tar -x -C ' . escapeshellarg($target) . ' --strip-components=2', $out, $code);
        $this->assertSame(0, $code, 'extract lib/esl from ' . self::TAG);
    }

    public function testTheShippedReleaseAndThisReleaseLoadSideBySide(): void
    {
        self::$plugins = Isolation::tempDir('shipped');
        $old = self::$plugins . '/old-first/lib/esl';
        $this->shippedCopy($old);
        $this->assertFileDoesNotExist($old . '/BundledPublicKeys.php', self::TAG . ' predates bundled keys');
        $this->assertStringContainsString('namespace ESL\\SDK\\V1_0_0;', (string) file_get_contents($old . '/init.php'), 'the namespace ' . self::TAG . ' shipped');

        // The old copy first and last, so neither load order hides a clash.
        $files = [Isolation::plugin(self::$plugins, 'old-first', 301)];
        $files[] = Isolation::plugin(self::$plugins, 'new-by-id', 302, 'acme', 'esl_pk_999');
        Isolation::copySdk(self::$plugins . '/new-by-id/lib/esl', null, ['esl_pk_999' => 'store-public.pem']);
        $files[] = Isolation::plugin(self::$plugins, 'new-by-pem', 303);
        Isolation::copySdk(self::$plugins . '/new-by-pem/lib/esl');
        $files[] = Isolation::plugin(self::$plugins, 'old-last', 304);
        $this->shippedCopy(self::$plugins . '/old-last/lib/esl');

        $report = Isolation::load($files);
        $plugins = $report['plugins'];

        foreach ($plugins as $slug => $plugin) {
            $this->assertNull($plugin['error'], $slug);
        }
        $this->assertSame('ESL\\SDK\\V1_0_0\\LicenseSDK', $plugins['old-first']['class']);
        $this->assertSame('ESL\\SDK\\V1_0_0\\LicenseSDK', $plugins['old-last']['class']);
        $this->assertSame('ESL\\SDK\\V0_2_0\\LicenseSDK', $plugins['new-by-id']['class']);
        $this->assertSame('ESL\\SDK\\V0_2_0\\LicenseSDK', $plugins['new-by-pem']['class']);
        $this->assertSame(hash('sha256', (string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-public.pem')), $plugins['new-by-id']['key']);
        $this->assertSame([], $report['wrong']);
        $this->assertCount(4, array_unique($report['routes']));
    }
}
