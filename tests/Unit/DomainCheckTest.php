<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Doubles\InMemoryTransientStorage;
use ESL\SDK\Tests\Doubles\MockHttpClient;
use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_4_0\HttpClientInterface;
use ESL\SDK\V0_4_0\LicenseSDK;
use ESL\SDK\V0_4_0\TransientStorageInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_REST_Request;

/**
 * For a product in domain verification mode the store calls this site's ping
 * route before it answers activation, status, deactivation and package
 * authorization, and the route answers only while the SDK holds the pingback
 * credential. post() holds it for exactly those requests, so no caller (the
 * license page, the update check, the update installer, a custom UI) has to.
 * The store's list of endpoints is compared in tests/Reference.
 */
final class DomainCheckTest extends SdkTestCase
{
    public static function requests(): array
    {
        return [
            'activation'            => ['/license/activate', 'activate'],
            'status check'          => ['/license/check', 'status'],
            'deactivation'          => ['/license/deactivate', 'deactivate'],
            'package authorization' => ['/package/authorize', 'authorize'],
        ];
    }

    public function testEveryListedEndpointIsCoveredHere(): void
    {
        $this->assertSame(LicenseSDK::DOMAIN_CHECKED_ENDPOINTS, array_column(self::requests(), 0), 'a new domain-checked endpoint needs its case here');
    }

    /**
     * The store's ping, made while the request is in flight, is answered;
     * afterwards the route is closed again, here after a failed request.
     */
    #[DataProvider('requests')]
    public function testTheStoresPingIsAnsweredDuringTheRequestOnly(string $endpoint, string $operation): void
    {
        $sdk     = null;
        $answers = [];
        $http    = $this->httpClient(function (string $url) use (&$sdk, &$answers): void {
            $answers[$url] = $sdk->endpoints()->can_handle_ping(new WP_REST_Request(['license_key' => self::LICENSE_KEY, 'product_slug' => self::SLUG]));
        });
        $this->storeLicense();
        $sdk = $this->sdkWith($http, $this->transients);

        $this->perform($sdk, $operation);

        $this->assertSame([self::API . $endpoint => true], $answers, $endpoint . ' was sent once, with the ping answered');
        $this->assertFalse($sdk->get_pingback_transient(), 'closed after ' . $endpoint);
    }

    public function testTheCredentialLivesAtMostFiveMinutes(): void
    {
        $this->assertSame(300, LicenseSDK::PINGBACK_TTL, 'a request that never returns leaves the route open for five minutes at most');
    }

    public function testUpdateChecksNeverOpenThePing(): void
    {
        $sdk = $this->sdk();
        $this->activate($sdk);
        $this->http->addJsonResponse('/updates/', ['ok' => true, 'data' => $this->updateMetadata()]);

        $sdk->check_update(false);

        $this->assertTrue($this->http->wasRequestMadeTo('/updates/'));
        $this->assertFalse($sdk->get_pingback_transient());
    }

    public function testNothingIsSentWhenTheCredentialCannotBeStored(): void
    {
        $this->storeLicense();
        $sdk = $this->sdkWith($this->http, new class() implements TransientStorageInterface {
            public function get(string $key)
            {
                return false;
            }

            public function set(string $key, $value, int $expiration): bool
            {
                return false;
            }

            public function delete(string $key): bool
            {
                return true;
            }
        });

        $result = $sdk->authorize_package(hash('sha256', 'pkg'));

        $this->assertSame(['success' => false, 'error' => 'Could not prepare license verification. Please try again.', 'code' => 'verification_unavailable', 'data' => []], $result);
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testAuthorizingAPackageSendsTheStoresFields(): void
    {
        $this->storeLicense();
        $sdk = $this->sdk();

        $sdk->authorize_package(hash('sha256', 'pkg'));

        $this->assertSame(self::API . '/package/authorize', $this->http->getLastRequest()['url']);
        $this->assertSame([
            'license_key'       => self::LICENSE_KEY,
            'product_slug'      => self::SLUG,
            'instance_id'       => self::INSTANCE_ID,
            'site_url'          => 'https://client.example',
            'expected_checksum' => hash('sha256', 'pkg'),
        ], $this->requestBody());
    }

    public function testAuthorizingWithoutALicenseSendsNothing(): void
    {
        $result = $this->sdk()->authorize_package(hash('sha256', 'pkg'));

        $this->assertSame('license_required', $result['code']);
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testThePingAddressIsThisSitesRoute(): void
    {
        $sdk = $this->sdk();

        $this->assertSame(md5('esl-route|' . self::SLUG), $sdk->get_route_id());
        $this->assertSame(LicenseSDK::route_id_for(self::SLUG), $sdk->get_route_id());
        $this->assertSame('https://client.example/wp-json/esl-client/v1/ping/' . md5('esl-route|' . self::SLUG), $sdk->get_ping_url());
    }

    private function perform(LicenseSDK $sdk, string $operation): void
    {
        match ($operation) {
            'activate'  => $sdk->activate(self::LICENSE_KEY),
            'authorize' => $sdk->authorize_package(hash('sha256', 'pkg')),
            default     => $sdk->{$operation}(),
        };
    }

    /** An HTTP client that lets the test act as the store while a request is in flight. */
    private function httpClient(callable $during_post): HttpClientInterface
    {
        return new class(new MockHttpClient(), $during_post) implements HttpClientInterface {
            /** @var callable(string):void */
            private $during_post;

            public function __construct(private MockHttpClient $inner, callable $during_post)
            {
                $this->during_post = $during_post;
            }

            public function post(string $url, array $args = []): array
            {
                ($this->during_post)($url);

                return $this->inner->post($url, $args);
            }

            public function get(string $url, array $args = []): array
            {
                return $this->inner->get($url, $args);
            }

            public function download(string $url, array $args = []): array
            {
                return $this->inner->download($url, $args);
            }
        };
    }

    /** A stored license, which registration loads. */
    private function storeLicense(): void
    {
        $this->options->update('acme_acme_chirp_license', ['license_key' => self::LICENSE_KEY]);
    }

    private function sdkWith(HttpClientInterface $http, TransientStorageInterface $transients): LicenseSDK
    {
        $configuration = LicenseSDK::configure(self::BASENAME, self::STORE_URL, 'acme', self::key('store-public.pem'));

        return (new LicenseSDK(self::BASENAME, $configuration['product'], $this->options, $transients, $http, $this->env, $this->hooks))->apply($configuration);
    }
}
