<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Reference;

use ESL\SDK\Tests\Doubles as Sdk;
use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_4_0\LicenseSDK;
use LicenseServer\Connect\LicenseSDK as EslLicenseSDK;
use LicenseServer\Connect\Testing as Esl;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_REST_Request;

/**
 * Behavioural parity with ESL's own client (the reference implementation).
 *
 * Each scenario runs against ESL's LicenseSDK on ESL's own test doubles and
 * against the SDK on the ported doubles, with identical store responses. The
 * requests sent, the data stored and the results returned must be identical.
 * Runs when ESL_REFERENCE points at an ESL plugin checkout; skipped otherwise.
 */
final class EslParityTest extends SdkTestCase
{
    /** @var array{sdk: object, options: object, transients: object, http: object, env: object, hooks: object} */
    private array $esl;

    protected function setUp(): void
    {
        if ( ! class_exists(EslLicenseSDK::class)) {
            $this->markTestSkipped('Set ESL_REFERENCE to an Easy Software License checkout to compare with ESL.');
        }
        parent::setUp();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    }

    /**
     * Both clients for the same plugin, wired the same way.
     *
     * @return array{0: EslLicenseSDK, 1: LicenseSDK}
     */
    private function pair(array $overrides = []): array
    {
        $configuration = LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', self::key('store-public.pem'), $overrides);

        $this->esl = [
            'options'    => new Esl\InMemoryOptionStorage(['esl_acme_instance_id' => self::INSTANCE_ID]),
            'transients' => new Esl\InMemoryTransientStorage(),
            'http'       => new Esl\MockHttpClient(),
            'env'        => new Esl\MockEnvironment('https://client.example', 'https://client.example/wp-admin/', self::NOW),
            'hooks'      => new Esl\NullHooks(),
        ];
        $this->esl['transients']->freezeTime(self::NOW);
        $esl = new EslLicenseSDK(self::BASENAME, $configuration['product'], $this->esl['options'], $this->esl['transients'], $this->esl['http'], $this->esl['env'], $this->esl['hooks']);
        $esl->with_option_storage($configuration['option_key']);
        $esl->with_auto_updates($configuration['cache_ttl']);
        $esl->with_admin_notices($configuration['admin_notices']);
        $esl->init_pingback();
        if ($configuration['heartbeat']) {
            $esl->init_heartbeat();
        }

        return [$esl, $this->sdk($overrides)];
    }

    /** Give both clients the same store response. */
    private function respond(string $pattern, array $json, int $code = 200): void
    {
        $this->esl['http']->addJsonResponse($pattern, $json, $code);
        $this->http->addJsonResponse($pattern, $json, $code);
    }

    private static function norm($value)
    {
        if ($value instanceof \WP_Error) {
            return ['WP_Error', $value->get_error_code(), $value->get_error_message(), $value->get_error_data()];
        }
        if ($value instanceof \WP_REST_Response) {
            return ['Response', $value->get_status(), $value->get_data()];
        }
        if (is_object($value)) {
            return ['object', (array) $value];
        }

        return $value;
    }

    private function assertSameState(string $step): void
    {
        $this->assertSame($this->esl['http']->getRequestHistory(), $this->http->getRequestHistory(), "{$step}: requests");
        $this->assertSame($this->esl['options']->all(), $this->options->all(), "{$step}: options");
        $this->assertSame($this->esl['transients']->all(), $this->transients->all(), "{$step}: transients");
    }

    public function testLicensingLifecycle(): void
    {
        [$esl, $sdk] = $this->pair();
        $this->respond('/license/activate', self::licenseResponse());
        $this->respond('/license/check', self::licenseResponse(['seats_used' => 2], ['expires_at' => '2028-01-01 00:00:00']));
        $this->respond('/license/deactivate', ['ok' => true, 'code' => 'license_deactivated', 'message' => 'Deactivated']);

        $steps = [
            ['activate', [self::LICENSE_KEY]],
            ['is_license_valid', []],
            ['get_license_data', []],
            ['get_available_seats', []],
            ['status', []],
            ['is_license_valid', []],
            ['authorize_package', [hash('sha256', 'pkg')]],
            ['deactivate', []],
            ['is_license_valid', []],
            ['authorize_package', [hash('sha256', 'pkg')]],
        ];
        foreach ($steps as [$method, $args]) {
            $this->assertSame(self::norm($esl->$method(...$args)), self::norm($sdk->$method(...$args)), $method);
            $this->assertSameState($method);
        }
    }

