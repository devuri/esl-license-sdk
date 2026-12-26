<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_4_0\LicenseSDK;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The only routes that accept requests from outside: the ping the store calls
 * to verify a site while it answers a domain-checked request, and the
 * heartbeat. Each permission callback must refuse anything but the expected
 * request. Here the credential is stored directly, as post() stores it for
 * the length of such a request (DomainCheckTest covers post() itself).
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

    private function ping(string $key = self::LICENSE_KEY, $product_slug = self::SLUG)
    {
        return $this->sdk->endpoints()->can_handle_ping(new WP_REST_Request(['license_key' => $key, 'product_slug' => $product_slug]));
    }

    private function holdCredential(): void
    {
        $this->sdk->set_pingback_transient(self::LICENSE_KEY, LicenseSDK::PINGBACK_TTL);
    }

    // ── Ping ──────────────────────────────────────────────────────────────

    public function testPingIsRefusedWhenNoRequestIsInFlight(): void
    {
        $result = $this->ping();

        $this->assertSame('not_initialized', self::code($result));
        $this->assertSame(503, self::httpStatus($result));
    }

    public function testPingRequiresTheHeldLicenseKeyAndProductSlug(): void
    {
        $this->holdCredential();

        $this->assertSame([403, 'invalid_license'], [self::httpStatus($r = $this->ping('WRONG-KEY')), self::code($r)]);
        $this->assertSame([404, 'invalid_product'], [self::httpStatus($r = $this->ping(self::LICENSE_KEY, 'other-plugin')), self::code($r)]);
        $this->assertSame([404, 'invalid_product'], [self::httpStatus($r = $this->ping(self::LICENSE_KEY, '')), self::code($r)]);
        $this->assertSame([404, 'invalid_product'], [self::httpStatus($r = $this->ping(self::LICENSE_KEY, [self::SLUG])), self::code($r)]);
        $this->assertTrue($this->ping());
    }

    public function testPingAnswersWithThisSitesInstance(): void
    {
        $this->holdCredential();

        $response = $this->sdk->endpoints()->handle_ping(new WP_REST_Request(['license_key' => self::LICENSE_KEY, 'product_slug' => self::SLUG]));

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(200, $response->get_status());
        $this->assertSame(['ok' => true, 'code' => 'valid', 'status' => 'valid', 'product_slug' => self::SLUG, 'instance_id' => self::INSTANCE_ID], $response->get_data());
    }

    public function testClearingTheCredentialClosesThePing(): void
    {
        $this->holdCredential();
        $this->sdk->clear_pingback_transient();

        $this->assertSame('not_initialized', self::code($this->ping()));
    }

    public function testAHeldCredentialExpiresAfterFiveMinutes(): void
    {
        $this->holdCredential();
        $this->transients->freezeTime(self::NOW + LicenseSDK::PINGBACK_TTL + 1);

        $this->assertSame('not_initialized', self::code($this->ping()));
    }

    public function testPingIsRateLimitedPerClient(): void
    {
        $this->holdCredential();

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

    /** HMAC-SHA256(timestamp \n product_slug \n instance_id), as the store signs it. */
    private function signature(int $timestamp, string $secret = 'hb-secret', string $slug = self::SLUG): string
    {
        return hash_hmac('sha256', $timestamp . "\n" . $slug . "\n" . self::INSTANCE_ID, $secret);
    }

    private function heartbeat(array $headers, array $params = [])
    {
        return $this->sdk->endpoints()->can_handle_heartbeat(new WP_REST_Request($params + ['product_slug' => self::SLUG], $headers));
    }

    public function testAValidHeartbeatIsAccepted(): void
    {
        $this->activate($this->sdk);

        $this->assertTrue($this->heartbeat(['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)]));

        $response = $this->sdk->endpoints()->handle_heartbeat(new WP_REST_Request(['product_slug' => self::SLUG], ['X-ESL-Timestamp' => (string) self::NOW, 'X-ESL-Signature' => $this->signature(self::NOW)]));
        $this->assertSame(200, $response->get_status());
        $this->assertSame(['ok' => true, 'code' => 'healthy', 'message' => 'Site is operational', 'product_slug' => self::SLUG, 'license_status' => 'active'], $response->get_data());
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
            'signed for a slug'    => [['X-ESL-Timestamp' => (string) $now, 'sign' => $now, 'slug' => 'other'], [], 'invalid_signature'],
        ];
    }

    #[DataProvider('refusedHeartbeats')]
    public function testHeartbeatsAreRefused(array $headers, array $params, string $code): void
    {
        $this->activate($this->sdk);
        if (isset($headers['sign'])) {
            $headers['X-ESL-Signature'] = $this->signature($headers['sign'], $headers['secret'] ?? 'hb-secret', $headers['slug'] ?? self::SLUG);
        }
        unset($headers['sign'], $headers['secret'], $headers['slug']);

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
        $this->assertSame('/heartbeat/' . md5('esl-route|' . self::SLUG), $route['route']);
        $this->assertSame([$this->sdk->endpoints(), 'can_handle_heartbeat'], $route['args']['permission_callback']);
    }
}
