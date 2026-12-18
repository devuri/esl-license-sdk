<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Isolation;

use ESL\SDK\Tests\Support\Isolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `esl-sdk install`: copies lib/esl into a plugin, rewriting only the namespace,
 * and never touches a directory that is not an SDK copy.
 */
final class InstallCommandTest extends TestCase
{
    private string $plugin;

    protected function setUp(): void
    {
        $this->plugin = Isolation::tempDir('install');
        file_put_contents($this->plugin . '/composer.json', json_encode(['name' => 'acme/chirp-pro']));
    }

    protected function tearDown(): void
    {
        Isolation::removeDir($this->plugin);
    }

    private static function derived(string $package): string
    {
        return substr(hash('sha256', strtolower($package)), 0, 12);
    }

    /** Install into a fresh plugin with this composer.json name; returns the namespace used. */
    private static function namespaceFor(string $package): string
    {
        $plugin = Isolation::tempDir('name');
        file_put_contents($plugin . '/composer.json', json_encode(['name' => $package]));
        [$code, $output] = Isolation::install($plugin);
        preg_match('/^namespace ([^;]+);/m', (string) @file_get_contents($plugin . '/lib/esl/init.php'), $m);
        Isolation::removeDir($plugin);
        if (0 !== $code) {
            throw new \RuntimeException($output);
        }

        return $m[1];
    }

    /**
     * The installed library is the canonical lib/esl, file for file, with only the
     * namespace declaration changed: the same standalone library a manual copy
     * gives, with the same init.php entry point.
     */
    public function testInstallsACopyInThePluginsNamespace(): void
    {
        [$code, $output] = Isolation::install($this->plugin);
        $namespace = 'Acme\\ChirpPro\\EslSdk_' . self::derived('acme/chirp-pro');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('installed ESL SDK 0.2.0', $output);
        $this->assertStringContainsString($namespace, $output, 'namespace derived from composer.json');

        $source = Isolation::sdkFiles(ESL_SDK_ROOT . '/lib/esl');
        $this->assertSame($source, Isolation::sdkFiles($this->plugin . '/lib/esl'));
        $this->assertSame(['keys'], array_values(array_map('basename', array_filter(glob($this->plugin . '/lib/esl/*') ?: [], 'is_dir'))), 'keys is the only subdirectory');
        foreach ($source as $path) {
            $this->assertSame(
                str_replace('namespace ESL\\SDK\\V0_2_0;', 'namespace ' . $namespace . ';', (string) file_get_contents(ESL_SDK_ROOT . '/lib/esl/' . $path)),
                (string) file_get_contents($this->plugin . '/lib/esl/' . $path),
                $path . ' differs only in its namespace'
            );
        }
    }

