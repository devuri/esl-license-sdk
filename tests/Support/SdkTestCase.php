<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Support;

use ESL\SDK\Tests\Doubles\InMemoryOptionStorage;
use ESL\SDK\Tests\Doubles\InMemoryTransientStorage;
use ESL\SDK\Tests\Doubles\MockEnvironment;
use ESL\SDK\Tests\Doubles\MockHttpClient;
use ESL\SDK\Tests\Doubles\NullHooks;
use ESL\SDK\V0_4_0\LicenseSDK;
use PHPUnit\Framework\TestCase;

/**
 * An SDK instance wired to in-memory doubles, plus signed store responses.
 */
abstract class SdkTestCase extends TestCase
{
    protected const NOW         = 1797508800;              // 2026-12-17 12:00:00 UTC
    protected const STORE_URL   = 'https://store.example.com/';
    protected const API         = 'https://store.example.com/wp-json/esl/v1';
    protected const BASENAME    = 'acme-chirp/acme-chirp.php';
    protected const SLUG        = 'acme-chirp';
    protected const INSTANCE_ID = 'abababababababababababababababababababababababababababababababab';
    protected const LICENSE_KEY = 'ESL-AAAA-BBBB-CCCC';
    protected const EXPIRES_AT  = '2027-12-17 00:00:00';

    protected InMemoryOptionStorage $options;
    protected InMemoryTransientStorage $transients;
    protected MockHttpClient $http;
    protected MockEnvironment $env;
    protected NullHooks $hooks;

    protected function setUp(): void
    {
        $this->options    = new InMemoryOptionStorage(['esl_acme_instance_id' => self::INSTANCE_ID]);
        $this->transients = new InMemoryTransientStorage();
        $this->transients->freezeTime(self::NOW);
        $this->http  = new MockHttpClient();
        $this->env   = new MockEnvironment('https://client.example', self::NOW);
        $this->hooks = new NullHooks();
    }

    /**
     * Build and wire an SDK instance the way register() does, on the doubles.
     */
    protected function sdk(array $overrides = [], string $basename = self::BASENAME, string $vendor = 'acme'): LicenseSDK
    {
        $configuration = LicenseSDK::configure($basename, self::STORE_URL, $vendor, self::key('store-public.pem'), $overrides);
        $sdk = new LicenseSDK($basename, $configuration['product'], $this->options, $this->transients, $this->http, $this->env, $this->hooks);

        return $sdk->apply($configuration);
    }

    protected static function key(string $name): string
    {
        return (string) file_get_contents(ESL_SDK_FIXTURES . '/keys/' . $name);
    }

    /**
     * Sign like the ESL server's LicenseSigner: RSA-SHA256 over
     * license_status|expires_at|instance_id|product_slug|is_activated
     * (is_activated "1" only for boolean true), base64-encoded.
     */
    protected static function sign(array $payload, string $private_key = 'store-private.pem'): string
    {
        $canonical = implode('|', [
            (string) ($payload['license_status'] ?? ''),
            (string) ($payload['expires_at'] ?? ''),
            (string) ($payload['instance_id'] ?? ''),
            (string) ($payload['product_slug'] ?? ''),
            true === ($payload['is_activated'] ?? null) ? '1' : '0',
        ]);
        openssl_sign($canonical, $signature, openssl_pkey_get_private(self::key($private_key)), OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /**
     * A signed activation/status response as the ESL server sends it.
     *
     * @param array $data     Fields to change after signing (simulates tampering).
     * @param array $signed   Fields to change before signing.
     */
    protected static function licenseResponse(array $data = [], array $signed = [], string $private_key = 'store-private.pem'): array
    {
        $payload = $signed + [
            'license_status' => 'active',
            'expires_at'     => self::EXPIRES_AT,
            'instance_id'    => self::INSTANCE_ID,
            'product_slug'   => self::SLUG,
            'is_activated'   => true,
        ];

        return [
            'ok'      => true,
            'code'    => 'license_valid',
            'message' => 'OK',
            'data'    => $data + $payload + [
                'seat_limit'       => 3,
                'seats_used'       => 1,
                'heartbeat_secret' => 'hb-secret',
                'signed_token'     => self::sign($payload, $private_key),
            ],
        ];
    }

    protected function activate(LicenseSDK $sdk): array
    {
        $this->http->addJsonResponse('/license/activate', self::licenseResponse());

        return $sdk->activate(self::LICENSE_KEY);
    }

    /** The JSON body of the n-th recorded request. */
    protected function requestBody(int $index = -1): array
    {
        $history = $this->http->getRequestHistory();
        $request = $history[$index < 0 ? count($history) + $index : $index];

        return json_decode((string) ($request['args']['body'] ?? '{}'), true);
    }

    protected function updateMetadata(array $overrides = []): array
    {
        return $overrides + [
            'product_slug' => self::SLUG,
            'slug'         => self::SLUG,
            'name'         => 'Acme Chirp',
            'version'      => '2.0.0',
            'new_version'  => '2.0.0',
            'checksum'     => hash('sha256', 'package-bytes'),
            'size'         => strlen('package-bytes'),
            'requires'     => '6.0',
            'requires_php' => '8.1',
            'tested'       => '6.9',
            'url'          => 'https://store.example.com/product/acme-chirp',
        ];
    }
}
