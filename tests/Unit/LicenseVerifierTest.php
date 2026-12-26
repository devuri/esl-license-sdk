<?php

declare(strict_types=1);

namespace ESL\SDK\Tests\Unit;

use ESL\SDK\Tests\Support\SdkTestCase;
use ESL\SDK\V0_4_0\LicenseVerifier;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * RSA-SHA256 verification exactly as ESL implements it. Anything other than an
 * RSA key is unsupported and fails closed.
 */
final class LicenseVerifierTest extends SdkTestCase
{
    private static function license(array $changes = [], ?string $token = null): array
    {
        $payload = ['license_status' => 'active', 'expires_at' => self::EXPIRES_AT, 'instance_id' => self::INSTANCE_ID, 'product_slug' => self::SLUG, 'is_activated' => true];

        return $changes + [
            'status'       => 'active',
            'expires_at'   => self::EXPIRES_AT,
            'instance_id'  => self::INSTANCE_ID,
            'product_slug' => self::SLUG,
            'is_activated' => true,
            'signed_token' => $token ?? self::sign($payload),
        ];
    }

    public function testAValidSignatureVerifies(): void
    {
        $this->assertTrue(LicenseVerifier::verify(self::license(), self::key('store-public.pem')));
    }

    public static function tamperedFields(): array
    {
        return [
            'status'       => [['status' => 'expired']],
            'expires_at'   => [['expires_at' => '2099-01-01 00:00:00']],
            'instance_id'  => [['instance_id' => str_repeat('ef', 32)]],
            'product_slug' => [['product_slug' => 'other-plugin']],
            'is_activated' => [['is_activated' => false]],
        ];
    }

    #[DataProvider('tamperedFields')]
    public function testEverySignedFieldIsProtected(array $change): void
    {
        $this->assertFalse(LicenseVerifier::verify(self::license($change), self::key('store-public.pem')));
    }

    public static function invalidTokens(): array
    {
        return [
            'empty token'         => [''],
            'not base64'          => ['%%%not-base64%%%'],
            'truncated signature' => [base64_encode(str_repeat('x', 100))],
        ];
    }

    #[DataProvider('invalidTokens')]
    public function testMalformedTokensFail(string $token): void
    {
        $this->assertFalse(LicenseVerifier::verify(self::license([], $token), self::key('store-public.pem')));
    }

    public function testTheWrongPublicKeyFails(): void
    {
        $this->assertFalse(LicenseVerifier::verify(self::license(), self::key('other-public.pem')));
    }

    public function testMissingOrInvalidPublicKeyFails(): void
    {
        $this->assertFalse(LicenseVerifier::verify(self::license(), ''));
        $this->assertFalse(LicenseVerifier::verify(self::license(), "-----BEGIN PUBLIC KEY-----\nnope\n-----END PUBLIC KEY-----"));
    }

    public function testSha1SignaturesAreRejected(): void
    {
        openssl_sign(LicenseVerifier::build_canonical(self::license()), $sha1, openssl_pkey_get_private(self::key('store-private.pem')), OPENSSL_ALGO_SHA1);

        $this->assertFalse(LicenseVerifier::verify(self::license([], base64_encode($sha1)), self::key('store-public.pem')));
    }

    public function testEcKeysAreUnsupported(): void
    {
        openssl_sign(LicenseVerifier::build_canonical(self::license()), $signature, openssl_pkey_get_private(self::key('ec-private.pem')), OPENSSL_ALGO_SHA256);

        $this->assertFalse(LicenseVerifier::verify(self::license([], base64_encode($signature)), self::key('ec-public.pem')));
    }

    public function testEd25519KeysAreUnsupported(): void
    {
        $private = openssl_pkey_get_private(self::key('ed25519-private.pem'));
        $raw     = openssl_pkey_get_details($private)['ed25519']['priv_key'] ?? null;
        $public  = openssl_pkey_get_details($private)['ed25519']['pub_key'] ?? null;
        $signature = null !== $raw && null !== $public
            ? sodium_crypto_sign_detached(LicenseVerifier::build_canonical(self::license()), $raw . $public)
            : str_repeat("\0", 64);

        $this->assertFalse(LicenseVerifier::verify(self::license([], base64_encode($signature)), self::key('ed25519-public.pem')));
    }

    public function testCanonicalFormIsTheServersSignedString(): void
    {
        $this->assertSame(
            'active|2027-12-17 00:00:00|' . self::INSTANCE_ID . '|acme-chirp|1',
            LicenseVerifier::build_canonical(self::license())
        );
        $this->assertSame('||||0', LicenseVerifier::build_canonical([]));
        $this->assertSame('0', substr(LicenseVerifier::build_canonical(['is_activated' => 1]), -1), 'only boolean true signs as activated');
    }
}
