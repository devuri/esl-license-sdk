<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Activation, status and deactivation against the ESL v1 API: request shape,
 * signed-response verification, what is stored, and every failure path.
 */
final class LicensingTest extends SdkTestCase
{
    public function testActivationSendsTheEslPayload(): void
    {
        $this->activate($this->sdk());

        $request = $this->http->getLastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame(self::API . '/license/activate', $request['url']);
        $this->assertSame(15, $request['args']['timeout']);
        $this->assertSame(['Accept' => 'application/json', 'Content-Type' => 'application/json'], $request['args']['headers']);
        $this->assertSame([
            'license_key'  => self::LICENSE_KEY,
            'instance_id'  => self::INSTANCE_ID,
            'product_slug' => self::SLUG,
            'site_url'     => 'https://client.example',
            'item_id'      => self::PRODUCT_ID,
            'slug'         => self::SLUG,
            'product_id'   => self::PRODUCT_ID,
        ], $this->requestBody());
    }

    public function testSuccessfulActivationStoresTheSignedLicense(): void
    {
        $sdk = $this->sdk();
        $result = $this->activate($sdk);

        $this->assertTrue($result['success']);
        $stored = $this->options->get('acme_acme_chirp_license');
        $this->assertSame(self::LICENSE_KEY, $stored['license_key']);
        $this->assertSame('active', $stored['status']);
        $this->assertSame(self::EXPIRES_AT, $stored['expires_at']);
        $this->assertSame('2026-12-17 12:00:00', $stored['activated_at']);
        $this->assertSame([3, 1], [$stored['seat_limit'], $stored['seats_used']]);
        $this->assertSame('hb-secret', $stored['heartbeat_secret']);
        $this->assertSame(self::licenseResponse()['data']['signed_token'], $stored['signed_token']);
        $this->assertTrue($sdk->is_license_valid());
        $this->assertSame(2, $sdk->get_available_seats());
    }

    public function testTheStoredLicenseMatchesWhatEslsClientStores(): void
    {
        $this->activate($this->sdk());

        $fixture = json_decode((string) file_get_contents(ESL_SDK_FIXTURES . '/esl-0.39.0-activated-options.json'), true);
        $this->assertSame($fixture['options']['acme_acme_chirp_license'], $this->options->get('acme_acme_chirp_license'));
    }

    public static function tamperedResponses(): array
    {
        return [
            'status changed after signing'   => [['license_status' => 'lifetime'], []],
            'expiry changed after signing'   => [['expires_at' => '2099-01-01 00:00:00'], []],
            'signed for another site'        => [[], ['instance_id' => str_repeat('cd', 32)]],
            'signed for another product'     => [[], ['product_slug' => 'other-plugin']],
            'token replaced'                 => [['signed_token' => base64_encode('forged')], []],
            'token missing'                  => [['signed_token' => ''], []],
        ];
    }

    #[DataProvider('tamperedResponses')]
    public function testActivationRejectsResponsesThatFailVerification(array $after_signing, array $before_signing): void
    {
        $sdk = $this->sdk();
        $this->http->addJsonResponse('/license/activate', self::licenseResponse($after_signing, $before_signing));

        $result = $sdk->activate(self::LICENSE_KEY);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_signature', $result['code']);
        $this->assertFalse($this->options->get('acme_acme_chirp_license'), 'nothing is stored');
        $this->assertFalse($sdk->is_license_valid());
    }

    public function testActivationSignedWithAnotherKeyIsRejected(): void
    {
        $sdk = $this->sdk();
        $this->http->addJsonResponse('/license/activate', self::licenseResponse([], [], 'other-private.pem'));

        $this->assertSame('invalid_signature', $sdk->activate(self::LICENSE_KEY)['code']);
    }

    public static function failedRequests(): array
    {
        return [
            'network error'   => ['error', 'cURL error 28', 'http_error'],
            'HTML error page' => ['raw', '<html>Fatal error</html>', 'invalid_json_response'],
            'API error'       => ['json', ['code' => 'license_expired', 'message' => 'License has expired'], 'license_expired'],
            'ok false'        => ['json', ['ok' => false, 'code' => 'seat_limit_reached', 'message' => 'Activation limit reached'], 'seat_limit_reached'],
            'unknown format'  => ['json', ['hello' => 'world'], 'unknown_response'],
        ];
    }

    #[DataProvider('failedRequests')]
    public function testActivationFailuresStoreNothing(string $kind, $response, string $code): void
    {
        if ('error' === $kind) {
            $this->http->addErrorResponse('/license/activate', $response);
        } elseif ('raw' === $kind) {
            $this->http->addResponse('/license/activate', ['code' => 500, 'body' => $response]);
        } else {
            $this->http->addJsonResponse('/license/activate', $response, isset($response['ok']) || isset($response['hello']) ? 200 : 403);
        }

        $result = $this->sdk()->activate(self::LICENSE_KEY);

        $this->assertFalse($result['success']);
        $this->assertSame($code, $result['code']);
        $this->assertFalse($this->options->get('acme_acme_chirp_license'));
    }

