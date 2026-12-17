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
        $this->assertStringContainsString('installed ESL SDK 1.0.0', $output);
        $this->assertStringContainsString($namespace, $output, 'namespace derived from composer.json');

        $source = glob(ESL_SDK_ROOT . '/lib/esl/*');
        $this->assertCount(count($source), glob($this->plugin . '/lib/esl/*'));
        foreach ($source as $file) {
            $this->assertSame(
                str_replace('namespace ESL\\SDK\\V1_0_0;', 'namespace ' . $namespace . ';', (string) file_get_contents($file)),
                (string) file_get_contents($this->plugin . '/lib/esl/' . basename($file)),
                basename($file) . ' differs only in its namespace'
            );
        }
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
