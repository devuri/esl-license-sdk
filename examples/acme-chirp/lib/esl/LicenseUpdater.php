<?php

/*
 * ESL License SDK.
 *
 * Update checks, the "View details" modal and authorized package downloads.
 *
 * Ported from the Easy Software License plugin's client (ESL 0.39.0), which
 * remains the reference implementation.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

use WP_Error;

\defined('ABSPATH') || exit;

/**
 * WordPress-native updates for one plugin.
 *
 * LicenseSDK::with_auto_updates() hooks these handlers to update_plugins_{hostname},
 * plugins_api and upgrader_pre_download. Each handler returns its input untouched
 * for any plugin other than its own.
 */
final class LicenseUpdater
{
    private LicenseSDK $sdk;
    private HttpClientInterface $httpClient;
    private EnvironmentInterface $env;

    public function __construct(LicenseSDK $sdk, HttpClientInterface $httpClient, EnvironmentInterface $env)
    {
        $this->sdk        = $sdk;
        $this->httpClient = $httpClient;
        $this->env        = $env;
    }

    /**
     * Check for available updates.
     *
     * @param bool $use_cache Whether to use cached response (default: true)
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function check_update(bool $use_cache = true): array
    {
        if ( ! $this->sdk->is_update_ready()) {
            return [
                'success' => false,
                'error'   => 'Missing product slug or store URL.',
                'code'    => 'missing_configuration',
                'data'    => [],
            ];
        }

        if ($use_cache) {
            $cached = $this->sdk->get_cached_update();
            if (null !== $cached) {
                return $cached;
            }
        }

        $response = $this->sdk->get('/updates/' . rawurlencode((string) $this->sdk->get_product()['slug']));

        if ($response['success']) {
            $data = $this->sdk->extract_response_data($response);

            if (
                (string) ($data['product_slug'] ?? '') !== (string) $this->sdk->get_product()['slug']
                || (string) ($data['slug'] ?? '') !== (string) $this->sdk->get_product()['slug']
                || '' === (string) ($data['version'] ?? $data['new_version'] ?? '')
                || 1 !== preg_match('/^[a-f0-9]{64}$/', (string) ($data['checksum'] ?? ''))
                || (int) ($data['size'] ?? 0) <= 0
            ) {
                return [
                    'success' => false,
                    'error'   => 'Invalid update metadata from server.',
                    'code'    => 'invalid_response',
                    'data'    => [],
                ];
            }

            $this->sdk->set_cached_update($response);
        }

        return $response;
    }

    /**
     * @deprecated Use check_update() instead
     */
    public function get_update(): array
    {
        return $this->check_update();
    }

    /**
     * Handle the update_plugins_{hostname} filter for this plugin.
     *
     * WordPress calls this filter once for each plugin whose Update URI header
     * hostname matches the store_url host. The $plugin_file parameter is the
     * plugin's basename — we verify it matches before doing anything.
     *
     * The returned object shape is the full set of fields WordPress accepts on
     * the update transient, including all display fields (icons, banners, etc.)
     * so the native update UI renders completely without falling back to wp.org.
     *
     * @since 0.15.0 (replaces filter_update_plugins which used the old pre_set_site_transient hook)
     *
     * @param array|false $update      Existing update data (false = no update determined yet).
     * @param array       $plugin_data Plugin file header data.
     * @param string      $plugin_file Plugin basename (e.g. 'my-plugin/my-plugin.php').
     * @param array       $locales     Requested translation locales.
     *
     * @return array|false|object Update object when an update is available, false otherwise.
     */
    public function handle_update_check($update, array $plugin_data, string $plugin_file, array $locales)
    {
        // Only handle our own plugin.
        if ($plugin_file !== $this->sdk->get_plugin_basename()) {
            return $update;
        }

        if ( ! $this->sdk->is_update_ready()) {
            return $update;
        }

        // Keep stored license state current so a site removed in the store's
        // customer portal stops reporting an active license.
        $this->sdk->refresh_license_status();

        $response = $this->check_update(false);

        if ( ! $response['success']) {
            return $update;
        }

        $update_data = $this->sdk->extract_response_data($response);

        if (empty($update_data)) {
            return $update;
        }

        $remote_version  = $update_data['new_version'] ?? $update_data['version'] ?? '';
        $current_version = $plugin_data['Version'] ?? '0.0.0';

        if ( ! $remote_version || ! version_compare($current_version, $remote_version, '<')) {
            // Already up to date — return false so WordPress knows we checked.
            return false;
        }

        return (object) [
            // Required identification fields.
            'id'             => $this->sdk->get_product()['vendor'] . '/' . $this->sdk->get_product()['slug'],
            'slug'           => $this->sdk->get_product()['slug'],
            'plugin'         => $this->sdk->get_plugin_basename(),
            // WordPress requires `version` on Update URI filter responses.
            // Keep new_version as well for compatibility with existing consumers.
            'version'        => $remote_version,
            'new_version'    => $remote_version,

            // Download and info URLs.
            'package'        => $this->build_package_marker($update_data),
            'url'            => $update_data['url'] ?? $update_data['homepage'] ?? '',

            // Compatibility.
            'requires'       => $update_data['requires'] ?? '',
            'requires_php'   => $update_data['requires_php'] ?? '',
            'tested'         => $update_data['tested'] ?? '',

            // Shown inline in the plugins list under the update row.
            'upgrade_notice' => $update_data['upgrade_notice'] ?? '',

            // Icons shown on the Updates and Plugins screens.
            'icons'          => $update_data['icons'] ?? [],

            // Banners shown in the "View Details" modal header.
            'banners'        => $update_data['banners'] ?? [],
            'banners_rtl'    => $update_data['banners_rtl'] ?? [],

            // Hint for WordPress auto-update eligibility.
            'autoupdate'     => $update_data['autoupdate'] ?? false,
        ];
    }

