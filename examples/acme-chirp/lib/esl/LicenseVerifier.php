<?php

declare(strict_types=1);

/*
 * This file is part of the Easy Software License plugin.
 *
 * Minimum supported PHP version: 7.4 (also tested on 8.0–8.2).
 *
 * Design business logic to be testable without WordPress or WooCommerce.
 * WordPress-specific integration (hooks, options, meta) is tested separately.
 * Limit WordPress usage to thin integration layers tested separately.
 *
 * See the PremiumPocket Coding Standards and Testing Guidelines
 * documentation in this repository for full details.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

use OpenSSLAsymmetricKey;

/**
 * Verifies server-issued signed tokens stored in local license data.
 *
 * Called by LicenseSDK whenever activation or status data is accepted, and
 * again by is_license_valid() before stored license state is trusted. This
 * class ships inside distributed client plugins alongside LicenseSDK.
 *
 * The counterpart for server-side signing is:
 * LicenseServer\Signing\LicenseSigner
 *
 * build_canonical() in this class must produce output identical to
 * LicenseSigner::build_canonical() for the same field values.
 * Any change to the canonical format must be made in both classes simultaneously.
 *
 * Requires PHP 8.1+ with OpenSSL. The initial verification implementation supports RSA public keys using SHA-256.
 *
 * @since 0.16.0
 */
final class LicenseVerifier
{
    /**
     * Canonical field separator. Must match LicenseSigner::SEPARATOR.
     */
    private const SEPARATOR = '|';

    /**
     * Verify the signed_token stored in license data against a public key.
     *
     * Returns false on any failure: missing token, bad base64, bad signature,
     * malformed key, or openssl error. Never throws so the caller stays simple.
     *
     * LicenseSDK requires a shop public key at construction time. This method
     * still fails closed for an empty or malformed key.
     *
     * @since 0.16.0
     *
     * @param array  $license_data   Stored license data array. Must contain
     *                               signed_token, status, expires_at,
     *                               instance_id, product_slug, and
     *                               is_activated.
     * @param string $public_key_pem PEM-encoded public key string.
     *
     * @return bool True if signature is valid, false for any failure.
     */
    public static function verify(array $license_data, string $public_key_pem): bool
    {
        if ('' === $public_key_pem) {
            return false;
        }

        $token = $license_data['signed_token'] ?? '';

        if ('' === $token || ! \is_string($token)) {
            return false;
        }

        $signature = base64_decode($token, true);

        if (false === $signature || '' === $signature) {
            return false;
        }

        $public_key = openssl_pkey_get_public($public_key_pem);

        if (false === $public_key) {
            return false;
        }

        $canonical = self::build_canonical($license_data);
        $algorithm = self::resolve_algorithm($public_key);

        if (null === $algorithm) {
            return false;
        }

        // openssl_verify returns 1 for valid, 0 for invalid, -1 for error.
        return 1 === openssl_verify($canonical, $signature, $public_key, $algorithm);
    }

    /**
     * Build the canonical string from stored license data for verification.
     *
     * Must produce output identical to LicenseSigner::build_canonical() for
     * the same field values. The key difference is that the server payload
     * uses 'license_status' while the client stores it as 'status' -- this
     * method reads 'status' and maps it to the correct canonical position.
     *
     * Format: {status}|{expires_at}|{instance_id}|{product_slug}|{is_activated}
     *
     * is_activated is "1" only when the stored value is boolean true; anything
     * else, including a missing value, is "0".
     *
     * @since 0.16.0
     * @since 0.47.3 Includes is_activated as the fifth field.
     *
     * @param array $license_data Stored license data array.
     *
     * @return string Canonical string for signature verification.
     */
    public static function build_canonical(array $license_data): string
    {
        return implode(self::SEPARATOR, [
            (string) ($license_data['status']       ?? ''),
            (string) ($license_data['expires_at']   ?? ''),
            (string) ($license_data['instance_id']  ?? ''),
            (string) ($license_data['product_slug'] ?? ''),
            true === ($license_data['is_activated'] ?? null) ? '1' : '0',
        ]);
    }

    /**
     * Resolve the OpenSSL algorithm integer for the given key type.
     *
     * The first release intentionally supports RSA public keys only. RSA works
     * reliably through PHP's openssl_verify() API with an explicit SHA-256 digest.
     *
     * Ed25519 is intentionally not handled here. Although Ed25519 itself is a
     * good signature scheme, PHP/OpenSSL support for no-digest EdDSA verification
     * is not portable across OpenSSL builds. Treating generic EC keys as Ed25519
     * is also unsafe because normal ECDSA keys use a different verification flow.
     *
     * Mirrors LicenseSigner::resolve_algorithm() exactly so both sides agree
     * without the algorithm needing to be stored or transmitted.
     *
     * @param OpenSSLAsymmetricKey $key Parsed public key object.
     *
     * @return null|int OPENSSL_ALGO_SHA256 for supported RSA keys, null for unsupported keys.
     */
    private static function resolve_algorithm(OpenSSLAsymmetricKey $key): ?int
    {
        $details = openssl_pkey_get_details($key);

        if ( ! \is_array($details) || ! isset($details['type'])) {
            return null;
        }

        if (\OPENSSL_KEYTYPE_RSA !== $details['type']) {
            return null;
        }

        return OPENSSL_ALGO_SHA256;
    }
}