    public static function tamperings(): array
    {
        return [
            'status'      => [['license_status' => 'lifetime'], []],
            'instance'    => [[], ['instance_id' => str_repeat('cd', 32)]],
            'product'     => [[], ['product_slug' => 'other']],
            'token'       => [['signed_token' => 'Zm9yZ2Vk'], []],
            'api error'   => [['_error' => true], []],
        ];
    }

    #[DataProvider('tamperings')]
    public function testRejectedActivations(array $after, array $before): void
    {
        [$esl, $sdk] = $this->pair();
        if (isset($after['_error'])) {
            $this->respond('/license/activate', ['code' => 'license_expired', 'message' => 'License has expired'], 403);
        } else {
            $this->respond('/license/activate', self::licenseResponse($after, $before));
        }

        $this->assertSame(self::norm($esl->activate(self::LICENSE_KEY)), self::norm($sdk->activate(self::LICENSE_KEY)));
        $this->assertSameState('activate');
    }

    public function testUpdates(): void
    {
        [$esl, $sdk] = $this->pair(['cache_ttl' => 600]);
        $this->respond('/license/activate', self::licenseResponse());
        $esl->activate(self::LICENSE_KEY);
        $sdk->activate(self::LICENSE_KEY);
        $this->respond('/updates/', ['ok' => true, 'data' => $this->updateMetadata(['sections' => ['changelog' => 'x']])]);

        $this->assertSame(self::norm($esl->handle_update_check(false, ['Version' => '1.0.0'], self::BASENAME, [])), self::norm($sdk->updater()->handle_update_check(false, ['Version' => '1.0.0'], self::BASENAME, [])));
        $this->assertSame(self::norm($esl->filter_plugins_api(false, 'plugin_information', (object) ['slug' => self::SLUG])), self::norm($sdk->updater()->filter_plugins_api(false, 'plugin_information', (object) ['slug' => self::SLUG])));
        $this->assertSame($esl->get_update(), $sdk->get_update());
        $this->assertSameState('updates');
    }

    public static function downloads(): array
    {
        $package = "PK\x03\x04 bytes";

        return [
            'verified'          => [[], $package],
            'size mismatch'     => [['size' => 1], $package],
            'checksum mismatch' => [[], strrev($package)],
            'plain http'        => [['package' => 'http://cdn.example.com/p.zip'], $package],
            'other checksum'    => [['checksum' => str_repeat('0', 64)], $package],
        ];
    }

    #[DataProvider('downloads')]
    public function testPackageDownloads(array $authorization, string $bytes): void
    {
        [$esl, $sdk] = $this->pair();
        $this->respond('/license/activate', self::licenseResponse());
        $esl->activate(self::LICENSE_KEY);
        $sdk->activate(self::LICENSE_KEY);
        $package = "PK\x03\x04 bytes";
        $this->respond('/package/authorize', ['ok' => true, 'data' => $authorization + ['version' => '2.0.0', 'checksum' => hash('sha256', $package), 'size' => strlen($package), 'package' => 'https://cdn.example.com/p.zip']]);

        $results = [];
        foreach ([[$esl, $this->esl['http']], [$sdk->updater(), $this->http]] as [$client, $http]) {
            $file = (string) tempnam(sys_get_temp_dir(), 'esl-parity-');
            file_put_contents($file, $bytes);
            $http->addDownloadResponse('cdn.example.com', $file);
            $result    = $client->handle_package_download(false, 'esl://package/acme-chirp/' . hash('sha256', $package));
            $results[] = [is_string($result) ? 'file' : self::norm($result), is_file($file)];
            @unlink($file);
        }

        $this->assertSame($results[0], $results[1]);
        $this->assertSame(
            array_map(static fn ($r) => array_diff_key($r, ['url' => 1]) + ['url' => 'DOWNLOAD' === $r['method'] ? 'cdn' : $r['url']], $this->esl['http']->getRequestHistory()),
            array_map(static fn ($r) => array_diff_key($r, ['url' => 1]) + ['url' => 'DOWNLOAD' === $r['method'] ? 'cdn' : $r['url']], $this->http->getRequestHistory())
        );
    }

