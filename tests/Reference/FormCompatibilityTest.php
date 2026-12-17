<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Reference;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V1_0_0\LicensePage;
use LicenseServer\Connect\LicenseSDK as EslLicenseSDK;
use LicenseServer\Connect\Templates\ModernTemplate as EslPage;
use LicenseServer\Connect\Testing as Esl;
use WordPressStub;

/**
 * A plugin bundling ESL's own client and a plugin using the SDK, on one site.
 * Each license page handles only its own form submissions. ESL is unchanged.
 */
final class FormCompatibilityTest extends SdkTestCase
{
    private EslLicenseSDK $esl;
    private Esl\MockHttpClient $eslHttp;
    private EslPage $eslPage;
    private LicensePage $sdkPage;

    protected function setUp(): void
    {
        if ( ! class_exists(EslLicenseSDK::class)) {
            $this->markTestSkipped('Set ESL_REFERENCE to an Easy Software License checkout to compare with ESL.');
        }
        parent::setUp();
        WordPressStub::reset();

        // A plugin that bundles ESL's client (ESL 0.39.0, as shipped).
        $configuration = \ESL\SDK\V1_0_0\LicenseSDK::configure('old-plugin/old-plugin.php', 7, self::STORE_URL, 'acme', self::key('store-public.pem'));
        $this->eslHttp = new Esl\MockHttpClient();
        $this->esl = new EslLicenseSDK('old-plugin/old-plugin.php', $configuration['product'], new Esl\InMemoryOptionStorage(['esl_acme_instance_id' => self::INSTANCE_ID]), new Esl\InMemoryTransientStorage(), $this->eslHttp, new Esl\MockEnvironment('https://client.example', 'https://client.example/wp-admin/', self::NOW), new Esl\NullHooks());
        $this->esl->with_option_storage($configuration['option_key']);
        $this->eslPage = new EslPage();
        $this->eslPage->set_sdk($this->esl);

        // A plugin that uses the SDK.
        $this->sdkPage = new LicensePage();
        $this->sdkPage->set_sdk($this->sdk());
    }

    protected function tearDown(): void
    {
        WordPressStub::reset();
    }

    private function submit(array $post): void
    {
        $_POST = $post;
        $this->eslPage->handle_form_submission();
        $this->sdkPage->handle_form_submission();
        $_POST = [];
    }

    public function testTheSdkIgnoresFormsFromEslsBundledClient(): void
    {
        $this->submit([
            '_esl_plugin_nonce'      => WordPressStub::nonce('esl_plugin_license_action'),
            'esl_plugin_activate'    => '1',
            'esl_plugin_license_key' => 'OLD-KEY',
        ]);

        $this->assertTrue($this->eslHttp->wasRequestMadeTo('/license/activate'), 'ESL\'s client handles its own form');
        $this->assertSame([], $this->http->getRequestHistory(), 'the SDK does not');
    }

    public function testEslsBundledClientIgnoresSdkForms(): void
    {
        $scope = 'wpdistro_acme_acme_chirp';
        $this->http->addJsonResponse('/license/activate', self::licenseResponse());

        $this->submit([
            '_esl_plugin_nonce_' . $scope      => WordPressStub::nonce('esl_plugin_license_action_' . $scope),
            'esl_plugin_activate_' . $scope    => '1',
            'esl_plugin_license_key_' . $scope => self::LICENSE_KEY,
        ]);

        $this->assertTrue($this->http->wasRequestMadeTo('/license/activate'), 'the SDK handles its own form');
        $this->assertSame([], $this->eslHttp->getRequestHistory(), 'ESL\'s client does not');
        $this->assertArrayNotHasKey('esl_plugin_admin_notice_' . md5('old-plugin'), WordPressStub::$transients, 'and shows no notice');
    }
}