    public function testCredentialsAreNeverSentOverPlainHttp(): void
    {
        $configuration = \ESL\SDK\V1_0_0\LicenseSDK::configure(self::BASENAME, 42, 'http://store.example.com', 'acme', self::key('store-public.pem'));
        $sdk = new \ESL\SDK\V1_0_0\LicenseSDK(self::BASENAME, $configuration['product'], $this->options, $this->transients, $this->http, $this->env, $this->hooks);

        $this->assertSame('insecure_store_url', $sdk->activate(self::LICENSE_KEY)['code']);
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testLocalDevelopmentStoresMayUseHttp(): void
    {
        $configuration = \ESL\SDK\V1_0_0\LicenseSDK::configure(self::BASENAME, 42, 'http://store.test', 'acme', self::key('store-public.pem'));
        $sdk = new \ESL\SDK\V1_0_0\LicenseSDK(self::BASENAME, $configuration['product'], $this->options, $this->transients, $this->http, $this->env, $this->hooks);
        $sdk->activate(self::LICENSE_KEY);

        $this->assertSame('http://store.test/wp-json/esl/v1/license/activate', $this->http->getLastRequest()['url']);
    }

    public function testStatusRefreshesTheStoredLicense(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $this->http->addJsonResponse('/license/check', self::licenseResponse(['seats_used' => 2], ['expires_at' => '2028-06-01 00:00:00']));

        $this->assertTrue($sdk->status()['success']);
        $this->assertSame(self::API . '/license/check', $this->http->getLastRequest()['url']);
        $stored = $this->options->get('acme_acme_chirp_license');
        $this->assertSame('2028-06-01 00:00:00', $stored['expires_at']);
        $this->assertSame(2, $stored['seats_used']);
        $this->assertSame(self::LICENSE_KEY, $stored['license_key'], 'the key is kept');
        $this->assertSame('2026-12-17 12:00:00', $stored['activated_at'], 'the activation time is kept');
        $this->assertTrue($sdk->is_license_valid());
    }

    public function testAForgedStatusResponseDoesNotChangeTheStoredLicense(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $before = $this->options->get('acme_acme_chirp_license');
        $this->http->addJsonResponse('/license/check', self::licenseResponse(['license_status' => 'active', 'expires_at' => '2099-01-01 00:00:00']));

        $this->assertSame('invalid_signature', $sdk->status()['code']);
        $this->assertSame($before, $this->options->get('acme_acme_chirp_license'));
    }

    public function testDeactivationClearsTheLicenseAndUpdateCache(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $this->transients->set('_esl_cache_' . md5(self::BASENAME . self::SLUG), ['cached'], 3600);
        $this->http->addJsonResponse('/license/deactivate', ['ok' => true, 'code' => 'license_deactivated', 'message' => 'Deactivated']);

        $this->assertTrue($sdk->deactivate()['success']);
        $this->assertSame(self::API . '/license/deactivate', $this->http->getLastRequest()['url']);
        $this->assertFalse($this->options->get('acme_acme_chirp_license'));
        $this->assertFalse($this->transients->get('_esl_cache_' . md5(self::BASENAME . self::SLUG)));
        $this->assertFalse($sdk->is_license_valid());
    }

    public function testFailedDeactivationKeepsTheLicense(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $this->http->addErrorResponse('/license/deactivate', 'timeout');

        $this->assertFalse($sdk->deactivate()['success']);
        $this->assertTrue($sdk->is_license_valid());
    }

    public function testActionsWithoutALicenseKeyMakeNoRequest(): void
    {
        $sdk = $this->sdk();

        foreach (['status', 'deactivate'] as $action) {
            $this->assertFalse($sdk->$action()['success'], $action);
        }
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testAnExpiredLicenseIsNotValid(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);

        $this->env->setTimestamp(strtotime(self::EXPIRES_AT) + 1);

        $this->assertFalse($sdk->is_license_valid());
    }

    public function testEditingTheStoredLicenseInvalidatesIt(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $stored = $this->options->get('acme_acme_chirp_license');

        $this->options->update('acme_acme_chirp_license', ['expires_at' => '2099-12-31 00:00:00'] + $stored);
        $this->assertFalse($sdk->is_license_valid(), 'an extended expiry is not trusted');

        $this->options->update('acme_acme_chirp_license', ['status' => 'expired'] + $stored);
        $this->assertFalse($sdk->is_license_valid(), 'a non-active status is not valid');
    }

    public function testAStoredLicenseIsBoundToThisSite(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);

        $this->options->update('esl_acme_instance_id', str_repeat('cd', 32));
        $other_site = $this->sdk();

        $this->assertFalse($other_site->is_license_valid(), 'a license copied to another site is not valid');
    }

    public function testServerErrorsBecomeFriendlyMessages(): void
    {
        $sdk = $this->sdk();

        $this->assertSame('Your license has expired. Please renew to continue.', $sdk->get_user_friendly_error('whatever', 'license_expired'));
        $this->assertSame("You've reached the maximum number of activations. Deactivate another site first.", $sdk->get_user_friendly_error('Activation limit reached'));
        $this->assertTrue($sdk->is_seat_limit_error(['code' => 'seat_limit_reached']));
    }
}
