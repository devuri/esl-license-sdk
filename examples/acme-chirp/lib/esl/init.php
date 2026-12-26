<?php

/*
 * ESL License SDK — entry point.
 *
 *     $esl = require __DIR__ . '/lib/esl/init.php';
 *
 *     $esl->register(__FILE__, [
 *         'vendor'        => 'acme',
 *         'public_key_id' => 'esl_pk_001', // or 'public_key' => ACME_PUBLIC_KEY
 *     ]);
 *
 * Any number of plugins can include their own copy of this SDK. A copy installed
 * with `esl-sdk install` lives in the plugin's own namespace; a copy included
 * directly keeps its release namespace (ESL\SDK\Vx_y_z), so different releases
 * never share a class name and copies of the same release load their classes
 * once. This file defines no global functions, constants or classes.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

if ( ! \class_exists(LicenseSDK::class, false)) {
    // Boundaries to WordPress, then the SDK classes; LicenseSDK last, because
    // its presence is what marks this copy's classes as loaded.
    require __DIR__ . '/OptionStorageInterface.php';
    require __DIR__ . '/TransientStorageInterface.php';
    require __DIR__ . '/HttpClientInterface.php';
    require __DIR__ . '/HooksInterface.php';
    require __DIR__ . '/EnvironmentInterface.php';
    require __DIR__ . '/WPOptionStorage.php';
    require __DIR__ . '/WPTransientStorage.php';
    require __DIR__ . '/WPHttpClient.php';
    require __DIR__ . '/WPHooks.php';
    require __DIR__ . '/WPEnvironment.php';
    require __DIR__ . '/LicenseVerifier.php';
    require __DIR__ . '/LicenseUpdater.php';
    require __DIR__ . '/LicenseEndpoints.php';
    require __DIR__ . '/LicensePage.php';
    require __DIR__ . '/BundledPublicKeys.php';
    require __DIR__ . '/LicenseSDK.php';
}

return new class() {
    /**
     * Register a plugin for licensing and updates.
     *
     * Call this while the plugin's main file loads. Required config keys:
     * vendor, and either public_key (a PEM) or public_key_id (the ID of a key
     * bundled in this directory, such as 'esl_pk_001'). The product is named by
     * its slug: the plugin folder, or a slug setting equal to its slug in ESL. The plugin
     * header must declare an Update URI pointing at the store (or pass store_url).
     *
     * @param string $file   The plugin's main file (__FILE__).
     * @param array  $config Configuration; see README.md for optional keys.
     *
     * @return LicenseSDK The plugin's SDK instance, e.g. for is_license_valid().
     */
    public function register(string $file, array $config): LicenseSDK
    {
        // Keys resolve from this copy's own directory, whichever copy loaded the classes.
        return LicenseSDK::register_plugin($file, BundledPublicKeys::resolve($config, __DIR__));
    }
};
