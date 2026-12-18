<?php

/*
 * ESL License SDK.
 *
 * Store public keys bundled with the SDK, referenced by ID.
 *
 * Each key is a PEM file in the keys directory next to this one, named after
 * its permanent ID (keys/esl_pk_001.pem, keys/esl_pk_002.pem, ...). Adding a
 * key means adding a file; nothing here lists the keys.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

use InvalidArgumentException;

\defined('ABSPATH') || exit;

/**
 * Resolves a public_key_id setting to the bundled PEM it names.
 *
 * This is an integration convenience only: the result is the same single PEM
 * string a plugin could pass as public_key, and LicenseSDK and LicenseVerifier
 * receive and use it exactly as before. There is no default key, no fallback
 * and no attempt to verify against more than one key.
 */
final class BundledPublicKeys
{
    /**
     * The directory, inside an SDK copy, that holds the bundled keys.
     */
    public const KEYS_DIR = 'keys';

    /**
     * esl_pk_ followed by the key number: three digits, zero-padded, up to 999
     * (esl_pk_001), then as many digits as needed with no leading zero
     * (esl_pk_1000). The lookaheads rule out esl_pk_000 and extra leading
     * zeros, so each number has exactly one ID, and an ID holds nothing but
     * lowercase letters, digits and underscores.
     */
    public const ID_PATTERN = '/^(?!esl_pk_000$)(?!esl_pk_0[0-9]{3})esl_pk_[0-9]{3,}$/D';

    /**
     * A bundled key file is one PEM "PUBLIC KEY" block and nothing else.
     */
    private const PEM_PATTERN = '/\A-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+\/=\r\n]+-----END PUBLIC KEY-----\r?\n?\z/';

    private const MIN_RSA_BITS = 2048;

    private const MAX_FILE_BYTES = 16384;

    /**
     * Turn public_key_id into public_key for register().
     *
     * - public_key only: returned unchanged.
     * - public_key_id only: public_key is set to the bundled PEM and
     *   public_key_id is removed.
     * - both: rejected.
     * - neither: returned unchanged, so LicenseSDK reports the missing key as before.
     *
     * @param array<string, mixed> $config The plugin's register() configuration.
     * @param string               $dir    The SDK copy's own directory (the
     *                                     calling init.php's __DIR__). Copies of
     *                                     one release share these classes, so
     *                                     each copy names the directory it
     *                                     resolves from.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When both settings are given, or the ID is
     *                                  invalid, unknown or names an invalid key.
     */
    public static function resolve(array $config, string $dir): array
    {
        if ( ! \array_key_exists('public_key_id', $config)) {
            return $config;
        }

        if (\array_key_exists('public_key', $config)) {
            throw new InvalidArgumentException('ESL SDK: set either "public_key" or "public_key_id", not both.');
        }

        $config['public_key'] = self::get($config['public_key_id'], $dir);
        unset($config['public_key_id']);

        return $config;
    }

    /**
     * The PEM of a bundled key, exactly as stored in its file.
     *
     * @param mixed  $id  The key ID, for example 'esl_pk_001'.
     * @param string $dir The SDK copy's directory (the one holding keys/).
     *
     * @throws InvalidArgumentException When the ID is invalid or unknown, or its
     *                                  file is unreadable or not an RSA public key.
     */
    public static function get($id, string $dir): string
    {
        if ( ! \is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidArgumentException(sprintf(
                'ESL SDK: "public_key_id" must be a bundled key ID such as "esl_pk_001"; %s is not valid.',
                \is_string($id) ? '"' . self::printable($id) . '"' : 'a value of type ' . \gettype($id)
            ));
        }

        // The ID was validated above, so this path stays inside the keys directory.
        $keys = rtrim($dir, '/\\') . '/' . self::KEYS_DIR;
        $file = $keys . '/' . $id . '.pem';

        if (is_link($keys) || ! is_file($file) || is_link($file)) {
            throw new InvalidArgumentException(sprintf(
                'ESL SDK: this SDK copy has no bundled public key "%s". Check the ID, or update the SDK to a release that includes it.',
                $id
            ));
        }

        $pem = filesize($file) <= self::MAX_FILE_BYTES ? @file_get_contents($file) : false;

        if ( ! \is_string($pem)) {
            throw new InvalidArgumentException(sprintf('ESL SDK: the bundled public key "%s" could not be read.', $id));
        }

        if ( ! self::is_rsa_public_key($pem)) {
            throw new InvalidArgumentException(sprintf(
                'ESL SDK: the bundled public key "%s" is not a valid RSA public key of at least %d bits.',
                $id,
                self::MIN_RSA_BITS
            ));
        }

        return $pem;
    }

    /**
     * Whether $pem is a single PEM public key block holding an RSA key of at
     * least MIN_RSA_BITS. Private keys and certificates are rejected.
     */
    public static function is_rsa_public_key(string $pem): bool
    {
        if (1 !== preg_match(self::PEM_PATTERN, $pem)) {
            return false;
        }

        $key = @openssl_pkey_get_public($pem);
        if (false === $key) {
            return false;
        }

        $details = openssl_pkey_get_details($key);

        return \is_array($details)
            && \OPENSSL_KEYTYPE_RSA === ($details['type'] ?? null)
            && (int) ($details['bits'] ?? 0) >= self::MIN_RSA_BITS;
    }

    /** A short, printable version of an untrusted value for error messages. */
    private static function printable(string $value): string
    {
        $value = (string) preg_replace('/[^\x20-\x7E]/', '?', $value);

        return \strlen($value) > 40 ? substr($value, 0, 40) . '...' : $value;
    }
}