    /**
     * Resolve an ESL package marker to a verified temporary file.
     *
     * @param mixed      $reply
     * @param null|mixed $upgrader
     *
     * @return mixed
     */
    public function handle_package_download($reply, string $package, $upgrader = null, array $hook_extra = [])
    {
        if (false !== $reply && null !== $reply) {
            return $reply;
        }

        if (0 !== strpos($package, 'esl://package/')) {
            return $reply;
        }

        if (1 !== preg_match('#^esl://package/([a-z0-9-]+)/([a-f0-9]{64})$#', $package, $matches)) {
            return new WP_Error('esl_package_download_failed', 'Invalid ESL package marker.');
        }

        $product_slug = (string) $matches[1];
        $checksum     = (string) $matches[2];

        if ($product_slug !== (string) $this->sdk->get_product()['slug']) {
            return $reply;
        }

        $license_key = (string) ($this->sdk->get_product()['license_key'] ?? '');

        if ('' === $license_key) {
            return new WP_Error('esl_license_required', 'A valid license is required to install this update.');
        }

        $restore_maintenance = $this->should_pause_same_site_maintenance($upgrader);

        if ($restore_maintenance) {
            $upgrader->maintenance_mode(false);
        }

        try {
            $authorization = $this->sdk->post('/package/authorize', [
                'license_key'       => $license_key,
                'product_slug'      => $product_slug,
                'instance_id'       => $this->sdk->get_instance_id(),
                'site_url'          => $this->env->homeUrl(),
                'expected_checksum' => $checksum,
            ]);

            if ( ! $authorization['success']) {
                return new WP_Error(
                    'esl_authorization_failed',
                    (string) ($authorization['error'] ?? 'Package authorization failed.')
                );
            }

            $authorized = $this->sdk->extract_response_data($authorization);
            $version    = (string) ($authorized['version'] ?? '');
            $size       = (int) ($authorized['size'] ?? 0);
            $url        = (string) ($authorized['package'] ?? '');

            if (
                '' === $version
                || $checksum !== (string) ($authorized['checksum'] ?? '')
                || $size <= 0
                || '' === $url
                || (0 !== strpos($url, 'https://') && ! $this->sdk->is_local_url($url))
            ) {
                return new WP_Error('esl_authorization_failed', 'Package authorization response did not match the update.');
            }

            $download = $this->httpClient->download($url, ['timeout' => 300]);
        } finally {
            if ($restore_maintenance) {
                $upgrader->maintenance_mode(true);
            }
        }

        $file = (string) ($download['file'] ?? '');

        if ( ! empty($download['is_error']) || '' === $file || ! is_file($file)) {
            return new WP_Error(
                'esl_package_download_failed',
                (string) ($download['error_message'] ?? 'Package download failed.')
            );
        }

        if (filesize($file) !== $size) {
            if (is_file($file)) {
                unlink($file);
            }

            return new WP_Error('esl_package_size_mismatch', 'Downloaded package size did not match the update metadata.');
        }

        $actual_checksum = hash_file('sha256', $file);

        if ( ! \is_string($actual_checksum) || ! hash_equals($checksum, $actual_checksum)) {
            if (is_file($file)) {
                unlink($file);
            }

            return new WP_Error('esl_package_checksum_mismatch', 'Downloaded package checksum did not match the update metadata.');
        }

        return $file;
    }

