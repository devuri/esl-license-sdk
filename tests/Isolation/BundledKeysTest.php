<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Isolation;

use ESL\SDK\Tests\Support\Isolation;
use PHPUnit\Framework\TestCase;

/**
 * Plugins registering with public_key_id, loaded together in a separate PHP
 * process. Each plugin's key comes from its own SDK copy's directory, also when
 * copies of one release share their classes, and copies in other releases or
 * plugin namespaces resolve their own keys the same way.
 */
final class BundledKeysTest extends TestCase
{
    private const ID = 'esl_pk_999';

    private static array $report;
    private static string $plugins;

    private static function fingerprint(string $fixture): string
    {
        return hash('sha256', (string) file_get_contents(ESL_SDK_FIXTURES . '/keys/' . $fixture));
    }

    public static function setUpBeforeClass(): void
    {
        self::$plugins = Isolation::tempDir('bundled-keys');
        $files = [];

        // One release, three copies: the first loads the classes for all three.
        // Each copy bundles different key material under the same ID, so the
        // key a plugin gets shows which copy it was resolved from.
        $copies = ['kappa' => 'store-public.pem', 'lambda' => 'other-public.pem', 'mu' => null];
        $id = 200;
        foreach ($copies as $slug => $fixture) {
            $files[] = Isolation::plugin(self::$plugins, $slug, ++$id, 'acme', null === $fixture ? null : self::ID);
            Isolation::copySdk(self::$plugins . "/{$slug}/lib/esl", null, null === $fixture ? [] : [self::ID => $fixture]);
        }

        // Another release.
        $files[] = Isolation::plugin(self::$plugins, 'nu', ++$id, 'acme', self::ID);
        Isolation::copySdk(self::$plugins . '/nu/lib/esl', '1.4.2', [self::ID => 'other-public.pem']);

        // A copy installed in the plugin's namespace from a package with the key.
        $package = Isolation::package([self::ID => 'store-public.pem']);
        $files[] = Isolation::plugin(self::$plugins, 'xi', ++$id, 'acme', self::ID);
        [$code, $output] = Isolation::install(self::$plugins . '/xi', 'lib/esl', 'Xi\\EslSdk', $package);
        Isolation::removeDir($package);
        if (0 !== $code) {
            throw new \RuntimeException($output);
        }

        // A copy that does not bundle the ID.
        $files[] = Isolation::plugin(self::$plugins, 'omicron', ++$id, 'acme', self::ID);
        Isolation::copySdk(self::$plugins . '/omicron/lib/esl');

        self::$report = Isolation::load($files);
    }

    public static function tearDownAfterClass(): void
    {
        Isolation::removeDir(self::$plugins);
    }

    public function testEachPluginUsesTheKeyFromItsOwnCopy(): void
    {
        $plugins = self::$report['plugins'];

        $this->assertSame(self::fingerprint('store-public.pem'), $plugins['kappa']['key'], 'kappa: its own copy');
        $this->assertSame(self::fingerprint('other-public.pem'), $plugins['lambda']['key'], 'lambda: its own copy, though kappa loaded the classes');
        $this->assertSame(self::fingerprint('store-public.pem'), $plugins['mu']['key'], 'mu: the PEM it supplied');
        $this->assertSame(self::fingerprint('other-public.pem'), $plugins['nu']['key'], 'nu: another release');
        $this->assertSame(self::fingerprint('store-public.pem'), $plugins['xi']['key'], 'xi: installed copy');
    }

    public function testCopiesKeepTheirClassesApart(): void
    {
        $plugins = self::$report['plugins'];

        foreach (['kappa', 'lambda', 'mu'] as $slug) {
            $this->assertSame('ESL\\SDK\\V0_2_0\\LicenseSDK', $plugins[$slug]['class'], $slug);
            $this->assertStringContainsString('/kappa/lib/esl/', $plugins[$slug]['file'], "{$slug}: classes loaded once, from the first copy");
        }
        $this->assertSame('ESL\\SDK\\V1_4_2\\LicenseSDK', $plugins['nu']['class']);
        $this->assertSame('Xi\\EslSdk\\LicenseSDK', $plugins['xi']['class']);
        $this->assertCount(1, array_filter(self::$report['new']['classes'], static fn ($c) => 'ESL\\SDK\\V0_2_0\\BundledPublicKeys' === $c));
    }

    public function testAnIdTheCopyDoesNotBundleStopsOnlyThatPlugin(): void
    {
        $plugins = self::$report['plugins'];

        $this->assertNull($plugins['omicron']['class']);
        $this->assertSame('InvalidArgumentException: ESL SDK: this SDK copy has no bundled public key "esl_pk_999". Check the ID, or update the SDK to a release that includes it.', $plugins['omicron']['error']);
        foreach (['kappa', 'lambda', 'mu', 'nu', 'xi'] as $slug) {
            $this->assertNull($plugins[$slug]['error'], $slug);
        }
    }

    public function testNothingGlobalIsAdded(): void
    {
        $this->assertSame([], self::$report['new']['functions']);
        $this->assertSame([], self::$report['new']['constants']);
        $this->assertSame([], self::$report['wrong']);
    }
}
