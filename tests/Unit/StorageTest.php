<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Doubles\InMemoryOptionStorage;
use ESL\SDK\Tests\Support\SdkTestCase;

/**
 * The site instance id and existing license state. A plugin that moves from
 * ESL's bundled client to the SDK must find its activation where ESL left it.
 */
final class StorageTest extends SdkTestCase
{
    private function eslState(): array
    {
        return json_decode((string) file_get_contents(ESL_SDK_FIXTURES . '/esl-0.39.0-activated-options.json'), true)['options'];
    }

    public function testALicenseStoredByEslsClientIsValidWithoutReactivation(): void
    {
        $this->options = new InMemoryOptionStorage($this->eslState());

        $sdk = $this->sdk();

        $this->assertTrue($sdk->is_license_valid());
        $this->assertSame('ESL-AAAA-BBBB-CCCC', $sdk->get_license_key());
        $this->assertSame(self::INSTANCE_ID, $sdk->get_instance_id());
        $this->assertSame($this->eslState(), $this->options->all(), 'loading the license changes nothing');
    }

    public function testAnEslStoredLicenseAuthorizesUpdates(): void
    {
        $this->options = new InMemoryOptionStorage($this->eslState());
        $sdk = $this->sdk();
        $this->http->addJsonResponse('/package/authorize', ['ok' => true, 'data' => ['version' => '2.0.0', 'checksum' => hash('sha256', 'pkg'), 'size' => 3, 'package' => 'https://cdn.example.com/p.zip']]);

        $sdk->updater()->handle_package_download(false, 'esl://package/acme-chirp/' . hash('sha256', 'pkg'));

        $this->assertSame(self::API . '/package/authorize', $this->http->getRequestHistory()[0]['url']);
        $this->assertSame('ESL-AAAA-BBBB-CCCC', $this->requestBody(0)['license_key']);
    }

    public function testInstanceIdIsGeneratedOnceAndBackedUp(): void
    {
        $this->options = new InMemoryOptionStorage();
        $sdk = $this->sdk();

        $id = $sdk->get_instance_id();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $id);
        $this->assertSame($id, $this->options->get('esl_acme_instance_id'));
        $this->assertSame($id, $this->options->get('esl_acme_instance_id_backup'));
        $this->assertSame($id, $this->sdk()->get_instance_id(), 'a later request reuses it');
    }

    public static function damagedPrimaries(): array
    {
        return ['missing' => [null], 'too short' => ['abc'], 'not hex' => [str_repeat('zz', 32)]];
    }

    /**
     * @param null|string $primary
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('damagedPrimaries')]
    public function testADamagedInstanceIdIsRestoredFromTheBackup($primary): void
    {
        $this->options = new InMemoryOptionStorage(array_filter(['esl_acme_instance_id' => $primary, 'esl_acme_instance_id_backup' => self::INSTANCE_ID]));

        $this->assertSame(self::INSTANCE_ID, $this->sdk()->get_instance_id());
        $this->assertSame(self::INSTANCE_ID, $this->options->get('esl_acme_instance_id'));
    }

    public function testPluginsOfOneVendorShareTheInstanceId(): void
    {
        $this->options = new InMemoryOptionStorage();

        $first  = $this->sdk([], 'first/first.php', 1);
        $second = $this->sdk([], 'second/second.php', 2);
        $other  = $this->sdk([], 'third/third.php', 3, 'other-vendor');

        $this->assertSame($first->get_instance_id(), $second->get_instance_id());
        $this->assertNotSame($first->get_instance_id(), $other->get_instance_id());
    }

    public function testEachPluginStoresItsOwnLicense(): void
    {
        $first  = $this->sdk([], 'first/first.php', 1);
        $second = $this->sdk([], 'second/second.php', 2);

        $first->save_license_data(['license_key' => 'FIRST']);

        $this->assertSame('FIRST', $first->get_license_data()['license_key']);
        $this->assertSame('', $second->get_license_data()['license_key']);
        $this->assertNotSame($first->get_route_id(), $second->get_route_id());
    }

    public function testRegeneratingTheInstanceIdClearsCachedState(): void
    {
        $sdk = $this->sdk();
        $sdk->set_pingback_transient(self::LICENSE_KEY);

        $new = $sdk->regenerate_instance_id();

        $this->assertNotSame(self::INSTANCE_ID, $new);
        $this->assertSame($new, $this->options->get('esl_acme_instance_id_backup'));
        $this->assertFalse($sdk->get_pingback_transient());
    }
}