    /**
     * Provide plugin information for the update details modal.
     *
     * WordPress calls this when a user clicks "View Details" on an update
     * notification. Without this filter WordPress would query wp.org and return
     * nothing (or the wrong plugin). We serve the full info object so the modal
     * renders completely with changelog, banners, icons, and compatibility data.
     *
     * @param array|false|object $result Existing result (false = not yet handled).
     * @param string             $action API action name.
     * @param object             $args   Plugin API arguments.
     *
     * @return false|object Plugin information object, or false to pass through.
     */
    public function filter_plugins_api($result, string $action, $args)
    {
        if ('plugin_information' !== $action) {
            return $result;
        }

        if ( ! isset($args->slug) || $this->sdk->get_product()['slug'] !== $args->slug) {
            return $result;
        }

        if ( ! $this->sdk->is_update_ready()) {
            return $result;
        }

        $response = $this->check_update(false); // Fresh request for modal

        if ( ! $response['success']) {
            return $result;
        }

        $data = $this->sdk->extract_response_data($response);

        if (empty($data)) {
            return $result;
        }

        return (object) [
            // Identity.
            'name'           => $data['name'] ?? $this->sdk->get_product()['name'] ?? $this->sdk->get_product()['slug'],
            'slug'           => $this->sdk->get_product()['slug'],
            'version'        => $data['new_version'] ?? $data['version'] ?? '',

            // Author — accepts HTML (linked name).
            'author'         => $data['author'] ?? '',
            'author_profile' => $data['author_profile'] ?? '',

            // Plugin homepage shown as the "Visit plugin site" link in the modal.
            'homepage'       => $data['url'] ?? $data['homepage'] ?? '',

            // Compatibility.
            'requires'       => $data['requires'] ?? '',
            'tested'         => $data['tested'] ?? '',
            'requires_php'   => $data['requires_php'] ?? '',

            // Dates and download.
            'last_updated'   => $data['last_updated'] ?? '',
            'download_link'  => $this->build_package_marker($data),

            // Upgrade notice shown at the top of the changelog tab.
            'upgrade_notice' => $data['upgrade_notice'] ?? '',

            // Tab content. Keys become tab labels; 'description' and 'changelog'
            // are the two tabs WordPress shows by default.
            'sections'       => $data['sections'] ?? [
                'description' => '',
                'changelog'   => '',
            ],

            // Banner images shown in the modal header (low = 772×250, high = 1544×500).
            'banners'        => $data['banners'] ?? [],
            'banners_rtl'    => $data['banners_rtl'] ?? [],

            // Plugin icon shown on the Updates screen tile (1x, 2x, svg keys).
            'icons'          => $data['icons'] ?? [],
        ];
    }

    /**
     * Check whether same-site package requests need a brief maintenance pause.
     *
     * The bulk plugin upgrader enables maintenance mode before downloading active
     * plugin updates. A store hosted on the same site would otherwise reject its
     * own authorization and token-download requests with WordPress's 503 page.
     *
     * @param mixed $upgrader
     *
     * @since 0.22.7
     */
    private function should_pause_same_site_maintenance($upgrader): bool
    {
        if ( ! \is_object($upgrader) || ! method_exists($upgrader, 'maintenance_mode')) {
            return false;
        }

        $store_host = strtolower((string) parse_url($this->sdk->get_store_endpoint(), PHP_URL_HOST));
        $site_host  = strtolower((string) parse_url($this->env->homeUrl(), PHP_URL_HOST));

        if ('' === $store_host || $store_host !== $site_host) {
            return false;
        }

        return \function_exists('wp_is_maintenance_mode') && wp_is_maintenance_mode();
    }

    /**
     * Build the private package marker consumed by handle_package_download().
     *
     * @param array<string,mixed> $update_data
     *
     * @since 0.22.5
     */
    private function build_package_marker(array $update_data): string
    {
        $checksum = (string) ($update_data['checksum'] ?? '');

        if (1 !== preg_match('/^[a-f0-9]{64}$/', $checksum)) {
            return '';
        }

        return 'esl://package/' . (string) $this->sdk->get_product()['slug'] . '/' . $checksum;
    }
}
