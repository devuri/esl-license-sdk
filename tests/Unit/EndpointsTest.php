<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_2_0\LicenseSDK;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The only routes that accept requests from outside: the ping the store calls
 * to verify a site during activation, and the heartbeat. Each permission
 * callback must refuse anything but the expected, signed request.
 */
final class EndpointsTest extends SdkTestCase
{
    private LicenseSDK $sdk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sdk = $this->sdk(['heartbeat' => true]);
    }

    private static function code($result): ?string
    {
        return $result instanceof WP_Error ? $result->get_error_code() : null;
    }

    private static function httpStatus($result): ?int
    {
        return $result instanceof WP_Error ? ($result->get_error_data()['status'] ?? null) : null;
    }

    private function ping(string $key = self::LICENSE_KEY, $product_id = self::PRODUCT_ID)
    {
        return $this->sdk->endpoints()->can_handle_ping(new WP_REST_Request(['license_key' => $key, 'product_id' => $product_id]));
    }

    // ── Ping ──────────────────────────────────────────────────────────────

    public function testPingIsRefusedWhenNoVerificationIsPending(): void
    {
        $result = $this->ping();

        $this->assertSame('not_initialized', self::code($result));
        $this->assertSame(503, self::httpStatus($result));
    }

    public function testPingRequiresThePendingLicenseKeyAndProduct(): void
    {
        $this->sdk->prepare_verification(self::LICENSE_KEY);

        $this->assertSame([403, 'invalid_license'], [self::httpStatus($r = $this->ping('WRONG-KEY')), self::code($r)]);
        $this->assertSame([404, 'invalid_product'], [self::httpStatus($r = $this->ping(self::LICENSE_KEY, 7)), self::code($r)]);
        $this->assertTrue($this->ping(self::LICENSE_KEY, (string) self::PRODUCT_ID));
    }

    public function testPingAnswersWithThisSitesInstance(): void
    {
        $this->sdk->prepare_verification(self::LICENSE_KEY);

        $response = $this->sdk->endpoints()->handle_ping(new WP_REST_Request(['license_key' => self::LICENSE_KEY, 'product_id' => self::PRODUCT_ID]));

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(200, $response->get_status());
        $this->assertSame(['ok' => true, 'code' => 'valid', 'status' => 'valid', 'product_id' => self::PRODUCT_ID, 'instance_id' => self::INSTANCE_ID], $response->get_data());
    }

    public function testFinishingVerificationClosesThePing(): void
    {
        $this->sdk->prepare_verification(self::LICENSE_KEY);
        $this->sdk->finish_verification();

        $this->assertSame('not_initialized', self::code($this->ping()));
    }

    public function testPendingVerificationExpiresAfterAnHour(): void
    {
        $this->sdk->prepare_verification(self::LICENSE_KEY);
        $this->transients->freezeTime(self::NOW + 3601);

        $this->assertSame('not_initialized', self::code($this->ping()));
    }

    public function testPingIsRateLimitedPerClient(): void
    {
        $this->sdk->prepare_verification(self::LICENSE_KEY);

        for ($i = 0; $i < 30; $i++) {
            $this->assertTrue($this->ping(), "request {$i}");
        }
        $limited = $this->ping();
        $this->assertSame([429, 'rate_limited'], [self::httpStatus($limited), self::code($limited)]);
        $this->assertSame(300, $limited->get_error_data()['retry_after']);

        $this->env->setRemoteAddress('198.51.100.20');
        $this->assertTrue($this->ping(), 'another client has its own budget');

        $this->env->setRemoteAddress('203.0.113.10');
        $this->env->advanceTime(301);
        $this->assertTrue($this->ping(), 'the window resets');
    }

    // ── Heartbeat ─────────────────────────────────────────────────────────

    private function signature(int $timestamp, string $secret = 'hb-secret'): string
    {
        return hash_hmac('sha256', $timestamp . "\n" . self::PRODUCT_ID . "\n" . self::INSTANCE_ID, $secret);
    }

    private function heartbeat(array $headers, array $params = [])
    {
        return $this->sdk->endpoints()->can_handle_heartbeat(new WP_REST_Request($params + ['product_slug' => self::SLUG, 'product_id' => self::PRODUCT_ID], $headers));
    }

    public function testAValidHeartbeatIsAccepted(): void
    {
        $this->activate($this->sdk);

        $this->assertTrue($this->heartbeat(['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)]));

        $response = $this->sdk->endpoints()->handle_heartbeat(new WP_REST_Request(['product_slug' => self::SLUG, 'product_id' => self::PRODUCT_ID], ['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)]));
        $this->assertSame(200, $response->get_status());
        $this->assertSame(['ok' => true, 'code' => 'healthy', 'message' => 'Site is operational', 'product_id' => self::PRODUCT_ID, 'license_status' => 'active'], $response->get_data());
    }

    public static function refusedHeartbeats(): array
    {
        $now = self::NOW;

        return [
            'no timestamp'         => [[], [], 'missing_timestamp'],
            'non-numeric time'     => [['X-ESL-Timestamp' => 'yesterday'], [], 'invalid_timestamp'],
            '5 minutes old'        => [['X-ESL-Timestamp' => (string) ($now - 301), 'sign' => $now - 301], [], 'stale_request'],
            '5 minutes ahead'      => [['X-ESL-Timestamp' => (string) ($now + 301), 'sign' => $now + 301], [], 'stale_request'],
            'no signature'         => [['X-ESL-Timestamp' => (string) $now], [], 'missing_signature'],
            'wrong secret'         => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now, 'secret' => 'other'], [], 'invalid_signature'],
            'signed other time'    => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now - 1], [], 'invalid_signature'],
            'no product slug'      => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now], ['product_slug' => ''], 'missing_product_slug'],
            'another product slug' => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now], ['product_slug' => 'other'], 'invalid_product_slug'],
            'another product id'   => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now], ['product_id' => 7], 'invalid_product'],
        ];
    }

    #[DataProvider('refusedHeartbeats')]
    public function testHeartbeatsAreRefused(array $headers, array $params, string $code): void
    {
        $this->activate($this->sdk);
        if (isset($headers['sign'])) {
            $headers['X-ESL-Signature'] = $this->signature($headers['sign'], $headers['secret'] ?? 'hb-secret');
        }
        unset($headers['sign'], $headers['secret']);

        $this->assertSame($code, self::code($this->heartbeat($headers, $params)));
    }

    public function testHeartbeatsAreRefusedWithoutAnActivatedLicense(): void
    {
        $this->assertSame('not_activated', self::code($this->heartbeat(['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)])));
    }

    public function testHeartbeatsAreRefusedWithoutAStoredSecret(): void
    {
        $this->sdk->save_license_data(['license_key' => self::LICENSE_KEY]);

        $this->assertSame('no_heartbeat_secret', self::code($this->heartbeat(['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)])));
    }

    public function testHeartbeatRouteIsRegisteredWithItsPermissionCheck(): void
    {
        $this->sdk->endpoints()->register_heartbeat_route();

        $route = $this->hooks->getRestRoutes()[0];
        $this->assertSame('/heartbeat/' . md5(self::SLUG . self::PRODUCT_ID), $route['route']);
        $this->assertSame([$this->sdk->endpoints(), 'can_handle_heartbeat'], $route['args']['permission_callback']);
    }
}
