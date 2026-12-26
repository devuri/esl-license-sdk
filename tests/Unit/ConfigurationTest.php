<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_4_0\LicenseSDK;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Configuration derived from the plugin header, the developer's config and
 * ESL's naming rules. Storage names must match ESL's exactly: they are how
 * existing activations are found.
 */
final class ConfigurationTest extends SdkTestCase
{
    private const HEADERS = ['name' => 'Acme Chirp', 'text_domain' => 'acme-chirp', 'update_uri' => 'https://store.example.com/'];
    private const CONFIG  = ['vendor' => 'acme', 'public_key' => 'PEM'];

    public static function requiredSettings(): array
    {
        return [
            'vendor'     => ['vendor'],
            'public_key' => ['public_key'],
        ];
    }

    #[DataProvider('requiredSettings')]
    public function testEachRequiredSettingIsEnforced(string $setting): void
    {
        $config = self::CONFIG;
        unset($config[$setting]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"' . $setting . '"');

        LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, $config);
    }

    public static function idSettings(): array
    {
        return ['product_id' => ['product_id'], 'id' => ['id']];
    }

    /** Products are named by slug; an ID setting stops registration with a clear message. */
    #[DataProvider('idSettings')]
    public function testAnIdSettingIsRefused(string $setting): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('products are identified by their slug: remove the "' . $setting . '" setting');

        LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, self::CONFIG + [$setting => 42]);
    }

    public function testAnIdOverrideIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ESL products are identified by their slug: remove the id override.');

        LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', 'PEM', ['id' => 42]);
    }

    public function testStoreUrlDefaultsToTheUpdateUri(): void
    {
        [, $store_url, , , , $overrides] = LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, self::CONFIG);

        $this->assertSame('https://store.example.com/', $store_url);
        $this->assertSame('https://store.example.com/', $overrides['update_uri']);
    }

    public function testExplicitStoreUrlWinsAndUpdateUriStillDrivesUpdates(): void
    {
        [, $store_url, , , , $overrides] = LicenseSDK::from_plugin_headers(
            self::BASENAME,
            self::HEADERS,
            self::CONFIG + ['store_url' => 'https://api.example.com']
        );

        $this->assertSame('https://api.example.com', $store_url);
        $this->assertSame('https://store.example.com/', $overrides['update_uri']);
    }

    public function testAStoreUrlIsRequiredWhenTheHeaderHasNoUpdateUri(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Update URI');

        LicenseSDK::from_plugin_headers(self::BASENAME, ['update_uri' => ''] + self::HEADERS, self::CONFIG);
    }

    public function testHeaderNameAndTextDomainBecomeOverridesUnlessConfigured(): void
    {
        $args = LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, self::CONFIG + ['name' => 'Custom']);

        $this->assertSame(
            [self::BASENAME, 'https://store.example.com/', 'acme', 'PEM', null, ['name' => 'Custom', 'text_domain' => 'acme-chirp', 'update_uri' => 'https://store.example.com/']],
            $args
        );
    }

    public function testOptionalSettingsPassThroughAsOverrides(): void
    {
        $args = LicenseSDK::from_plugin_headers(self::BASENAME, self::HEADERS, self::CONFIG + ['heartbeat' => true, 'cache_ttl' => 60, 'account_url' => null]);

        $this->assertTrue($args[5]['heartbeat']);
        $this->assertSame(60, $args[5]['cache_ttl']);
        $this->assertArrayHasKey('account_url', $args[5]);
        $this->assertArrayNotHasKey('vendor', $args[5]);
    }

    public static function storageNames(): array
    {
        // [basename, vendor, expected option key] — ESL's {vendor}_{slug}_license rule.
        return [
            'hyphenated slug'   => ['wp-chirp/wp-chirp.php', 'wpchirp', 'wpchirp_wp_chirp_license'],
            'mixed-case vendor' => ['acme-seo-pro/main.php', 'Acme_Co', 'acme_co_acme_seo_pro_license'],
            'short names'       => ['x/x.php', 'v', 'v_x_license'],
            'hyphenated vendor' => ['a1-b2/a1-b2.php', 'vendor-name', 'vendor-name_a1_b2_license'],
        ];
    }

    #[DataProvider('storageNames')]
    public function testOptionKeyFollowsEslNaming(string $basename, string $vendor, string $option_key): void
    {
        $this->assertSame($option_key, LicenseSDK::configure($basename, self::STORE_URL, $vendor, 'PEM')['option_key']);
    }

    public function testDefaultsMatchEslRegister(): void
    {
        $configuration = LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', 'PEM');

        $this->assertSame([
            'product' => [
                'slug'        => 'acme-chirp',
                'name'        => 'Acme Chirp',
                'store_url'   => self::STORE_URL,
                'update_uri'  => null,
                'public_key'  => 'PEM',
                'vendor'      => 'acme',
                'account_url' => 'https://store.example.com/esl-account/licenses/',
                'support_url' => null,
            ],
            'option_key'    => 'acme_acme_chirp_license',
            'cache_ttl'     => 0,
            'admin_notices' => ['text_domain' => 'acme-chirp'],
            'heartbeat'     => false,
        ], $configuration);
    }

    public function testOverrides(): void
    {
        $configuration = LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', 'PEM', [
            'slug'          => 'custom-slug',
            'option_key'    => 'custom_key',
            'text_domain'   => 'custom-td',
            'account_url'   => null,
            'support_url'   => 'https://help.example.com',
            'admin_notices' => ['expiry_warning_days' => 14],
            'heartbeat'     => true,
            'cache_ttl'     => '600',
        ]);

        $this->assertSame('custom-slug', $configuration['product']['slug']);
        $this->assertSame('custom_key', $configuration['option_key']);
        $this->assertNull($configuration['product']['account_url']);
        $this->assertSame('https://help.example.com', $configuration['product']['support_url']);
        $this->assertSame(['expiry_warning_days' => 14, 'text_domain' => 'custom-td'], $configuration['admin_notices']);
        $this->assertTrue($configuration['heartbeat']);
        $this->assertSame(600, $configuration['cache_ttl']);
    }

    public function testAdminNoticesCanBeTurnedOff(): void
    {
        $this->assertFalse(LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', 'PEM', ['admin_notices' => false])['admin_notices']);
    }

    public static function invalidProducts(): array
    {
        return [
            'an id'               => [['id' => 42]],
            'uppercase slug'      => [['slug' => 'Acme']],
            'relative store URL'  => [['store_url' => 'store.example.com']],
            'non-HTTP store URL'  => [['store_url' => 'ftp://store.example.com']],
            'empty public key'    => [['public_key' => ' ']],
            'empty vendor'        => [['vendor' => '']],
        ];
    }

    #[DataProvider('invalidProducts')]
    public function testInvalidProductConfigurationIsRejected(array $change): void
    {
        $product = $change + LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', 'PEM')['product'];

        $this->expectException(InvalidArgumentException::class);

        new LicenseSDK(self::BASENAME, $product, $this->options, $this->transients, $this->http, $this->env, $this->hooks);
    }
}
