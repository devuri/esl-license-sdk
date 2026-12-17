<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;

/**
 * What apply() wires into WordPress, as register() uses it.
 */
final class RegistrationTest extends SdkTestCase
{
    public function testUpdateHandlersAreHookedForTheUpdateUriHost(): void
    {
        $this->sdk(['update_uri' => 'https://updates.example.net/']);

        $filters = array_column($this->hooks->getFilters(), 'args', 'tag');
        $this->assertSame(4, $filters['update_plugins_updates.example.net'] ?? null);
        $this->assertSame(3, $filters['plugins_api'] ?? null);
        $this->assertSame(4, $filters['upgrader_pre_download'] ?? null);
    }

    public function testUpdateHostDefaultsToTheStoreHost(): void
    {
        $sdk = $this->sdk();

        $this->assertSame('store.example.com', $sdk->get_update_hostname());
        $this->assertTrue($this->hooks->hasFilter('update_plugins_store.example.com'));
    }

    public function testUpdateHandlersBelongToThisPluginsUpdater(): void
    {
        $sdk = $this->sdk();

        foreach (['update_plugins_store.example.com' => 'handle_update_check', 'plugins_api' => 'filter_plugins_api', 'upgrader_pre_download' => 'handle_package_download'] as $tag => $method) {
            $this->assertSame([[$sdk->updater(), $method]], $this->hooks->callbacksFor($tag), $tag);
        }
    }

    public function testPingRouteIsRegisteredOnRestApiInit(): void
    {
        $sdk = $this->sdk();

        $this->assertSame([[$sdk->endpoints(), 'register_pingback_route']], $this->hooks->callbacksFor('rest_api_init'));
        $sdk->endpoints()->register_pingback_route();

        $route = $this->hooks->getRestRoutes()[0];
        $this->assertSame('esl-client/v1', $route['namespace']);
        $this->assertSame('/ping/' . md5(self::SLUG . self::PRODUCT_ID), $route['route']);
        $this->assertSame('POST', $route['args']['methods']);
        $this->assertSame([$sdk->endpoints(), 'can_handle_ping'], $route['args']['permission_callback']);
    }

    public function testHeartbeatIsOptIn(): void
    {
        $this->sdk();
        $this->assertCount(1, $this->hooks->callbacksFor('rest_api_init'), 'ping only by default');

        $this->setUp();
        $sdk = $this->sdk(['heartbeat' => true]);
        $this->assertContains([$sdk->endpoints(), 'register_heartbeat_route'], $this->hooks->callbacksFor('rest_api_init'));
    }

    public function testAdminNoticesAreOnUnlessDisabled(): void
    {
        $this->sdk();
        $this->assertTrue($this->hooks->hasAction('admin_notices'));

        $this->setUp();
        $this->sdk(['admin_notices' => false]);
        $this->assertFalse($this->hooks->hasAction('admin_notices'));
    }

    public function testRegistrationReadsButDoesNotWriteStorage(): void
    {
        $before = $this->options->all();
        $this->sdk();

        $this->assertSame($before, $this->options->all());
        $this->assertSame([], $this->http->getRequestHistory(), 'no HTTP requests on registration');
    }

    public function testAStoredLicenseKeyIsLoadedOnRegistration(): void
    {
        $this->options->update('acme_acme_chirp_license', ['license_key' => 'STORED-KEY']);

        $this->assertSame('STORED-KEY', $this->sdk()->get_license_key());
    }
}
