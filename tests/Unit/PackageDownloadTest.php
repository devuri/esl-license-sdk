<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_2_0\LicenseSDK;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * upgrader_pre_download: a package reaches WordPress only after the store
 * authorizes it for this license and site, and only if its size and SHA-256
 * match the update WordPress was offered.
 */
final class PackageDownloadTest extends SdkTestCase
{
    private const PACKAGE = "PK\x03\x04 package bytes";

    private LicenseSDK $sdk;
    private string $marker;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sdk    = $this->sdk();
        $this->marker = 'esl://package/acme-chirp/' . hash('sha256', self::PACKAGE);
        $this->file   = (string) tempnam(sys_get_temp_dir(), 'esl-test-');
        file_put_contents($this->file, self::PACKAGE);
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    private function authorize(array $overrides = []): void
    {
        $this->activate($this->sdk);
        $this->http->addJsonResponse('/package/authorize', ['ok' => true, 'data' => $overrides + [
            'version'  => '2.0.0',
            'checksum' => hash('sha256', self::PACKAGE),
            'size'     => strlen(self::PACKAGE),
            'package'  => 'https://cdn.store.example.com/acme-chirp-2.0.0.zip',
        ]]);
        $this->http->addDownloadResponse('cdn.store.example.com', $this->file);
    }

    private function download($reply = false)
    {
        return $this->sdk->updater()->handle_package_download($reply, $this->marker);
    }

    private static function errorCode($result): ?string
    {
        return $result instanceof \WP_Error ? $result->get_error_code() : null;
    }

    public function testAnAuthorizedVerifiedPackageIsHandedToWordPress(): void
    {
        $this->authorize();

        $this->assertSame($this->file, $this->download());

        $this->assertSame(self::API . '/package/authorize', $this->http->getRequestHistory()[1]['url']);
        $this->assertSame([
            'license_key'       => self::LICENSE_KEY,
            'product_slug'      => self::SLUG,
            'instance_id'       => self::INSTANCE_ID,
            'site_url'          => 'https://client.example',
            'expected_checksum' => hash('sha256', self::PACKAGE),
        ], $this->requestBody(1));
        $this->assertSame(['method' => 'DOWNLOAD', 'url' => 'https://cdn.store.example.com/acme-chirp-2.0.0.zip', 'args' => ['timeout' => 300]], $this->http->getLastRequest());
    }

    public function testDownloadsAreRefusedWithoutALicense(): void
    {
        $this->assertSame('esl_license_required', self::errorCode($this->download()));
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testOtherDownloadsAreLeftToWordPress(): void
    {
        $updater = $this->sdk->updater();

        $this->assertSame('/tmp/already.zip', $updater->handle_package_download('/tmp/already.zip', $this->marker), 'another handler already answered');
        $this->assertFalse($updater->handle_package_download(false, 'https://downloads.wordpress.org/plugin/x.zip'));
        $this->assertFalse($updater->handle_package_download(false, 'esl://package/another-plugin/' . hash('sha256', 'x')), 'another plugin\'s package');
        $this->assertSame([], $this->http->getRequestHistory());
    }

    public function testAMalformedMarkerIsRejected(): void
    {
        $this->assertSame('esl_package_download_failed', self::errorCode($this->sdk->updater()->handle_package_download(false, 'esl://package/ACME/zz')));
    }

    public static function untrustedAuthorizations(): array
    {
        return [
            'different checksum'   => [['checksum' => str_repeat('0', 64)]],
            'no version'           => [['version' => '']],
            'no size'              => [['size' => 0]],
            'no package URL'       => [['package' => '']],
            'plain HTTP package'   => [['package' => 'http://cdn.store.example.com/p.zip']],
        ];
    }

    #[DataProvider('untrustedAuthorizations')]
    public function testUntrustedAuthorizationsAreRejectedBeforeDownloading(array $change): void
    {
        $this->authorize($change);

        $this->assertSame('esl_authorization_failed', self::errorCode($this->download()));
        $this->assertFalse($this->http->wasRequestMadeTo('cdn.store.example.com'), 'nothing is downloaded');
    }

    public function testARefusedAuthorizationIsReported(): void
    {
        $this->activate($this->sdk);
        $this->http->addJsonResponse('/package/authorize', ['ok' => false, 'code' => 'license_expired', 'message' => 'License has expired']);

        $result = $this->download();

        $this->assertSame('esl_authorization_failed', self::errorCode($result));
        $this->assertSame('License has expired', $result->get_error_message());
    }

    public function testASizeMismatchIsRejectedAndTheFileRemoved(): void
    {
        $this->authorize(['size' => strlen(self::PACKAGE) + 1]);

        $this->assertSame('esl_package_size_mismatch', self::errorCode($this->download()));
        $this->assertFileDoesNotExist($this->file);
    }

    public function testAChecksumMismatchIsRejectedAndTheFileRemoved(): void
    {
        $this->authorize();
        file_put_contents($this->file, strrev(self::PACKAGE));

        $this->assertSame('esl_package_checksum_mismatch', self::errorCode($this->download()));
        $this->assertFileDoesNotExist($this->file);
    }

    public function testAFailedDownloadIsReported(): void
    {
        $this->authorize();
        $this->http->addResponse('cdn.store.example.com', ['is_error' => true, 'error_message' => 'Not Found', 'file' => null]);

        $result = $this->download();

        $this->assertSame('esl_package_download_failed', self::errorCode($result));
        $this->assertSame('Not Found', $result->get_error_message());
    }

    public function testTheUpgraderIsLeftAloneForARemoteStore(): void
    {
        $this->authorize();
        $upgrader = new class() {
            public array $calls = [];

            public function maintenance_mode(bool $enable = false): void
            {
                $this->calls[] = $enable;
            }
        };

        $this->sdk->updater()->handle_package_download(false, $this->marker, $upgrader);

        $this->assertSame([], $upgrader->calls);
    }
}