    public function testPingAndHeartbeatPermissions(): void
    {
        [$esl, $sdk] = $this->pair(['heartbeat' => true]);
        $this->env->setTimestamp(time());       // ESL's endpoints read the real clock
        $this->respond('/license/activate', self::licenseResponse());
        $esl->activate(self::LICENSE_KEY);
        $sdk->activate(self::LICENSE_KEY);
        // The credential, as post() holds it during a domain-checked request.
        $esl->set_pingback_transient(self::LICENSE_KEY, EslLicenseSDK::PINGBACK_TTL);
        $sdk->set_pingback_transient(self::LICENSE_KEY, LicenseSDK::PINGBACK_TTL);

        $now  = time();
        $sign = static fn (int $ts, string $secret = 'hb-secret', string $slug = self::SLUG) => hash_hmac('sha256', $ts . "\n" . $slug . "\n" . self::INSTANCE_ID, $secret);
        $pings = [
            ['license_key' => self::LICENSE_KEY, 'product_slug' => self::SLUG],
            ['license_key' => 'WRONG', 'product_slug' => self::SLUG],
            ['license_key' => self::LICENSE_KEY, 'product_slug' => 'other'],
            ['license_key' => self::LICENSE_KEY],
        ];
        foreach ($pings as $params) {
            $request = new WP_REST_Request($params);
            $this->assertSame(self::norm($esl->can_handle_ping($request)), self::norm($sdk->endpoints()->can_handle_ping($request)), json_encode($params));
            $this->assertSame(self::norm($esl->handle_ping($request)), self::norm($sdk->endpoints()->handle_ping($request)));
        }

        $beats = [
            [],
            ['X-ESL-Timestamp' => (string) ($now - 600), 'X-ESL-Signature' => $sign($now - 600)],
            ['X-ESL-Timestamp' => (string) $now, 'X-ESL-Signature' => $sign($now, 'other')],
            ['X-ESL-Timestamp' => (string) $now, 'X-ESL-Signature' => $sign($now, 'hb-secret', 'other')],
            ['X-ESL-Timestamp' => (string) $now, 'X-ESL-Signature' => $sign($now)],
        ];
        foreach ($beats as $headers) {
            $request = new WP_REST_Request(['product_slug' => self::SLUG], $headers);
            $this->assertSame(self::norm($esl->can_handle_heartbeat($request)), self::norm($sdk->endpoints()->can_handle_heartbeat($request)), json_encode($headers));
            $this->assertSame(self::norm($esl->handle_heartbeat($request)), self::norm($sdk->endpoints()->handle_heartbeat($request)));
        }
    }

    /**
     * The endpoints the store domain-checks, the credential's lifetime and the
     * callback addresses are ESL's. ESL's own tests hold its list equal to the
     * store routes that call verify_product_domain().
     */
    public function testDomainCheckContractIsEsls(): void
    {
        $this->assertSame(EslLicenseSDK::DOMAIN_CHECKED_ENDPOINTS, LicenseSDK::DOMAIN_CHECKED_ENDPOINTS);
        $this->assertSame(EslLicenseSDK::PINGBACK_TTL, LicenseSDK::PINGBACK_TTL);

        [$esl, $sdk] = $this->pair(['heartbeat' => true]);
        $this->assertSame(\LicenseServer\PingbackHelper::buildRouteId(self::SLUG), $sdk->get_route_id());
        $this->assertSame($esl->get_ping_url(), $sdk->get_ping_url());
        $this->assertSame(\LicenseServer\PingbackHelper::buildPingUrl('https://client.example', self::SLUG), $sdk->get_ping_url());
    }

    public function testStoredStateFixtureIsWhatEslStores(): void
    {
        [$esl] = $this->pair();
        $this->esl['options']->update('esl_acme_instance_id_backup', self::INSTANCE_ID);
        $this->respond('/license/activate', self::licenseResponse());
        $esl->activate(self::LICENSE_KEY);

        $fixture = json_decode((string) file_get_contents(ESL_SDK_FIXTURES . '/esl-activated-options.json'), true);
        $this->assertSame($fixture['options'], $this->esl['options']->all());
    }

    public function testTestSigningMatchesEslsLicenseSigner(): void
    {
        foreach ([true, false] as $activated) {
            $payload = ['license_status' => 'active', 'expires_at' => self::EXPIRES_AT, 'instance_id' => self::INSTANCE_ID, 'product_slug' => self::SLUG, 'is_activated' => $activated];

            $this->assertSame(\LicenseServer\Signing\LicenseSigner::sign($payload, self::key('store-private.pem')), self::sign($payload));
        }
    }

    public function testLicenseVerifierIsEslsFile(): void
    {
        $reference = (new \ReflectionClass(\LicenseServer\Connect\LicenseVerifier::class))->getFileName();

        $this->assertSame(
            str_replace('namespace LicenseServer\\Connect;', '', (string) file_get_contents($reference)),
            str_replace('namespace ESL\\SDK\\V0_4_0;', '', (string) file_get_contents(ESL_SDK_ROOT . '/lib/esl/LicenseVerifier.php'))
        );
    }
}
