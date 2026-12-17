<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * update_plugins_{hostname} and plugins_api: what WordPress is offered, and
 * that each SDK instance answers only for its own plugin.
 */
final class UpdaterTest extends SdkTestCase
{
    private function serveUpdate(array $overrides = []): void
    {
        $this->http->addJsonResponse('/updates/', ['ok' => true, 'data' => $this->updateMetadata($overrides)]);
    }

    public function testWordPressIsOfferedANewerVersion(): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate();

        $update = $sdk->updater()->handle_update_check(false, ['Version' => '1.2.0'], self::BASENAME, []);

        $this->assertSame(self::API . '/updates/acme-chirp', $this->http->getLastRequest()['url']);
        $this->assertSame('GET', $this->http->getLastRequest()['method']);
        $this->assertIsObject($update);
        $this->assertSame('acme/acme-chirp', $update->id);
        $this->assertSame(self::SLUG, $update->slug);
        $this->assertSame(self::BASENAME, $update->plugin);
        $this->assertSame('2.0.0', $update->new_version);
        $this->assertSame('esl://package/acme-chirp/' . hash('sha256', 'package-bytes'), $update->package);
        $this->assertSame(['6.0', '8.1', '6.9'], [$update->requires, $update->requires_php, $update->tested]);
    }

    public function testNoUpdateWhenCurrent(): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate();

        $this->assertFalse($sdk->updater()->handle_update_check(false, ['Version' => '2.0.0'], self::BASENAME, []));
    }

    public function testOtherPluginsAreLeftUntouched(): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate();

        $this->assertSame('untouched', $sdk->updater()->handle_update_check('untouched', ['Version' => '1.0'], 'other/other.php', []));
        $this->assertSame('untouched', $sdk->updater()->filter_plugins_api('untouched', 'plugin_information', (object) ['slug' => 'other']));
        $this->assertSame('untouched', $sdk->updater()->filter_plugins_api('untouched', 'query_plugins', (object) ['slug' => self::SLUG]));
        $this->assertSame([], $this->http->getRequestHistory(), 'no request for other plugins');
    }

    public static function invalidMetadata(): array
    {
        return [
            'another product'  => [['product_slug' => 'other']],
            'another slug'     => [['slug' => 'other']],
            'no version'       => [['version' => '', 'new_version' => '']],
            'bad checksum'     => [['checksum' => 'not-a-sha256']],
            'zero size'        => [['size' => 0]],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function testInvalidUpdateMetadataIsNeverOffered(array $change): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate($change);

        $this->assertSame('invalid_response', $sdk->check_update(false)['code']);
        $this->assertSame('unchanged', $sdk->updater()->handle_update_check('unchanged', ['Version' => '1.0.0'], self::BASENAME, []));
        $this->assertFalse($this->transients->get('_esl_cache_' . md5(self::BASENAME . self::SLUG)), 'nothing is cached');
    }

    public function testValidMetadataIsCachedForTheConfiguredTime(): void
    {
        $sdk = $this->sdk(['cache_ttl' => 600]);
        $this->serveUpdate();

        $sdk->check_update(false);
        $this->http->clearHistory();

        $this->assertTrue($sdk->get_update()['success']);
        $this->assertSame([], $this->http->getRequestHistory(), 'served from cache');

        $this->transients->freezeTime(self::NOW + 601);
        $sdk->get_update();
        $this->assertCount(1, $this->http->getRequestHistory(), 'fetched again after the cache expires');
    }

    public function testWordPressUpdateChecksAlwaysAskTheStore(): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate();

        $sdk->updater()->handle_update_check(false, ['Version' => '1.0.0'], self::BASENAME, []);
        $sdk->updater()->handle_update_check(false, ['Version' => '1.0.0'], self::BASENAME, []);

        $this->assertCount(2, $this->http->getRequestHistory());
    }

    public function testStoreErrorsLeaveWordPressUnchanged(): void
    {
        $sdk = $this->sdk();
        $this->http->addErrorResponse('/updates/', 'timeout');

        $this->assertFalse($sdk->updater()->handle_update_check(false, ['Version' => '1.0.0'], self::BASENAME, []));
        $this->assertFalse($sdk->updater()->filter_plugins_api(false, 'plugin_information', (object) ['slug' => self::SLUG]));
    }

    public function testUpdateDetailsModal(): void
    {
        $sdk = $this->sdk();
        $this->serveUpdate(['sections' => ['description' => 'Desc', 'changelog' => 'Changes'], 'author' => 'Acme']);

        $info = $sdk->updater()->filter_plugins_api(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame('Acme Chirp', $info->name);
        $this->assertSame(self::SLUG, $info->slug);
        $this->assertSame('2.0.0', $info->version);
        $this->assertSame(['description' => 'Desc', 'changelog' => 'Changes'], $info->sections);
        $this->assertSame('esl://package/acme-chirp/' . hash('sha256', 'package-bytes'), $info->download_link);
    }
}
