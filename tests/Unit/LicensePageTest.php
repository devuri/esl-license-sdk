<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_2_0\LicensePage;
use ESL\SDK\V0_2_0\LicenseSDK;
use WordPressStub;

/**
 * License form submissions with two plugins registered on one site.
 *
 * WordPress runs every license page's admin_init handler for every admin POST,
 * so each page must act only on the form it rendered: its own field names and
 * its own nonce action. ESL's bundled client posts the unscoped names.
 */
final class LicensePageTest extends SdkTestCase
{
    private const CHIRP = 'wpdistro_acme_acme_chirp';
    private const SEO   = 'wpdistro_acme_acme_seo';

    private LicenseSDK $chirp;
    private LicenseSDK $seo;
    /** @var array<string, LicensePage> */
    private array $pages;

    protected function setUp(): void
    {
        parent::setUp();
        WordPressStub::reset();

        $this->registerPlugins();

        $this->http->addJsonResponse('/license/activate', self::licenseResponse());
        $this->http->addJsonResponse('/license/deactivate', ['ok' => true, 'code' => 'license_deactivated', 'message' => 'Deactivated']);
    }

    protected function tearDown(): void
    {
        WordPressStub::reset();
    }

    /** Two plugins on one site, sharing options, transients and HTTP. */
    private function registerPlugins(): void
    {
        $this->chirp = $this->sdk();
        $this->seo   = $this->sdk([], 'acme-seo/acme-seo.php', 43);

        $this->pages = ['chirp' => new LicensePage(), 'seo' => new LicensePage()];
        $this->pages['chirp']->set_sdk($this->chirp);
        $this->pages['seo']->set_sdk($this->seo);
    }

    /** Both plugins with a stored license, as on a site where both are active. */
    private function licenseBoth(): void
    {
        $this->options->update('acme_acme_chirp_license', ['license_key' => 'CHIRP-KEY']);
        $this->options->update('acme_acme_seo_license', ['license_key' => 'SEO-KEY']);
        $this->registerPlugins();
    }

    /** A form post as the given plugin's page renders it. */
    private static function post(string $scope, string $button, array $fields = [], ?string $nonce_action = null): array
    {
        $post = [
            '_esl_plugin_nonce_' . $scope => WordPressStub::nonce($nonce_action ?? 'esl_plugin_license_action_' . $scope),
            $button . '_' . $scope        => '1',
        ];
        foreach ($fields as $name => $value) {
            $post[$name . '_' . $scope] = $value;
        }

        return $post;
    }

    /** What WordPress does on admin_init: every registered page handles the request. */
    private function submit(array $post): void
    {
        $_POST = $post;
        foreach ($this->pages as $page) {
            $page->handle_form_submission();
        }
        $_POST = [];
    }

    private function notice(LicenseSDK $sdk)
    {
        return WordPressStub::$transients['esl_plugin_admin_notice_' . md5($sdk->get_product()['slug'])] ?? null;
    }

    private function requestsTo(string $path): array
    {
        return array_values(array_filter($this->http->getRequestHistory(), static fn ($r) => false !== strpos($r['url'], $path)));
    }

    public function testActivatingOnePluginLeavesTheOtherAlone(): void
    {
        $this->submit(self::post(self::CHIRP, 'esl_plugin_activate', ['esl_plugin_license_key' => self::LICENSE_KEY]));

        $activations = $this->requestsTo('/license/activate');
        $this->assertCount(1, $activations, 'one activation request');
        $this->assertSame(self::SLUG, json_decode($activations[0]['args']['body'], true)['product_slug']);

        $this->assertTrue($this->chirp->is_license_valid());
        $this->assertSame('', $this->seo->get_license_data()['license_key'], 'the other plugin stores nothing');
        $this->assertSame('success', $this->notice($this->chirp)['type'] ?? null);
        $this->assertNull($this->notice($this->seo), 'the other plugin shows no notice');
    }

    public function testDeactivatingOnePluginKeepsTheOthersLicense(): void
    {
        $this->licenseBoth();

        $this->submit(self::post(self::CHIRP, 'esl_plugin_deactivate'));

        $requests = $this->requestsTo('/license/deactivate');
        $this->assertCount(1, $requests);
        $this->assertSame('CHIRP-KEY', json_decode($requests[0]['args']['body'], true)['license_key']);
        $this->assertSame('', $this->chirp->get_license_data()['license_key']);
        $this->assertSame('SEO-KEY', $this->seo->get_license_data()['license_key']);
        $this->assertNull($this->notice($this->seo));
    }