    /**
     * Bundled key files are data: installed byte for byte beside the rewritten
     * PHP files, from a package whose maintainer only added the key files.
     */
    public function testBundledKeysAreInstalledUnchanged(): void
    {
        $package = Isolation::package(['esl_pk_998' => 'store-public.pem', 'esl_pk_1000' => 'other-public.pem']);
        [$code, $output] = Isolation::install($this->plugin, 'lib/esl', null, $package);
        $namespace = 'Acme\\ChirpPro\\EslSdk_' . self::derived('acme/chirp-pro');

        $this->assertSame(0, $code, $output);
        $this->assertSame((string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-public.pem'), (string) file_get_contents($this->plugin . '/lib/esl/keys/esl_pk_998.pem'));
        $this->assertSame((string) file_get_contents(ESL_SDK_FIXTURES . '/keys/other-public.pem'), (string) file_get_contents($this->plugin . '/lib/esl/keys/esl_pk_1000.pem'));
        $this->assertSame(Isolation::sdkFiles($package . '/lib/esl'), Isolation::sdkFiles($this->plugin . '/lib/esl'));
        $this->assertStringContainsString('namespace ' . $namespace . ';', (string) file_get_contents($this->plugin . '/lib/esl/BundledPublicKeys.php'));
        $this->assertStringContainsString('namespace ' . $namespace . ';', (string) file_get_contents($this->plugin . '/lib/esl/init.php'));

        // A later release without one of the keys replaces the copy completely.
        Isolation::removeDir($package);
        $package = Isolation::package(['esl_pk_998' => 'store-public.pem']);
        [$code, $output] = Isolation::install($this->plugin, 'lib/esl', null, $package);
        Isolation::removeDir($package);

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->plugin . '/lib/esl/keys/esl_pk_998.pem');
        $this->assertFileDoesNotExist($this->plugin . '/lib/esl/keys/esl_pk_1000.pem');
    }

    public function testPackageNamesThatReadAlikeGetDistinctNamespaces(): void
    {
        $names = ['acme/chirp-pro', 'acme/chirp_pro', 'acme/chirp.pro', 'acme/chirppro', 'acme/chirp--pro', 'acme-co/chirp', 'acmeco/chirp', 'acme/2fa', 'acme/n2fa'];

        $namespaces = array_map([self::class, 'namespaceFor'], $names);

        // PHP namespaces are case-insensitive, so compare them that way.
        $this->assertCount(count($names), array_unique(array_map('strtolower', $namespaces)), implode(', ', $namespaces));
        foreach ($namespaces as $namespace) {
            $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\\\\EslSdk_[0-9a-f]{12}$/', $namespace);
        }
    }

    public function testThePackageNameDeterminesTheNamespace(): void
    {
        $this->assertSame(self::namespaceFor('acme/chirp'), self::namespaceFor('acme/chirp'), 'stable across installs');
        $this->assertSame(self::namespaceFor('acme/chirp'), self::namespaceFor('Acme/Chirp'), 'Composer package names are case-insensitive');
        $this->assertSame('Acme\\Chirp\\EslSdk_' . self::derived('acme/chirp'), self::namespaceFor('acme/chirp'));
    }

    public function testAnExplicitNamespaceWins(): void
    {
        [$code] = Isolation::install($this->plugin, 'lib/esl', 'Acme\\Chirp\\Licensing');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('namespace Acme\\Chirp\\Licensing;', (string) file_get_contents($this->plugin . '/lib/esl/LicenseSDK.php'));
    }

    public function testReinstallingReplacesAnOlderCopy(): void
    {
        Isolation::install($this->plugin);
        file_put_contents($this->plugin . '/lib/esl/Obsolete.php', '<?php // from an older release');

        [$code] = Isolation::install($this->plugin);

        $this->assertSame(0, $code);
        $this->assertFileDoesNotExist($this->plugin . '/lib/esl/Obsolete.php');
    }

    /**
     * keys/ is the one subdirectory an SDK copy has, and it holds files only.
     * Anything else stops the installer before it removes a thing.
     */
    public static function unexpectedEntries(): array
    {
        return [
            'another subdirectory'      => ['mkdir', 'extra'],
            'a subdirectory in keys'    => ['mkdir', 'keys/old'],
            'a symlinked keys'          => ['link-keys', 'keys'],
            'a symlinked file in keys'  => ['link-key', 'keys/esl_pk_900.pem'],
        ];
    }

    #[DataProvider('unexpectedEntries')]
    public function testACopyWithUnexpectedEntriesIsLeftAlone(string $kind, string $entry): void
    {
        Isolation::install($this->plugin);
        $lib     = $this->plugin . '/lib/esl';
        $outside = Isolation::tempDir('outside');
        file_put_contents($outside . '/keep.pem', 'kept');

        if ('mkdir' === $kind) {
            mkdir($lib . '/' . $entry, 0777, true);
        } elseif ('link-keys' === $kind) {
            Isolation::removeDir($lib . '/keys');
            if ( ! @symlink($outside, $lib . '/keys')) {
                $this->markTestSkipped('symlinks are not available');
            }
        } elseif ( ! @symlink($outside . '/keep.pem', $lib . '/' . $entry)) {
            $this->markTestSkipped('symlinks are not available');
        }
        $before = Isolation::sdkFiles($lib);

        [$code, $output] = Isolation::install($this->plugin);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('refusing to replace', $output);
        $this->assertSame($before, Isolation::sdkFiles($lib), 'nothing removed');
        $this->assertSame('kept', (string) file_get_contents($outside . '/keep.pem'));
        Isolation::removeDir($outside);
    }

    public function testADirectoryThatIsNotAnSdkCopyIsLeftAlone(): void
    {
        mkdir($this->plugin . '/src');
        file_put_contents($this->plugin . '/src/Plugin.php', '<?php // plugin code');

        [$code, $output] = Isolation::install($this->plugin, 'src');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('refusing', $output);
        $this->assertFileExists($this->plugin . '/src/Plugin.php');
    }

    public static function invalidUses(): array
    {
        return [
            'reserved namespace' => ['lib/esl', 'ESL\\SDK\\Mine'],
            'invalid namespace'  => ['lib/esl', 'Not A Namespace'],
            'no target'          => ['', null],
            'under vendor/'      => ['vendor/devuri/esl-license-sdk/lib/esl', null],
        ];
    }

    #[DataProvider('invalidUses')]
    public function testInvalidUseIsRejected(string $target, ?string $namespace): void
    {
        [$code] = Isolation::install($this->plugin, $target, $namespace);

        $this->assertSame(2, $code);
        $this->assertFileDoesNotExist($this->plugin . '/lib/esl');
        $this->assertFileDoesNotExist($this->plugin . '/vendor');
    }

    public function testRunsDirectlyWithoutComposer(): void
    {
        unlink($this->plugin . '/composer.json');

        [$code, $output] = Isolation::install($this->plugin, 'lib/esl', 'Acme\\Chirp\\EslSdk');

        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->plugin . '/lib/esl/init.php');
        $this->assertFileDoesNotExist($this->plugin . '/vendor');
    }

    public function testANamespaceIsRequiredWithoutAComposerName(): void
    {
        unlink($this->plugin . '/composer.json');

        [$code, $output] = Isolation::install($this->plugin);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('--namespace', $output);
    }
}
