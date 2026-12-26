<?php
/**
 * Plugin Name:       Acme Chirp
 * Description:       Example plugin licensed and updated through the ESL SDK.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      8.1
 * Author:            Acme
 * License:           GPL-2.0-or-later
 * Text Domain:       acme-chirp
 * Update URI:        https://store.example.com/
 */

namespace Acme\Chirp;

\defined('ABSPATH') || exit;

// The store's RSA public key (PEM), from your ESL store. It is public, not a secret.
// If the SDK bundles your store's key, pass its ID instead of the PEM, for
// example 'public_key_id' => 'esl_pk_001', and leave out this constant.
const STORE_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
REPLACE-WITH-YOUR-STORE-PUBLIC-KEY
-----END PUBLIC KEY-----
PEM;

$esl = require __DIR__ . '/lib/esl/init.php';

// The product is named by its slug, this plugin's folder (acme-chirp), which
// must equal the product's slug in ESL. Pass 'slug' if they differ.
$license = $esl->register(__FILE__, [
    'vendor'     => 'acme',
    'public_key' => STORE_PUBLIC_KEY,
]);

// A premium feature, available while the license is valid: [acme_chirp]
add_shortcode('acme_chirp', static function () use ($license): string {
    return $license->is_license_valid()
        ? '<p class="acme-chirp">Chirp! Premium features are active.</p>'
        : '<p class="acme-chirp">Activate your Acme Chirp license to enable this feature.</p>';
});