    public function testRefreshingOnePluginChecksOnlyThatLicense(): void
    {
        $this->licenseBoth();
        $this->http->addJsonResponse('/license/check', self::licenseResponse());

        $this->submit(self::post(self::SEO, 'esl_plugin_refresh'));

        $checks = $this->requestsTo('/license/check');
        $this->assertCount(1, $checks);
        $this->assertSame('acme-seo', json_decode($checks[0]['args']['body'], true)['product_slug']);
        $this->assertNull($this->notice($this->chirp));
        $this->assertNotNull($this->notice($this->seo));
    }

    public function testANonceForAnotherPluginIsRejected(): void
    {
        $this->submit(self::post(self::CHIRP, 'esl_plugin_activate', ['esl_plugin_license_key' => self::LICENSE_KEY], 'esl_plugin_license_action_' . self::SEO));

        $this->assertSame([], $this->http->getRequestHistory());
        $this->assertSame(['type' => 'error', 'message' => 'Security check failed. Please try again.'], $this->notice($this->chirp));
        $this->assertNull($this->notice($this->seo));
    }

    public function testTheUnscopedEslNonceIsRejected(): void
    {
        $this->submit(self::post(self::CHIRP, 'esl_plugin_activate', ['esl_plugin_license_key' => self::LICENSE_KEY], 'esl_plugin_license_action'));

        $this->assertSame([], $this->http->getRequestHistory());
        $this->assertSame('error', $this->notice($this->chirp)['type'] ?? null);
    }

    public function testAUserWithoutTheCapabilityCannotActivate(): void
    {
        WordPressStub::$user_can = false;

        $this->submit(self::post(self::CHIRP, 'esl_plugin_activate', ['esl_plugin_license_key' => self::LICENSE_KEY]));

        $this->assertSame([], $this->http->getRequestHistory());
        $this->assertFalse($this->chirp->is_license_valid());
        $this->assertSame(['type' => 'error', 'message' => 'You do not have permission to manage licenses.'], $this->notice($this->chirp));
        $this->assertNull($this->notice($this->seo));
    }

    public function testAFormFromEslsBundledClientIsIgnored(): void
    {
        // The form ESL's own LicensePage renders, as another plugin on the site may post it.
        $this->submit([
            '_esl_plugin_nonce'      => WordPressStub::nonce('esl_plugin_license_action'),
            'esl_plugin_activate'    => '1',
            'esl_plugin_license_key' => self::LICENSE_KEY,
        ]);

        $this->assertSame([], $this->http->getRequestHistory());
        $this->assertNull($this->notice($this->chirp));
        $this->assertNull($this->notice($this->seo));
    }

    public function testRequestsWithoutALicenseFormAreIgnored(): void
    {
        $this->submit(['option_page' => 'general', '_wpnonce' => 'x']);

        $this->assertSame([], $this->http->getRequestHistory());
        $this->assertSame([], WordPressStub::$transients);
    }

    public function testNoticesAreShownOnlyOnTheirPluginsPage(): void
    {
        $this->submit(self::post(self::CHIRP, 'esl_plugin_activate', ['esl_plugin_license_key' => self::LICENSE_KEY]));
        WordPressStub::$screen = (object) ['id' => 'admin_page_wpdistro-acme-acme-chirp'];

        ob_start();
        $this->pages['seo']->display_admin_notices();
        $this->pages['chirp']->display_admin_notices();
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('License activated successfully!', $output);
        $this->assertSame(1, substr_count($output, 'class="notice'));
    }

    public function testThePageRendersItsOwnScopedForm(): void
    {
        $page = new class() extends LicensePage {
            public function fields(): string
            {
                ob_start();
                wp_nonce_field($this->form_action(), $this->form_field(self::NONCE_FIELD));
                $this->render_license_inactive_state();

                return (string) ob_get_clean();
            }
        };
        $page->set_sdk($this->chirp);

        $html = $page->fields();

        $this->assertStringContainsString('name="_esl_plugin_nonce_' . self::CHIRP . '" value="' . WordPressStub::nonce('esl_plugin_license_action_' . self::CHIRP) . '"', $html);
        $this->assertStringContainsString('name="esl_plugin_license_key_' . self::CHIRP . '"', $html);
        $this->assertStringContainsString('name="esl_plugin_activate_' . self::CHIRP . '"', $html);
        $this->assertSame(0, preg_match('/name="(_esl_plugin_nonce|esl_plugin_activate|esl_plugin_license_key)"/', $html), 'none of the names ESL\'s bundled client reads');
    }
}
