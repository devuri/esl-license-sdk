<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\Isolation;
use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_2_0\BundledPublicKeys;
use ESL\SDK\V0_2_0\LicenseSDK;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * public_key_id: a bundled PEM file in keys/, named by its permanent ID, stands in for
 * the public_key setting. The result downstream is exactly what passing that
 * PEM as public_key gives.
 *
 * The keys actually shipped in lib/esl/keys/ are discovered, not listed, so adding a
 * key file needs no new test.
 */
final class BundledPublicKeysTest extends SdkTestCase
{
    private const HEADERS = ['name' => 'Acme Chirp', 'text_domain' => 'acme-chirp', 'update_uri' => 'https://store.example.com/'];

    /** Independent of BundledPublicKeys::ID_PATTERN on purpose. */
    private const SHIPPED_KEY_FILE = '/^esl_pk_(00[1-9]|0[1-9][0-9]|[1-9][0-9]{2}|[1-9][0-9]{3,})\.pem$/';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = Isolation::tempDir('keys');
        Isolation::addKeys($this->dir, ['esl_pk_001' => 'store-public.pem', 'esl_pk_002' => 'other-public.pem']);
    }

    protected function tearDown(): void
    {
        Isolation::removeDir($this->dir);
    }

    private static function config(array $settings): array
    {
        return ['product_id' => 42, 'vendor' => 'acme'] + $settings;
    }

    // ── Resolution ────────────────────────────────────────────────────────

    public function testAKnownIdResolvesToItsPem(): void
    {
        $config = BundledPublicKeys::resolve(self::config(['public_key_id' => 'esl_pk_001', 'heartbeat' => true]), $this->dir);

        $this->assertSame(['product_id' => 42, 'vendor' => 'acme', 'heartbeat' => true, 'public_key' => self::key('store-public.pem')], $config);
        $this->assertArrayNotHasKey('public_key_id', $config, 'public_key_id is not passed downstream');
    }

    public function testEachIdResolvesToItsOwnFile(): void
    {
        $this->assertSame(self::key('store-public.pem'), BundledPublicKeys::get('esl_pk_001', $this->dir));
        $this->assertSame(self::key('other-public.pem'), BundledPublicKeys::get('esl_pk_002', $this->dir));
        $this->assertSame(self::key('store-public.pem'), BundledPublicKeys::get('esl_pk_001', $this->dir . '/'), 'trailing separator');
    }

    public function testIdsGrowPastThreeDigits(): void
    {
        Isolation::addKeys($this->dir, ['esl_pk_010' => 'store-public.pem', 'esl_pk_999' => 'store-public.pem', 'esl_pk_1000' => 'other-public.pem', 'esl_pk_12345' => 'other-public.pem']);

        foreach (['esl_pk_010', 'esl_pk_999', 'esl_pk_1000', 'esl_pk_12345'] as $id) {
            $this->assertStringStartsWith('-----BEGIN PUBLIC KEY-----', BundledPublicKeys::get($id, $this->dir), $id);
        }
    }

    public function testResolvingAnIdEqualsSupplyingItsPem(): void
    {
        $by_id  = BundledPublicKeys::resolve(self::config(['public_key_id' => 'esl_pk_001']), $this->dir);
        $by_pem = self::config(['public_key' => self::key('store-public.pem')]);

        $this->assertSame(
            LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, $by_pem),
            LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, $by_id)
        );
    }

    public function testAResolvedKeyVerifiesLicensesLikeTheSuppliedPem(): void
    {
        $results = [];
        foreach (['by id' => ['public_key_id' => 'esl_pk_001'], 'by pem' => ['public_key' => self::key('store-public.pem')]] as $how => $setting) {
            parent::setUp(); // fresh doubles for each way of configuring the key
            $args = LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, BundledPublicKeys::resolve(self::config($setting), $this->dir));
            $configuration = LicenseSDK::configure($args[0], $args[1], $args[2], $args[3], $args[4], $args[6]);
            $sdk = (new LicenseSDK(self::BASENAME, $configuration['product'], $this->options, $this->transients, $this->http, $this->env, $this->hooks))->apply($configuration);

            $results[$how] = [$this->activate($sdk), $sdk->is_license_valid(), $this->options->get('acme_acme_chirp_license')];
        }

        $this->assertTrue($results['by id'][1], 'a license signed by the store verifies');
        $this->assertSame($results['by pem'], $results['by id']);
    }

    public function testAnotherBundledKeyDoesNotVerifyTheStoresLicenses(): void
    {
        $args = LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, BundledPublicKeys::resolve(self::config(['public_key_id' => 'esl_pk_002']), $this->dir));
        $configuration = LicenseSDK::configure($args[0], $args[1], $args[2], $args[3], $args[4], $args[6]);
        $sdk = (new LicenseSDK(self::BASENAME, $configuration['product'], $this->options, $this->transients, $this->http, $this->env, $this->hooks))->apply($configuration);

        $this->activate($sdk);

        $this->assertFalse($sdk->is_license_valid(), 'only the one named key is used: no fallback to other bundled keys');
    }

    // ── Existing configurations ───────────────────────────────────────────

    public function testAPemAloneIsPassedThroughUnchanged(): void
    {
        $config = self::config(['public_key' => self::key('store-public.pem'), 'cache_ttl' => 60]);

        $this->assertSame($config, BundledPublicKeys::resolve($config, $this->dir));
    }

    public function testNeitherSettingStillGivesTheRequiredKeyError(): void
    {
        $config = BundledPublicKeys::resolve(self::config([]), $this->dir);

        $this->assertSame(self::config([]), $config);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ESL SDK: the "public_key" setting is required.');

        LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, $config);
    }

    public static function conflictingSettings(): array
    {
        return [
            'both set'           => [['public_key' => 'PEM', 'public_key_id' => 'esl_pk_001']],
            'empty public_key'   => [['public_key' => '', 'public_key_id' => 'esl_pk_001']],
            'null public_key'    => [['public_key' => null, 'public_key_id' => 'esl_pk_001']],
            'unknown key id'     => [['public_key' => 'PEM', 'public_key_id' => 'esl_pk_777']],
        ];
    }

    #[DataProvider('conflictingSettings')]
    public function testPublicKeyAndPublicKeyIdTogetherAreRejected(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('set either "public_key" or "public_key_id", not both');

        BundledPublicKeys::resolve(self::config($settings), $this->dir);
    }

    // ── Rejected IDs and key files ────────────────────────────────────────

    public static function invalidIds(): array
    {
        return [
            'empty'               => [''],
            'null'                => [null],
            'integer'             => [1],
            'array'               => [['esl_pk_001']],
            'two digits'          => ['esl_pk_01'],
            'one digit'           => ['esl_pk_1'],
            'zero'                => ['esl_pk_000'],
            'extra leading zero'  => ['esl_pk_0001'],
            'uppercase'           => ['ESL_PK_001'],
            'with extension'      => ['esl_pk_001.pem'],
            'parent directory'    => ['../esl_pk_001'],
            'absolute path'       => ['/etc/passwd'],
            'directory separator' => ['esl_pk_001/'],
            'backslash'           => ['esl_pk_001\\'],
            'trailing newline'    => ["esl_pk_001\n"],
            'null byte'           => ["esl_pk_001\0"],
            'space'               => ['esl_pk_001 '],
            'letters'             => ['esl_pk_abc'],
            'non-ASCII digits'    => ['esl_pk_١٢٣'],
            'other prefix'        => ['pk_001'],
            'stream wrapper'      => ['php://filter/resource=esl_pk_001'],
        ];
    }

    #[DataProvider('invalidIds')]
    public function testInvalidIdsAreRejected($id): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"public_key_id" must be a bundled key ID such as "esl_pk_001"');

        BundledPublicKeys::resolve(self::config(['public_key_id' => $id]), $this->dir);
    }

    public function testAnUnknownIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('this SDK copy has no bundled public key "esl_pk_003"');

        BundledPublicKeys::resolve(self::config(['public_key_id' => 'esl_pk_003']), $this->dir);
    }

    public function testASymlinkedKeyFileIsRejected(): void
    {
        if ( ! @symlink(ESL_SDK_FIXTURES . '/keys/store-public.pem', $this->dir . '/keys/esl_pk_004.pem')) {
            $this->markTestSkipped('symlinks are not available');
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no bundled public key "esl_pk_004"');

        BundledPublicKeys::get('esl_pk_004', $this->dir);
    }

    public function testOnlyTheKeysDirectoryIsSearched(): void
    {
        copy(ESL_SDK_FIXTURES . '/keys/store-public.pem', $this->dir . '/esl_pk_007.pem');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no bundled public key "esl_pk_007"');

        BundledPublicKeys::get('esl_pk_007', $this->dir);
    }

    public function testASymlinkedKeysDirectoryIsRejected(): void
    {
        $elsewhere = Isolation::tempDir('elsewhere');
        Isolation::addKeys($elsewhere, ['esl_pk_001' => 'store-public.pem']);
        Isolation::removeDir($this->dir . '/keys');
        if ( ! @symlink($elsewhere . '/keys', $this->dir . '/keys')) {
            Isolation::removeDir($elsewhere);
            $this->markTestSkipped('symlinks are not available');
        }

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('no bundled public key "esl_pk_001"');

            BundledPublicKeys::get('esl_pk_001', $this->dir);
        } finally {
            unlink($this->dir . '/keys');
            Isolation::removeDir($elsewhere);
        }
    }

    public function testADirectoryNamedLikeAKeyIsRejected(): void
    {
        mkdir($this->dir . '/keys/esl_pk_005.pem');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no bundled public key "esl_pk_005"');

        BundledPublicKeys::get('esl_pk_005', $this->dir);
    }

    public static function invalidKeyFiles(): array
    {
        $rsa_1024 = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]))['key'];
        $store    = (string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-public.pem');
        $other    = (string) file_get_contents(ESL_SDK_FIXTURES . '/keys/other-public.pem');

        return [
            'RSA private key'      => [(string) file_get_contents(ESL_SDK_FIXTURES . '/keys/store-private.pem')],
            'EC public key'        => [(string) file_get_contents(ESL_SDK_FIXTURES . '/keys/ec-public.pem')],
            'Ed25519 public key'   => [(string) file_get_contents(ESL_SDK_FIXTURES . '/keys/ed25519-public.pem')],
            'RSA key under 2048'   => [$rsa_1024],
            'two keys in one file' => [$store . $other],
            'text before the key'  => ["store key:\n" . $store],
            'corrupt body'         => [str_replace('M', '!', $store)],
            'not a key'            => ['REPLACE-WITH-YOUR-STORE-PUBLIC-KEY'],
            'empty file'           => [''],
            'oversized file'       => [str_repeat("\n", 20000) . $store],
        ];
    }

    #[DataProvider('invalidKeyFiles')]
    public function testInvalidKeyFilesAreRejected(string $contents): void
    {
        file_put_contents($this->dir . '/keys/esl_pk_006.pem', $contents);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/ESL SDK: the bundled public key "esl_pk_006" (is not a valid RSA public key|could not be read)/');

        BundledPublicKeys::resolve(self::config(['public_key_id' => 'esl_pk_006']), $this->dir);
    }

    // ── The keys shipped in lib/esl/keys ──────────────────────────────────

    /** @return array<string, string> ID => path, for every bundled key file. */
    private static function shippedKeys(): array
    {
        $keys = [];
        foreach (glob(ESL_SDK_ROOT . '/lib/esl/keys/*.pem') ?: [] as $file) {
            $keys[basename($file, '.pem')] = $file;
        }

        return $keys;
    }

    public function testTheLibraryHoldsOnlyPhpFilesAndTheKeysDirectory(): void
    {
        $unexpected = [];
        foreach (array_diff(scandir(ESL_SDK_ROOT . '/lib/esl') ?: [], ['.', '..']) as $name) {
            $path = ESL_SDK_ROOT . '/lib/esl/' . $name;
            $ok   = 'keys' === $name
                ? is_dir($path) && ! is_link($path)
                : is_file($path) && ! is_link($path) && 1 === preg_match('/^[A-Za-z]+\.php$/', $name);
            if ( ! $ok) {
                $unexpected[] = $name;
            }
        }

        $this->assertSame([], $unexpected, 'lib/esl holds PHP files and the keys directory only');
    }

    public function testTheKeysDirectoryHoldsOnlyNamedPublicKeys(): void
    {
        $dir = ESL_SDK_ROOT . '/lib/esl/keys';
        $this->assertDirectoryExists($dir);

        $unexpected = [];
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            if ( ! is_file($dir . '/' . $name) || is_link($dir . '/' . $name) || 1 !== preg_match(self::SHIPPED_KEY_FILE, $name)) {
                $unexpected[] = $name;
            }
        }

        $this->assertSame([], $unexpected, 'lib/esl/keys holds esl_pk_NNN.pem public keys only');
    }

    public function testEveryShippedKeyIsAnRsaPublicKeyAndResolves(): void
    {
        $fingerprints = [];
        foreach (self::shippedKeys() as $id => $file) {
            $pem = (string) file_get_contents($file);

            $this->assertStringNotContainsString('PRIVATE', $pem, "{$id}: never bundle a private key");
            $this->assertTrue(BundledPublicKeys::is_rsa_public_key($pem), "{$id}: one PEM RSA public key of at least 2048 bits");

            $details = openssl_pkey_get_details(openssl_pkey_get_public($pem));
            $this->assertSame(OPENSSL_KEYTYPE_RSA, $details['type'], $id);
            $this->assertGreaterThanOrEqual(2048, $details['bits'], $id);

            $this->assertSame($pem, BundledPublicKeys::get($id, ESL_SDK_ROOT . '/lib/esl'), "{$id} resolves to its file");
            $this->assertSame(
                ['product_id' => 42, 'vendor' => 'acme', 'public_key' => $pem],
                BundledPublicKeys::resolve(self::config(['public_key_id' => $id]), ESL_SDK_ROOT . '/lib/esl'),
                "{$id} resolves as the PEM would be supplied"
            );

            $fingerprints[$id] = hash('sha256', $details['key']);
        }

        $this->assertSame(count($fingerprints), count(array_unique($fingerprints)), 'each key is bundled under one ID only: ' . json_encode($fingerprints));
    }

    /**
     * IDs are permanent: a key file that any release tag shipped must still
     * hold the same key. Needs the git history; skipped in an exported package.
     */
    public function testReleasedKeysAreNeverChangedOrReassigned(): void
    {
        $git = 'git -C ' . escapeshellarg(ESL_SDK_ROOT);
        exec($git . ' rev-parse --show-toplevel 2>/dev/null', $top, $code);
        if (0 !== $code || realpath($top[0] ?? '') !== realpath(ESL_SDK_ROOT)) {
            $this->markTestSkipped('no SDK git history to compare released keys with');
        }

        exec($git . ' tag --list 2>/dev/null', $tags);
        $changed = [];
        $checked = 0;
        foreach ($tags as $tag) {
            exec($git . ' ls-tree -r --name-only ' . escapeshellarg($tag) . ' lib/esl/keys/ 2>/dev/null', $files);
            foreach (preg_grep('#^lib/esl/keys/esl_pk_[0-9]+\.pem$#', $files) as $path) {
                $released = (string) shell_exec($git . ' show ' . escapeshellarg($tag . ':./' . $path) . ' 2>/dev/null');
                $current  = is_file(ESL_SDK_ROOT . '/' . $path) ? (string) file_get_contents(ESL_SDK_ROOT . '/' . $path) : null;
                ++$checked;
                if (null !== $current && str_replace("\r", '', $released) !== str_replace("\r", '', $current)) {
                    $changed[] = "{$path} differs from {$tag}";
                }
            }
            $files = [];
        }

        $this->assertSame([], $changed, "a released key ID keeps its key; a new key gets a new ID ({$checked} released key files checked)");
    }
}
