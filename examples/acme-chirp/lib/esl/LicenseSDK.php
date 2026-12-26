<?php

/*
 * ESL License SDK.
 *
 * Registration, configuration and the licensing lifecycle.
 *
 * Ported from the Easy Software License plugin's client (matches ESL 0.64.0), which
 * remains the reference implementation.
 */

/*
 * The namespace is internal. Each release has its own (ESL\SDK\V0_4_0 for 0.4.0)
 * and `esl-sdk install` replaces it with a plugin-specific one, so plugins that
 * bundle different SDK copies never share a class name. Plugins load the SDK
 * through init.php and never reference this namespace.
 */
namespace Acme\Chirp\EslSdk_0f8366b1153b;

use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

\defined('ABSPATH') || exit;

/**
 * Registration, configuration and licensing lifecycle for one plugin.
 *
 * Update handling lives in LicenseUpdater and the inbound ping/heartbeat REST
 * routes in LicenseEndpoints. WordPress is reached only through the injected
 * adapters, so the logic here is unit-testable without WordPress.
 */
class LicenseSDK
{
    /**
     * REST namespace (versioned).
     */
    public const API_NAMESPACE = 'esl/v1';

    /**
     * SDK release. The release namespace (ESL\SDK\V0_4_0) must match it.
     */
    public const SDK_VERSION = '0.4.0';

    /**
     * Prefix of the callback route id: md5(ROUTE_PREFIX . product_slug).
     * Must equal the store's LicenseServer\PingbackHelper::buildRouteId().
     */
    public const ROUTE_PREFIX = 'esl-route|';

    /**
     * Store endpoints that call this site's domain-check route (ping) before
     * they answer, for a product in domain verification mode. post() stores
     * the pingback credential for exactly these requests, so no caller has
     * to. Kept equal to the store's endpoints by the reference tests.
     */
    public const DOMAIN_CHECKED_ENDPOINTS = ['/license/activate', '/license/check', '/license/deactivate', '/package/authorize'];

    /** Upper bound on how long the pingback credential can outlive a request that never returns (seconds). */
    public const PINGBACK_TTL = 300;

    // -------------------------------------------------------------------------
    // Phase 1: Error resolution maps
    // Moved here from LicensePage so the SDK owns the canonical error vocabulary
    // it issues. LicensePage previously held private copies of these maps.
    // -------------------------------------------------------------------------

    /**
     * Error code → user-friendly message map (ESL v0.6.0+).
     *
     * Keys are canonical error codes returned by the license server.
     * Values are English strings passed through __() at call-time so they
     * remain translatable even though the array is defined as a constant.
     *
     * @since 0.15.0 (moved from LicensePage)
     */
    private const ERROR_CODE_MAP = [
        'invalid_license'            => 'This license key was not found. Please check for typos.',
        'license_expired'            => 'Your license has expired. Please renew to continue.',
        'license_suspended'          => 'This license has been suspended. Please contact support.',
        'license_revoked'            => 'This license has been permanently revoked.',
        'license_deactivated'        => 'This license has been deactivated.',
        'seat_limit_reached'         => "You've reached the maximum number of site activations. Deactivate another site first or upgrade your license.",
        'activation_required'        => 'License must be activated before performing this action.',
        'activation_not_found'       => 'No activation found for this site.',
        'already_activated'          => 'This site is already activated with this license.',
        'product_not_entitled'       => 'Your license does not include access to this product.',
        'invalid_product'            => 'Product not found. Please contact support.',
        'invalid_signature'          => 'The license server returned an invalid signed response. Please contact support.',
        'domain_verification_failed' => 'Could not verify this site. Please ensure the plugin is properly installed.',
        'missing_instance_id'        => 'Client configuration error. Please reinstall the plugin or contact support.',
        'invalid_instance_id'        => 'Invalid client identifier. Please reinstall the plugin or contact support.',
        'missing_product'            => 'Product configuration error. Please contact support.',
        'missing_params'             => 'Missing required information. Please try again.',
        'activation_failed'          => 'The license server could not activate this site. Please try again.',
        'deactivation_failed'        => 'The license server could not deactivate this site. Please try again.',
        'server_config_error'        => 'The license server is not configured correctly. Please contact support.',
        'product_configuration_error' => 'Product configuration error. Please contact support.',
        'esl_rate_limited'           => 'Too many requests. Please wait a few minutes and try again.',
        'http_error'                 => 'Could not connect to the license server. Please check your internet connection.',
        'invalid_response'           => 'Received an invalid response from the license server. Please try again later.',
    ];

    /**
     * Legacy string-based error map (pre-v0.6.0 fallback).
     *
     * Keys are substrings matched case-insensitively against the raw API
     * error string. Values follow the same convention as ERROR_CODE_MAP.
     *
     * @since 0.15.0 (moved from LicensePage)
     */
    private const ERROR_STRING_MAP = [
        'Invalid license key'             => 'This license key was not found. Please check for typos.',
        'License has expired'             => 'Your license has expired. Please renew to continue.',
        'Activation limit reached'        => "You've reached the maximum number of activations. Deactivate another site first.",
        'Could not verify site ownership' => 'Could not verify this site. Please ensure the plugin is properly installed.',
        'Product ID mismatch'             => 'This license key is for a different product.',
        'License is suspended'            => 'This license has been suspended. Please contact support.',
        'License is revoked'              => 'This license has been permanently revoked.',
        'not entitled'                    => 'Your license does not include access to this product.',
        'seat limit'                      => "You've reached the maximum number of site activations.",
    ];

    protected string $plugin_basename;
    protected array $product;
    protected string $transient_key = '_esl_pingback_';
    protected string $transient;

    /**
     * Option key for persistent license storage.
     */
    protected ?string $option_key = null;

    /**
     * Option key for instance_id storage.
     * Uses vendor namespace to share across multiple plugins from same vendor.
     */
    protected string $instance_id_option;

    /**
     * Transient key for caching update/status responses.
     */
    protected ?string $cache_transient_key = null;

    /**
     * Cache TTL in seconds.
     */
    protected int $cache_ttl;

    /**
     * Whether auto-updates integration is enabled.
     */
    protected bool $auto_updates_enabled = false;

    /**
     * Whether admin notices are enabled.
     */
    protected bool $admin_notices_enabled = false;

    /**
     * Admin notices configuration.
     */
    protected array $notices_config = [
        'expiry_warning_days' => 30,
        'screens'             => [], // Empty = all screens
    ];

    /**
     * Text domain for translations.
     */
    protected string $text_domain = 'esl-license-sdk';

    /**
     * Unique route identifier for REST API pingback.
     * CHANGED in v0.9.0: Now uses product_slug instead of md5 hash.
     */
    protected string $route_id;

    /**
     * Cached instance_id for this request.
     */
    protected ?string $instance_id_cache = null;

    /**
     * Store server endpoint.
     */
    protected string $store_endpoint;

    /**
     * Update handler, created on first use (see updater()).
     */
    protected ?LicenseUpdater $updater = null;

    /**
     * Ping and heartbeat route handler, created on first use (see endpoints()).
     */
    protected ?LicenseEndpoints $endpoints = null;

    // -------------------------------------------------------------------------
    // Dependency Injection - Adapters for WordPress APIs
    // -------------------------------------------------------------------------

    /**
     * Option storage adapter.
     *
     * @since 0.8.0
     *
     * @var OptionStorageInterface
     */
    protected OptionStorageInterface $optionStorage;

    /**
     * Transient storage adapter.
     *
     * @since 0.8.0
     *
     * @var TransientStorageInterface
     */
    protected TransientStorageInterface $transientStorage;

    /**
     * HTTP client adapter.
     *
     * @since 0.8.0
     *
     * @var HttpClientInterface
     */
    protected HttpClientInterface $httpClient;

    /**
     * Environment adapter.
     *
     * @since 0.8.0
     *
     * @var EnvironmentInterface
     */
    protected EnvironmentInterface $env;

    /**
     * Hooks adapter.
     *
     * @since 0.8.0
     *
     * @var HooksInterface
     */
    protected HooksInterface $hooks;

    /**
     * @param string                         $plugin_basename  Plugin basename (e.g., 'my-plugin/my-plugin.php')
     * @param array                          $product          Product configuration array (see configure())
     * @param null|OptionStorageInterface    $optionStorage    Option storage adapter (null = WordPress)
     * @param null|TransientStorageInterface $transientStorage Transient storage adapter (null = WordPress)
     * @param null|HttpClientInterface       $httpClient       HTTP client adapter (null = WordPress)
     * @param null|EnvironmentInterface      $env              Environment adapter (null = WordPress)
     * @param null|HooksInterface            $hooks            Hooks adapter (null = WordPress)
     */
    public function __construct(
        string $plugin_basename,
        array $product,
        ?OptionStorageInterface $optionStorage = null,
        ?TransientStorageInterface $transientStorage = null,
        ?HttpClientInterface $httpClient = null,
        ?EnvironmentInterface $env = null,
        ?HooksInterface $hooks = null
    ) {
        $configured_product = array_merge([
            'update_uri'  => null,
            'rest_prefix' => 'wp-json',
            'license_key' => null,
            'type'        => 'plugin',
            'secret_key'  => null,
            'vendor'      => 'esl',
            'account_url' => null,
            'support_url' => null,
        ], $product);
        $configured_product['basename'] = $plugin_basename;

        if ( ! \array_key_exists('name', $configured_product) || '' === trim((string) $configured_product['name'])) {
            $configured_product['name'] = $configured_product['slug'] ?? '';
        }

        $this->assert_required_configuration($plugin_basename, $configured_product);

        $this->product         = $configured_product;
        $this->plugin_basename = $plugin_basename;

        // These adapters are deliberate extension points. Null means the named
        // WordPress implementation, not a missing runtime dependency.
        $this->optionStorage    = $optionStorage ?? new WPOptionStorage();
        $this->transientStorage = $transientStorage ?? new WPTransientStorage();
        $this->httpClient       = $httpClient ?? new WPHttpClient();
        $this->env              = $env ?? new WPEnvironment();
        $this->hooks            = $hooks ?? new WPHooks();

        // Set cache TTL default (use constant if defined, otherwise literal value).
        $this->cache_ttl = \defined('HOUR_IN_SECONDS') ? 12 * HOUR_IN_SECONDS : 43200;

        $this->store_endpoint = $this->build_store_endpoint(
            (string) $this->product['store_url'],
            (string) $this->product['rest_prefix']
        );

        // Build unique identifiers only after required configuration is valid.
        $product_hash    = md5($plugin_basename . (string) $this->product['slug']);
        $this->transient = $this->transient_key . $product_hash;
        $this->cache_transient_key = '_esl_cache_' . $product_hash;

        $this->route_id = self::route_id_for((string) $this->product['slug']);

        $vendor       = $this->env->sanitizeKey((string) $this->product['vendor']);
        $product_slug = $this->env->sanitizeKey((string) $this->product['slug']);

        if ('' === $vendor || '' === $product_slug) {
            throw new InvalidArgumentException('Product vendor and slug must remain valid after sanitization.');
        }

        $this->instance_id_option = "esl_{$vendor}_instance_id";
        $this->product['admin_slug'] = $this->get_admin_page_slug($vendor, $product_slug);

        // NOTE: Do NOT fall back to the pingback transient for the runtime license key.
        // The pingback transient is temporary credentials for domain verification and
        // must remain isolated from runtime license state.
    }

    public static function init(string $plugin_basename, array $product): self
    {
        return new self($plugin_basename, $product);
    }

    /**
     * Register a plugin with the license SDK — opinionated one-call setup.
     *
     * This is the recommended entry point for the vast majority of plugins.
     * It derives every configuration value it can from the four required inputs
     * and makes sensible decisions for everything else so plugin authors do not
     * have to think about them.
     *
     * REQUIRED INPUTS
     *
     * @param string                    $basename   Plugin basename (e.g. 'wp-chirp/wp-chirp.php').
     *                                              Pass plugin_basename(__FILE__) or a pre-defined
     *                                              constant: define('WP_CHIRP_BASENAME', plugin_basename(__FILE__))
     *                                              The basename is used for hook registration and update checks —
     *                                              passing a raw file path will break both.
     * @param string                    $store_url  The store's base URL, e.g. 'https://store.example.com'.
     *                                              Must match the Update URI header hostname in the plugin file.
     * @param string                    $vendor     Vendor slug, e.g. 'acmeco'. Scopes the shared instance_id
     *                                              so multiple plugins from the same vendor share one identifier
     *                                              per WordPress installation.
     * @param string                    $public_key Shop public key used to verify every activation and status
     *                                              response. This is the public half of the key pair owned by
     *                                              the shop running the ESL server.
     * @param null|LicensePage         $page       The admin page. Null (default) for the standard page.
     *
     * OPTIONAL OVERRIDES
     * @param array $overrides Escape hatch for non-default behaviour. All keys are optional.
     *
     *   Product config overrides (passed through to LicenseSDK::init()):
     *     'slug'        string        Override the derived product slug. The slug names the
     *                                 product on the store and must equal its slug in ESL.
     *     'name'        string        Override the plugin display name.
     *     'option_key'  string        Override the wp_options key for license storage.
     *     'text_domain' string        Override the translation text domain.
     *     'account_url' string|null   Override the customer account page URL.
     *                                 Defaults to the store's licence portal,
     *                                 {store_url}/esl-account/licenses/.
     *                                 Pass null to suppress the help link entirely.
     *     'support_url' string|null   A support page URL. No default: the link
     *                                 appears only when one is given.
     *     'update_uri'  string|null   Literal Update URI from the plugin header when
     *                                 its hostname differs from store_url.
     *
     *   Behaviour flags:
     *     'admin_notices' bool|array  true (default) calls with_admin_notices().
     *                                 Pass an array to configure it, e.g.:
     *                                   ['expiry_warning_days' => 14]
     *                                 Pass false to disable admin notices entirely.
     *     'heartbeat'     bool        false (default). Pass true to call init_heartbeat().
     *     'cache_ttl'     int         Cache TTL in seconds passed to with_auto_updates().
     *                                 Defaults to the SDK's 12-hour default.
     *
     * RETURNS
     *
     * @return self The configured SDK instance. The return value can be ignored for
     *              the common case; capture it when you need to call SDK methods
     *              after registration (e.g. is_license_valid() in a feature gate).
     *
     * WHAT THIS FUNCTION ALWAYS DOES
     *
     * Regardless of overrides, register() always:
     *   - Calls with_option_storage()   — license data must persist
     *   - Calls with_auto_updates()     — seamless update delivery is the point
     *   - Calls with_admin_notices()    — users need expiry and seat-limit warnings
     *   - Calls init_pingback()         — required for activation to work
     *   - Calls $page->set_sdk() + $page->boot() — users need a UI to enter their key
     *                                               ($page defaults to LicensePage when null)
     *
     * Developers who need to skip any of these should use LicenseSDK::init()
     * directly and wire the SDK manually.
     *
     * PLUGIN FILE HEADER REQUIREMENT
     *
     * For with_auto_updates() to work, the plugin's main PHP file header must
     * declare an Update URI. Its hostname must match $store_url unless an
     * explicit `update_uri` override is supplied:
     *
     *   Update URI: https://store.example.com/
     *
     * Without this header WordPress will not fire the update hook. See
     * INTEGRATION.md for details.
     *
     * @since 0.15.0
     */
    public static function register(
        string $basename,
        string $store_url,
        string $vendor,
        string $public_key,
        ?LicensePage $page = null,
        array $overrides = []
    ): self {
        $configuration = self::configure($basename, $store_url, $vendor, $public_key, $overrides);

        $sdk = new self($basename, $configuration['product']);
        $sdk->apply($configuration);

        // ── Register the admin page ───────────────────────────────────────

        $page = $page ?? new LicensePage();
        $page->set_sdk($sdk);
        $page->boot();

        return $sdk;
    }

    /**
     * Derive the full configuration register() applies. Pure: no WordPress state.
     *
     * Same derivation as ESL's LicenseSDK::register(): slug from the basename,
     * option key {vendor}_{slug}_license, text domain = slug, the account link
     * to the store's licence portal and no support link, admin notices on and
     * heartbeat off unless overridden. Products are named by slug only: an
     * id override is refused.
     *
     * @return array{product: array, option_key: string, cache_ttl: int, admin_notices: false|array, heartbeat: bool}
     */
    public static function configure(
        string $basename,
        string $store_url,
        string $vendor,
        string $public_key,
        array $overrides = []
    ): array {
        if (\array_key_exists('id', $overrides)) {
            throw new InvalidArgumentException('ESL products are identified by their slug: remove the id override.');
        }

        // Slug: directory name from the basename, hyphens preserved (WP convention).
        $slug = isset($overrides['slug']) ? (string) $overrides['slug'] : \dirname($basename);

        $name = isset($overrides['name']) ? (string) $overrides['name'] : self::derive_plugin_name($slug);

        // {vendor}_{slug}_license with hyphens converted to underscores.
        $option_key = isset($overrides['option_key'])
            ? (string) $overrides['option_key']
            : sanitize_key($vendor) . '_' . str_replace('-', '_', sanitize_key($slug)) . '_license';

        $text_domain = isset($overrides['text_domain']) ? (string) $overrides['text_domain'] : $slug;

        // account_url defaults to the store's licence portal (a fixed ESL path);
        // null suppresses the link. support_url has no default: ESL has no
        // fixed support page, so the link appears only when one is given.
        $store_url_trimmed = rtrim($store_url, '/');
        $account_url = \array_key_exists('account_url', $overrides) ? $overrides['account_url'] : $store_url_trimmed . '/esl-account/licenses/';
        $support_url = $overrides['support_url'] ?? null;

        // Admin notices: on by default; false disables, an array configures.
        $notices = $overrides['admin_notices'] ?? true;
        if (false !== $notices) {
            $notices = \is_array($notices) ? $notices : [];
            if ( ! isset($notices['text_domain'])) {
                $notices['text_domain'] = $text_domain;
            }
        }

        return [
            'product' => [
                'slug'        => $slug,
                'name'        => $name,
                'store_url'   => $store_url,
                'update_uri'  => $overrides['update_uri'] ?? null,
                'public_key'  => $public_key,
                'vendor'      => $vendor,
                'account_url' => $account_url,
                'support_url' => $support_url,
            ],
            'option_key'    => $option_key,
            'cache_ttl'     => isset($overrides['cache_ttl']) ? (int) $overrides['cache_ttl'] : 0,
            'admin_notices' => $notices,
            'heartbeat'     => ! empty($overrides['heartbeat']),
        ];
    }

    /**
     * Wire storage, updates, notices and routes from configure()'s result,
     * in the order ESL's register() does.
     */
    public function apply(array $configuration): self
    {
        $this->with_option_storage($configuration['option_key']);
        $this->with_auto_updates($configuration['cache_ttl']);

        if (false !== $configuration['admin_notices']) {
            $this->with_admin_notices($configuration['admin_notices']);
        }

        $this->init_pingback();

        if ($configuration['heartbeat']) {
            $this->init_heartbeat();
        }

        return $this;
    }

    /**
     * Register a plugin from its main file. This is what init.php's register() calls.
     *
     * @param string $file   The plugin's main file (__FILE__).
     * @param array  $config See from_plugin_headers().
     *
     * @throws InvalidArgumentException When required configuration is missing.
     */
    public static function register_plugin(string $file, array $config): self
    {
        $headers = get_file_data($file, [
            'name'        => 'Plugin Name',
            'text_domain' => 'Text Domain',
            'update_uri'  => 'Update URI',
        ], 'plugin');

        $args = self::from_plugin_headers(plugin_basename($file), $headers, $config);

        if ('' === trim((string) $headers['update_uri'])) {
            _doing_it_wrong(
                __METHOD__,
                'ESL SDK: the plugin file has no "Update URI" header, so WordPress will not deliver updates for it.',
                '0.1.0'
            );
        }

        return self::register(...$args);
    }

    /**
     * Turn a plugin's header and the developer's config into register() arguments.
     * Pure: no WordPress state.
     *
     * Required config: vendor and public_key. The product is named by its slug
     * (the plugin folder, or the slug setting); a product_id or id setting is
     * refused. The plugin name, text domain and Update URI come from the header;
     * store_url defaults to the Update URI. Every other config key is passed to
     * register() as an override.
     *
     * @param array{name?: string, text_domain?: string, update_uri?: string} $headers
     *
     * @throws InvalidArgumentException When required configuration is missing.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: null, 5: array}
     */
    public static function from_plugin_headers(string $basename, array $headers, array $config): array
    {
        foreach (['product_id', 'id'] as $removed) {
            if (\array_key_exists($removed, $config)) {
                throw new InvalidArgumentException(sprintf('ESL SDK: products are identified by their slug: remove the "%s" setting.', $removed));
            }
        }

        foreach (['vendor', 'public_key'] as $required) {
            if (empty($config[$required])) {
                throw new InvalidArgumentException(sprintf('ESL SDK: the "%s" setting is required.', $required));
            }
        }

        $update_uri = trim((string) ($headers['update_uri'] ?? ''));
        $store_url  = isset($config['store_url']) ? (string) $config['store_url'] : $update_uri;

        if ('' === $store_url) {
            throw new InvalidArgumentException('ESL SDK: add an "Update URI" header to the plugin file, or pass "store_url".');
        }

        $overrides = array_diff_key($config, array_flip(['vendor', 'public_key', 'store_url']));

        foreach (['name', 'text_domain'] as $key) {
            $value = trim((string) ($headers[$key] ?? ''));
            if ( ! isset($overrides[$key]) && '' !== $value) {
                $overrides[$key] = $value;
            }
        }

        if ( ! \array_key_exists('update_uri', $overrides) && '' !== $update_uri) {
            $overrides['update_uri'] = $update_uri;
        }

        return [$basename, $store_url, (string) $config['vendor'], (string) $config['public_key'], null, $overrides];
    }

    /**
     * Set the vendor namespace for instance_id sharing.
     *
     * When multiple plugins from the same vendor are installed,
     * they should share a single instance_id per WordPress installation.
     *
     * @param string $vendor Vendor identifier (e.g., 'acmeco')
     *
     * @return self
     */
    public function set_vendor(string $vendor): self
    {
        $vendor_key = $this->env->sanitizeKey($vendor);

        if ('' === $vendor_key) {
            throw new InvalidArgumentException('Vendor namespace must remain valid after sanitization.');
        }

        $this->product['vendor'] = $vendor_key;
        $this->instance_id_option = 'esl_' . $vendor_key . '_instance_id';
        $this->instance_id_cache = null;

        return $this;
    }

    /**
     * Get or generate the instance_id for this WordPress installation.
     *
     * The instance_id is a cryptographic identifier that:
     * - Is generated once per WordPress installation
     * - Persists across plugin updates
     * - Is shared across all plugins from the same vendor
     * - Is NOT based on URL or other mutable data
     *
     * @return string 64-character hex string
     */
    public function get_instance_id(): string
    {
        // Return cached value if available
        if (null !== $this->instance_id_cache) {
            return $this->instance_id_cache;
        }

        // Try to load from primary storage
        $instance_id = $this->optionStorage->get($this->instance_id_option);

        if ($this->is_valid_instance_id($instance_id)) {
            $this->instance_id_cache = $instance_id;

            return $instance_id;
        }

        // Try backup storage
        $backup_option = $this->instance_id_option . '_backup';
        $instance_id = $this->optionStorage->get($backup_option);

        if ($this->is_valid_instance_id($instance_id)) {
            // Restore primary from backup
            $this->optionStorage->update($this->instance_id_option, $instance_id, false);
            $this->instance_id_cache = $instance_id;

            return $instance_id;
        }

        // Generate new instance_id
        $instance_id = $this->generate_instance_id();
        $this->store_instance_id($instance_id);

        $this->instance_id_cache = $instance_id;

        return $instance_id;
    }

    /**
     * Regenerate instance_id (use with caution - will create new activation).
     *
     * @return string New instance_id
     */
    public function regenerate_instance_id(): string
    {
        $instance_id = $this->generate_instance_id();
        $this->store_instance_id($instance_id);
        $this->instance_id_cache = $instance_id;

        // Clear caches since activations will be invalid
        $this->clear_cache();
        $this->clear_pingback_transient();

        return $instance_id;
    }

    /**
     * Enable persistent license storage in wp_options.
     *
     * @param string $option_key The option key for storing license data.
     *
     * @return self
     */
    public function with_option_storage(string $option_key): self
    {
        $this->option_key = $option_key;

        // If no license key set yet, try to load from storage
        if (empty($this->product['license_key'])) {
            $stored = $this->get_license_data();
            if ( ! empty($stored['license_key'])) {
                $this->product['license_key'] = $stored['license_key'];
            }
        }

        return $this;
    }

    public function set_option_key(string $option_key): self
    {
        $this->option_key = $option_key;

        return $this;
    }

    /**
     * Derive the hostname WordPress uses for the Update URI filter.
     *
     * An explicit `update_uri` product setting takes precedence because the
     * update API host and the plugin header host may intentionally differ. For
     * backwards compatibility, store_url remains the fallback.
     *
     * @since 0.15.0
     * @since 0.22.1 Supports an explicit update_uri product setting.
     *
     * @return string Hostname used in `update_plugins_{hostname}`.
     */
    public function get_update_hostname(): string
    {
        $update_uri = (string) ($this->product['update_uri'] ?? '');
        $source     = '' !== $update_uri ? $update_uri : $this->store_endpoint;

        return strtolower((string) parse_url($source, PHP_URL_HOST));
    }

    /**
     * Return the normalized store REST endpoint used by this SDK instance.
     *
     * @since 0.22.5
     */
    public function get_store_endpoint(): string
    {
        return $this->store_endpoint;
    }

    /**
     * Return the public update manifest URL used by this SDK instance.
     *
     * @since 0.22.4
     */
    public function get_update_endpoint_url(): string
    {
        return $this->store_endpoint
            . '/' . self::API_NAMESPACE
            . '/updates/' . rawurlencode((string) $this->product['slug']);
    }

    /**
     * Enable WordPress auto-update integration.
     *
     * Hooks into the Update URI filter API (WordPress 5.8+) using the hostname
     * from update_uri when provided, otherwise store_url, and into plugins_api
     * for the "View Details" modal.
     *
     * REQUIREMENT: The plugin's main file header must declare an Update URI
     * whose hostname matches the configured update hostname, e.g.:
     *
     *   Update URI: https://store.example.com/
     *
     * Without this header WordPress will not fire the update hook and no
     * update checks will run. See INTEGRATION.md for details.
     *
     * @param int $cache_ttl Cache duration in seconds (default: 12 hours)
     *
     * @return self
     */
    public function with_auto_updates(int $cache_ttl = 0): self
    {
        if ($this->auto_updates_enabled) {
            return $this;
        }

        $this->auto_updates_enabled = true;

        // Use provided TTL or default (12 hours)
        if ($cache_ttl > 0) {
            $this->cache_ttl = $cache_ttl;
        }

        // Hook into the Update URI filter API (WP 5.8+).
        // WordPress fires update_plugins_{hostname} for plugins whose Update URI
        // header hostname matches — clean, collision-free, no need to inspect
        // every plugin on the site.
        $hostname = $this->get_update_hostname();

        if ('' !== $hostname) {
            $this->hooks->addFilter('update_plugins_' . $hostname, [$this->updater(), 'handle_update_check'], 10, 4);
        }
        $this->hooks->addFilter('plugins_api', [$this->updater(), 'filter_plugins_api'], 10, 3);
        $this->hooks->addFilter('upgrader_pre_download', [$this->updater(), 'handle_package_download'], 10, 4);

        return $this;
    }

    /**
     * Enable admin notices for license status.
     *
     * @param array $config Configuration options:
     *                      - 'expiry_warning_days' (int) Days before expiry to show warning (default: 30)
     *                      - 'screens' (array) Screen IDs to show notices on (empty = all)
     *                      - 'text_domain' (string) Text domain for translations
     *
     * @return self
     */
    public function with_admin_notices(array $config = []): self
    {
        if ($this->admin_notices_enabled) {
            return $this;
        }

        $this->admin_notices_enabled = true;
        $this->notices_config = array_merge($this->notices_config, $config);

        if (isset($config['text_domain'])) {
            $this->text_domain = $config['text_domain'];
        }

        $this->hooks->addAction('admin_notices', [$this, 'display_admin_notices']);

        return $this;
    }

    /**
     * Register the "License" action link on the Plugins screen for this plugin.
     *
     * Called automatically by LicensePage::init() — plugin authors do not need
     * to call this directly. The URL is derived from the product's admin_slug
     * so it always points to the correct hidden license page.
     *
     * @since 0.15.0
     *
     * @return self
     */
    public function register_action_link(): self
    {
        $this->hooks->addFilter(
            'plugin_action_links_' . $this->plugin_basename,
            [$this, 'filter_plugin_action_links']
        );

        return $this;
    }

    /**
     * Set the text domain for translations.
     *
     * @param string $text_domain
     *
     * @return self
     */
    public function set_text_domain(string $text_domain): self
    {
        $this->text_domain = $text_domain;

        return $this;
    }

    /**
     * Initialize pingback endpoint for domain verification.
     *
     * The license server calls this endpoint before it answers each request in
     * DOMAIN_CHECKED_ENDPOINTS, to verify domain ownership. NOT for health checks.
     *
     * @return self
     */
    public function init_pingback(): self
    {
        $this->hooks->addAction('rest_api_init', [$this->endpoints(), 'register_pingback_route']);

        return $this;
    }

    /**
     * Initialize heartbeat endpoint for license server health checks.
     *
     * This endpoint allows the license server to verify that client sites
     * with activated licenses are still reachable and operational.
     *
     * NOTE: This is separate from the pingback endpoint used for domain
     * verification during license and package requests.
     *
     * @param bool $heartbeat_enabled Whether heartbeat endpoint is enabled.
     *
     * @since 0.10.3
     *
     * @return self
     */
    public function init_heartbeat(bool $heartbeat_enabled = true): self
    {
        if ( ! $heartbeat_enabled) {
            return $this;
        }

        $this->hooks->addAction('rest_api_init', [$this->endpoints(), 'register_heartbeat_route']);

        return $this;
    }

    // =========================================================================
    // Phase 1: New public helpers — error resolution, messages, display
    // =========================================================================

    /**
     * Convert an API error into a user-friendly message.
     *
     * Resolution order:
     *   1. ESL v0.6.0 error code map (preferred — precise).
     *   2. Legacy substring map (pre-v0.6.0 server fallback).
     *   3. Raw error string unchanged (last resort).
     *
     * Previously a private method on LicensePage. Moved here so the SDK
     * owns the vocabulary it issues and any UI layer can call it without
     * reimplementing the maps.
     *
     * @since 0.15.0
     *
     * @param string      $error Raw API error string.
     * @param null|string $code  ESL v0.6.0 error code (optional).
     *
     * @return string Translated user-friendly message.
     */
    public function get_user_friendly_error(string $error, ?string $code = null): string
    {
        // 1. Code-based lookup (preferred).
        if (null !== $code && isset(self::ERROR_CODE_MAP[$code])) {
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
            return __(self::ERROR_CODE_MAP[$code], 'easy-software-license');
        }

        // 2. Legacy substring lookup.
        foreach (self::ERROR_STRING_MAP as $substring => $message) {
            if (false !== stripos($error, $substring)) {
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                return __($message, 'easy-software-license');
            }
        }

        // 3. Pass-through.
        return $error;
    }

    /**
     * Build the user-facing success message after a successful activation.
     *
     * Includes seat usage when the server returned it so the admin can see
     * how many of their allowed sites are now in use.
     *
     * Previously built inside LicensePage::build_activation_success_message().
     * Moved here so any UI can call it without reimplementing seat arithmetic.
     *
     * @since 0.15.0
     *
     * @return string Translated message.
     */
    public function get_activation_result_message(): string
    {
        $message = __('License activated successfully!', 'easy-software-license');

        $available    = $this->get_available_seats();
        $license_data = $this->get_license_data();

        if (null !== $available && isset($license_data['seat_limit'])) {
            $seats_used = $license_data['seats_used'] ?? 0;
            $seat_limit = $license_data['seat_limit'];

            $message .= ' ' . sprintf(
                // translators: %1$d: sites used, %2$d: total allowed
                __('(%1$d of %2$d site activations used)', 'easy-software-license'),
                (int) $seats_used,
                (int) $seat_limit
            );
        }

        return $message;
    }

    /**
     * Build the user-facing success message after a successful deactivation.
     *
     * Appends remaining-seat info when the server returns it so the admin
     * can confirm the seat was freed correctly.
     *
     * Previously built inside LicensePage::build_deactivation_success_message().
     * Moved here so any UI can call it without reimplementing seat arithmetic.
     *
     * @since 0.15.0
     *
     * @param array $response SDK response array from deactivate().
     *
     * @return string Translated message.
     */
    public function get_deactivation_result_message(array $response): string
    {
        $message       = __('License deactivated successfully.', 'easy-software-license');
        $response_data = $response['data']['data'] ?? $response['data'] ?? [];

        if (isset($response_data['seats_used'], $response_data['seat_limit'])) {
            $message .= ' ' . sprintf(
                // translators: %1$d: sites used, %2$d: total allowed
                __('(%1$d of %2$d activations now in use)', 'easy-software-license'),
                (int) $response_data['seats_used'],
                (int) $response_data['seat_limit']
            );
        }

        return $message;
    }

    /**
     * Return the human-readable label for a given license status slug.
     *
     * Previously a protected method on LicensePage. Moved here because status
     * slugs are issued by the SDK and the label map belongs next to them.
     * Any UI can call this without subclassing LicensePage.
     *
     * @since 0.15.0
     *
     * @param string $status License status slug (e.g., 'active', 'expired').
     *
     * @return string Translated label, falling back to ucfirst($status).
     */
    public function get_status_label(string $status): string
    {
        $labels = [
            'active'      => __('Active', 'easy-software-license'),
            'inactive'    => __('Inactive', 'easy-software-license'),
            'expired'     => __('Expired', 'easy-software-license'),
            'suspended'   => __('Suspended', 'easy-software-license'),
            'revoked'     => __('Revoked', 'easy-software-license'),
            'cancelled'   => __('Cancelled', 'easy-software-license'),
            'deactivated' => __('Deactivated', 'easy-software-license'),
            'unlicensed'  => __('Unlicensed', 'easy-software-license'),
        ];

        return $labels[$status] ?? ucfirst($status);
    }

    /**
     * Mask a license key for safe display.
     *
     * Shows first and last segments, masks middle segments with bullet characters.
     * Example: A1B2-XXXX-XXXX-G7H8 → A1B2-••••-••••-G7H8
     *
     * Previously a protected method on LicensePage. Moved here so any UI
     * can mask a key without extending the page class.
     *
     * @since 0.15.0
     *
     * @param string $key The license key.
     *
     * @return string Masked license key.
     */
    public function mask_license_key(string $key): string
    {
        $parts = explode('-', $key);

        if (4 !== \count($parts)) {
            // Not in expected format — mask the middle portion.
            return substr($key, 0, 4)
                . str_repeat('•', max(0, \strlen($key) - 8))
                . substr($key, -4);
        }

        return $parts[0] . '-••••-••••-' . $parts[3];
    }

    /**
     * Calculate expiry display data from a Unix timestamp.
     *
     * Returns an array of pre-computed values for rendering an expiry row:
     * days remaining, a progress percentage, and CSS modifier class names.
     * The returned shape is intentionally UI-framework-agnostic (plain strings
     * and integers) so it can drive HTML, JSON, or any other renderer.
     *
     * Previously LicensePage::build_expiry_info(). Moved here so the
     * arithmetic can be unit-tested independently of WordPress rendering and
     * so alternative UIs can consume it without subclassing LicensePage.
     *
     * Return shape:
     *   - days_left  (int)    Days until expiry; negative = already expired.
     *   - progress   (int)    0–100 percentage of license lifetime remaining.
     *   - meta_class (string) CSS modifier for the days-remaining text.
     *   - bar_class  (string) CSS modifier for the progress bar fill.
     *
     * @since 0.15.0
     *
     * @param int   $expires      Unix timestamp of the expiry date.
     * @param array $license_data Full license data (uses 'activated_at' for total span).
     *
     * @return array{days_left: int, progress: int, meta_class: string, bar_class: string}
     */
    public function get_expiry_info(int $expires, array $license_data): array
    {
        $day_in_seconds = \defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400;
        $days_left      = (int) floor(($expires - $this->env->now()) / $day_in_seconds);
        $total_days     = ! empty($license_data['activated_at'])
            ? (int) floor(($expires - strtotime($license_data['activated_at'])) / $day_in_seconds)
            : 365;
        $progress   = $total_days > 0 ? min(100, max(0, ($days_left / $total_days) * 100)) : 0;

        $meta_class = '';
        $bar_class  = '';

        if ($days_left <= 0) {
            $meta_class = 'esl-expiry-meta--danger';
            $bar_class  = 'esl-expiry-progress-bar--danger';
        } elseif ($days_left <= 30) {
            $meta_class = 'esl-expiry-meta--warning';
            $bar_class  = 'esl-expiry-progress-bar--warning';
        }

        return [
            'days_left'  => $days_left,
            'progress'   => (int) $progress,
            'meta_class' => $meta_class,
            'bar_class'  => $bar_class,
        ];
    }

    // =========================================================================
    // Core API methods (unchanged from pre-refactor)
    // =========================================================================

    /**
     * Activate the license on the remote server.
     *
     * @param string $license_key The license key to activate.
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function activate(string $license_key): array
    {
        // Set the license key before validation and payload building
        $this->product['license_key'] = $license_key;

        $valid = $this->requires_license('activate');
        if (true !== $valid) {
            return $valid;
        }

        $response = $this->post('/license/activate', $this->build_payload());
        $response = $this->verify_signed_license_response($response);

        // If using option storage and activation succeeded, save the data
        if ($response['success'] && null !== $this->option_key) {
            $response_data = $this->extract_response_data($response);

            $this->save_license_data([
                'license_key'      => $license_key,
                'status'           => $response_data['license_status'] ?? 'active',
                'expires_at'       => $response_data['expires_at'] ?? '',
                'seat_limit'       => $response_data['seat_limit'] ?? null,
                'seats_used'       => $response_data['seats_used'] ?? null,
                'is_activated'     => true === ($response_data['is_activated'] ?? null),
                'activated_at'     => $this->env->currentTime('mysql'),
                // heartbeat_secret is a server-issued token used to authenticate
                // outbound heartbeat requests. Stored separately from license_key
                // so the server never needs to keep raw license keys for signing.
                'heartbeat_secret' => $response_data['heartbeat_secret'] ?? '',
                // signed_token is verified before this response is accepted and
                // is verified again whenever stored license state is used.
                'signed_token'     => $response_data['signed_token'],
            ]);
            $this->clear_cache();
        }

        return $response;
    }

    /**
     * Deactivate the license on the remote server.
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function deactivate(): array
    {
        $valid = $this->requires_license('deactivate');
        if (true !== $valid) {
            return $valid;
        }

        $response = $this->post('/license/deactivate', $this->build_payload());

        if ($response['success'] && null !== $this->option_key) {
            // Update stored data with new seat counts before clearing
            $response_data = $this->extract_response_data($response);

            // If we have seat info, we could keep the license data but mark as deactivated
            // For now, we clear it entirely as before
            $this->delete_license_data();
            $this->clear_cache();
        }

        return $response;
    }

    /**
     * Check the current license status.
     *
     * When the verified response says this site is not activated (for example
     * it was removed in the store's customer portal), stored license data is
     * cleared so the site becomes unlicensed. Any unsuccessful or unverified
     * response leaves stored data unchanged.
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function status(): array
    {
        $valid = $this->requires_license('status');
        if (true !== $valid) {
            return $valid;
        }

        $response = $this->post('/license/check', $this->build_payload());
        $response = $this->verify_signed_license_response($response);

        // Update stored license data with fresh status
        if ($response['success'] && null !== $this->option_key) {
            $response_data = $this->extract_response_data($response);

            if (true !== ($response_data['is_activated'] ?? null)) {
                $this->delete_license_data();
                $this->clear_cache();
                $this->set_license_key('');

                return $response;
            }

            $current = $this->get_license_data();

            $this->save_license_data([
                'license_key'     => $current['license_key'],
                'status'          => $response_data['license_status'] ?? $current['status'],
                'expires_at'      => $response_data['expires_at'] ?? $current['expires_at'],
                'seat_limit'      => $response_data['seat_limit'] ?? $current['seat_limit'],
                'seats_used'      => $response_data['seats_used'] ?? $current['seats_used'],
                'seats_available' => $response_data['seats_available'] ?? null,
                'is_activated'    => true,
                'can_update'      => $response_data['can_update'] ?? $current['can_update'] ?? true,
                'can_download'    => $response_data['can_download'] ?? $current['can_download'] ?? true,
                'signed_token'    => $response_data['signed_token'],
            ]);
        }

        return $response;
    }

    /**
     * Health check ping - validates license is still active.
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function ping(): array
    {
        return $this->status();
    }

    /**
     * Refresh stored license state from the server.
     *
     * Called during WordPress update checks. Failures leave stored data as it
     * was; a verified "not activated" response clears it through status().
     */
    public function refresh_license_status(): void
    {
        if (null === $this->option_key) {
            return;
        }

        $license_key = (string) ($this->product['license_key'] ?? '');

        if ('' === $license_key) {
            return;
        }

        // post() stores the pingback credential for the domain check.
        $this->status();
    }

    /**
     * Ask the store to authorize this site's download of the package with
     * this checksum: the request WordPress makes through
     * LicenseUpdater::handle_package_download() when it installs an update,
     * including the store's domain check of this site (post() answers it).
     *
     * Success leaves a single-use download token on the store that expires
     * unused after 15 minutes.
     *
     * @return array Normalized response; on success its data names the package URL, version, checksum and size.
     */
    public function authorize_package(string $checksum): array
    {
        $license_key = (string) ($this->product['license_key'] ?? '');

        if ('' === $license_key) {
            return ['success' => false, 'error' => 'A valid license is required to install this update.', 'code' => 'license_required', 'data' => []];
        }

        return $this->post('/package/authorize', [
            'license_key'       => $license_key,
            'product_slug'      => (string) $this->product['slug'],
            'instance_id'       => $this->get_instance_id(),
            'site_url'          => $this->env->homeUrl(),
            'expected_checksum' => $checksum,
        ]);
    }



    /**
     * Get stored license data from wp_options.
     *
     * @return array License data array
     */
    public function get_license_data(): array
    {
        $defaults = [
            'license_key'      => '',
            'status'           => '',
            'expires_at'       => '',
            'activated_at'     => '',
            'seat_limit'       => null,
            'seats_used'       => null,
            'seats_available'  => null,
            'is_activated'     => null,
            'can_update'       => true,
            'can_download'     => true,
            'heartbeat_secret' => '',
            'signed_token'     => '',
        ];

        if (null === $this->option_key) {
            return $defaults;
        }

        $data = $this->optionStorage->get($this->option_key, []);

        if ( ! \is_array($data) || empty($data)) {
            return $defaults;
        }

        return array_merge($defaults, $data);
    }

    /**
     * Save license data to wp_options.
     *
     * @param array $data License data to save
     *
     * @return bool Success
     */
    public function save_license_data(array $data): bool
    {
        if (null === $this->option_key) {
            return false;
        }

        $existing = $this->get_license_data();
        $merged = array_merge($existing, $data);

        return $this->optionStorage->update($this->option_key, $merged);
    }

    /**
     * Clear stored license data.
     *
     * @return bool Success
     */
    public function delete_license_data(): bool
    {
        if (null === $this->option_key) {
            return false;
        }

        return $this->optionStorage->delete($this->option_key);
    }

    /**
     * Set the license key (updates both runtime and storage).
     *
     * @param string $license_key
     *
     * @return self
     */
    public function set_license_key(string $license_key): self
    {
        $this->product['license_key'] = $license_key;

        return $this;
    }

    /**
     * Clear the update cache.
     *
     * @return bool Success
     */
    public function clear_cache(): bool
    {
        return $this->transientStorage->delete($this->cache_transient_key);
    }

    /**
     * Check if license is active, activated on this site, and not expired.
     *
     * Verifies the server-issued signed_token stored alongside the license data.
     * A missing signature or tampered wp_options record fails closed.
     *
     * @return bool
     */
    public function is_license_valid(): bool
    {
        $data = $this->get_license_data();

        if (empty($data['license_key'])) {
            return false;
        }

        if ('active' !== $data['status']) {
            return false;
        }

        if (true !== $data['is_activated']) {
            return false;
        }

        // Check expiration
        if ( ! empty($data['expires_at'])) {
            $expires = strtotime($data['expires_at']);
            if (false !== $expires && $expires < $this->env->now()) {
                return false;
            }
        }

        $verify_data = array_merge($data, [
            'instance_id'  => $this->get_instance_id(),
            'product_slug' => $this->product['slug'],
        ]);

        return LicenseVerifier::verify(
            $verify_data,
            $this->product['public_key']
        );
    }

    /**
     * Check if this site is activated.
     *
     * @return null|bool True if activated, false if not, null if unknown
     */
    public function is_activated(): ?bool
    {
        $data = $this->get_license_data();

        return $data['is_activated'];
    }

    /**
     * Get remaining available seats.
     *
     * @return null|int Number of available seats, or null if unlimited/unknown
     */
    public function get_available_seats(): ?int
    {
        $data = $this->get_license_data();

        if (isset($data['seats_available'])) {
            return (int) $data['seats_available'];
        }

        if (isset($data['seat_limit'], $data['seats_used'])) {
            if ($data['seat_limit'] <= 0) {
                return null; // Unlimited
            }

            return max(0, $data['seat_limit'] - $data['seats_used']);
        }

        return null;
    }

    /**
     * Check if license can still activate more sites.
     *
     * @return bool
     */
    public function can_activate_more(): bool
    {
        $available = $this->get_available_seats();

        // Null means unlimited
        if (null === $available) {
            return true;
        }

        return $available > 0;
    }




    /**
     * Display admin notices based on license status.
     */
    public function display_admin_notices(): void
    {
        // Screen filtering
        if ( ! empty($this->notices_config['screens'])) {
            $screenId = $this->env->getCurrentScreenId();
            if (null === $screenId || ! \in_array($screenId, $this->notices_config['screens'], true)) {
                return;
            }
        }

        $license_data = $this->get_license_data();

        // No license entered
        if (empty($license_data['license_key'])) {
            $message = sprintf(
                // translators: 1: Plugin name, 2: URL to license settings page
                __('%1$s requires a license key for updates. <a href="%2$s">Enter your license key</a>.', $this->text_domain),
                $this->env->escHtml($this->product['name'] ?: $this->product['slug']),
                $this->env->escUrl(admin_url('admin.php?page=' . $this->product['admin_slug']))
            );

            $this->render_notice('warning', $message, false);

            return;
        }

        // Check for expiration warning
        if ( ! empty($license_data['expires_at'])) {
            $expires = strtotime($license_data['expires_at']);

            if (false !== $expires) {
                // Calculate days until expiry (86400 = DAY_IN_SECONDS)
                $day_in_seconds = \defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400;
                $days_until_expiry = (int) floor(($expires - $this->env->now()) / $day_in_seconds);
                $warning_days = $this->notices_config['expiry_warning_days'];

                if ($days_until_expiry <= $warning_days && $days_until_expiry > 0) {
                    $message = sprintf(
                        // translators: 1: Plugin name, 2: Number of days until expiration
                        __('Your %1$s license will expire in %2$d days. Renew to continue receiving updates.', $this->text_domain),
                        $this->env->escHtml($this->product['name'] ?: $this->product['slug']),
                        $days_until_expiry
                    );

                    $this->render_notice('warning', $message, true);
                } elseif ($days_until_expiry <= 0) {
                    $message = sprintf(
                        // translators: %s: Plugin name
                        __('Your %s license has expired. Renew to continue receiving updates and support.', $this->text_domain),
                        $this->env->escHtml($this->product['name'] ?: $this->product['slug'])
                    );

                    $this->render_notice('error', $message, true);
                }
            }
        }

        // Seat limit warning
        $available = $this->get_available_seats();
        if (null !== $available && $available <= 0) {
            $seat_limit = $license_data['seat_limit'] ?? 0;
            $message = sprintf(
                // translators: 1: Plugin name, 2: seat limit
                __('Your %1$s license has reached its activation limit (%2$d sites). Deactivate unused sites or upgrade your license.', $this->text_domain),
                $this->env->escHtml($this->product['name'] ?: $this->product['slug']),
                $seat_limit
            );

            $this->render_notice('info', $message, true);
        }
    }

    /**
     * Add a "License" action link under the plugin name on the Plugins screen.
     *
     * Called automatically — plugin authors do not register this manually.
     * LicensePage::init() calls $sdk->register_action_link() which hooks this
     * method. The URL is derived from the product's admin_slug so it always
     * points to the hidden license page regardless of where it's registered.
     *
     * @param array $links Existing plugin action links.
     *
     * @return array Modified links with "License" prepended.
     */
    public function filter_plugin_action_links(array $links): array
    {
        $url = admin_url('admin.php?page=' . $this->product['admin_slug']);

        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            $this->env->escUrl($url),
            $this->env->escHtml(__('License', $this->text_domain))
        );

        array_unshift($links, $settings_link);

        return $links;
    }







    /**
     * Store credentials in transient for pingback verification.
     *
     * Stores the product slug, which the store's ping body names.
     *
     * @param string $license_key License key to store
     * @param int    $expiration  Expiration in seconds (default: 4 hours)
     *
     * @return array Normalized response
     */
    public function set_pingback_transient(string $license_key, int $expiration = 0): array
    {
        // Default: 4 hours (14400 seconds)
        if ($expiration <= 0) {
            $expiration = \defined('HOUR_IN_SECONDS') ? 4 * HOUR_IN_SECONDS : 14400;
        }

        if (empty($license_key)) {
            return [
                'success' => false,
                'error'   => 'Cannot store pingback credentials: license_key is missing',
                'data'    => [],
            ];
        }

        // Always clean up old transient.
        $this->transientStorage->delete($this->transient);

        $result = $this->transientStorage->set(
            $this->transient,
            [
                'license_key'  => $license_key,
                'product_slug' => (string) $this->product['slug'],
                'instance_id'  => $this->get_instance_id(),
            ],
            $expiration
        );

        return [
            'success' => $result,
            'error'   => $result ? null : 'Failed to store transient',
            'data'    => ['expiration' => $expiration],
        ];
    }

    /**
     * Get stored pingback credentials.
     *
     * @return array|false
     */
    public function get_pingback_transient()
    {
        return $this->transientStorage->get($this->transient);
    }

    /**
     * Clear the pingback transient.
     *
     * @return bool
     */
    public function clear_pingback_transient(): bool
    {
        return $this->transientStorage->delete($this->transient);
    }

    /**
     * Get license key from transient storage.
     *
     * @return null|string
     */
    public function get_temp_key(): ?string
    {
        $stored = $this->get_pingback_transient();

        return $stored['license_key'] ?? null;
    }

    public function get_product(): array
    {
        return $this->product;
    }

    public function get_license_key(): ?string
    {
        return $this->product['license_key'];
    }

    /**
     * Get the unique route identifier for this product.
     *
     * @return string
     */
    public function get_route_id(): string
    {
        return $this->route_id;
    }

    /** This site's domain-check address, as the store calls it. */
    public function get_ping_url(): string
    {
        return rtrim($this->env->homeUrl(), '/') . '/wp-json/esl-client/v1/ping/' . $this->route_id;
    }

    /**
     * The route id of a product's callbacks: md5('esl-route|' . slug).
     * Must equal the store's LicenseServer\PingbackHelper::buildRouteId().
     */
    public static function route_id_for(string $product_slug): string
    {
        return md5(self::ROUTE_PREFIX . $product_slug);
    }

    /**
     * Check the store for an update. Delegates to LicenseUpdater.
     */
    public function check_update(bool $use_cache = true): array
    {
        return $this->updater()->check_update($use_cache);
    }

    /**
     * The (cached) update response. Delegates to LicenseUpdater.
     */
    public function get_update(): array
    {
        return $this->updater()->get_update();
    }

    /**
     * Plugin basename this SDK instance was registered for.
     */
    public function get_plugin_basename(): string
    {
        return $this->plugin_basename;
    }

    /**
     * Update handler for this plugin.
     *
     * @internal
     */
    public function updater(): LicenseUpdater
    {
        return $this->updater ??= new LicenseUpdater($this, $this->httpClient, $this->env);
    }

    /**
     * Ping and heartbeat route handler for this plugin.
     *
     * @internal
     */
    public function endpoints(): LicenseEndpoints
    {
        return $this->endpoints ??= new LicenseEndpoints($this, $this->transientStorage, $this->env, $this->hooks);
    }

    /**
     * Check if SDK is ready to make API calls.
     *
     * @return bool
     */
    public function is_ready(): bool
    {
        return empty($this->get_missing_requirements());
    }

    /**
     * Get list of missing required configuration.
     *
     * @return array List of missing requirement keys
     */
    public function get_missing_requirements(): array
    {
        if (empty($this->product['license_key'])) {
            return ['license_key'];
        }

        return [];
    }

    public function is_update_ready(): bool
    {
        return true;
    }

    /**
     * Get the last error code from a failed response.
     *
     * @param array $response Response from an API call
     *
     * @return null|string Error code or null
     */
    public function get_error_code(array $response): ?string
    {
        return $response['code'] ?? null;
    }

    /**
     * Check if an error is due to seat limit.
     *
     * @param array $response Response from an API call
     *
     * @return bool
     */
    public function is_seat_limit_error(array $response): bool
    {
        return 'seat_limit_reached' === ($response['code'] ?? null);
    }

    /**
     * Check if an error is due to license expiration.
     *
     * @param array $response Response from an API call
     *
     * @return bool
     */
    public function is_expired_error(array $response): bool
    {
        return 'license_expired' === ($response['code'] ?? null);
    }

    /**
     * Check if an error is due to activation requirement.
     *
     * @param array $response Response from an API call
     *
     * @return bool
     */
    public function is_activation_required_error(array $response): bool
    {
        return 'activation_required' === ($response['code'] ?? null);
    }

    // =========================================================================
    // Protected helpers (unchanged)
    // =========================================================================

    /**
     * @param string $vendor       Vendor identifier
     * @param string $product_slug Product slug
     *
     * @return string
     */
    protected function get_admin_page_slug(string $vendor, string $product_slug): string
    {
        return 'wpdistro-' . $vendor . '-' . $product_slug;
    }

    /**
     * Generate a new cryptographic instance_id.
     *
     * @return string 64-character hex string
     */
    protected function generate_instance_id(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Store instance_id in both primary and backup locations.
     *
     * @param string $instance_id
     */
    protected function store_instance_id(string $instance_id): void
    {
        $this->optionStorage->update($this->instance_id_option, $instance_id, false);
        $this->optionStorage->update($this->instance_id_option . '_backup', $instance_id, false);
    }

    /**
     * Validate instance_id format.
     *
     * @param mixed $value
     *
     * @return bool
     */
    protected function is_valid_instance_id($value): bool
    {
        return \is_string($value)
            && 64 === \strlen($value)
            && ctype_xdigit($value);
    }

    /**
     * Get cached update response.
     *
     * @return null|array Cached response or null
     */
    public function get_cached_update(): ?array
    {
        $cached = $this->transientStorage->get($this->cache_transient_key);

        if (false === $cached) {
            return null;
        }

        // Return error cache as null to trigger fresh request
        if (isset($cached['error']) && true === $cached['error']) {
            return null;
        }

        return $cached;
    }

    /**
     * Set cached update response.
     *
     * @param array $response Response to cache
     *
     * @return bool Success
     */
    public function set_cached_update(array $response): bool
    {
        return $this->transientStorage->set($this->cache_transient_key, $response, $this->cache_ttl);
    }

    /**
     * Render an admin notice.
     *
     * @param string $type        Notice type: 'success', 'warning', 'error', 'info'
     * @param string $message     Notice message (may contain HTML)
     * @param bool   $dismissible Whether the notice is dismissible
     */
    protected function render_notice(string $type, string $message, bool $dismissible = true): void
    {
        $class = 'notice notice-' . $this->env->escAttr($type);

        if ($dismissible) {
            $class .= ' is-dismissible';
        }

        printf(
            '<div class="%1$s"><p>%2$s</p></div>',
            $this->env->escAttr($class),
            $this->env->wpKsesPost($message)
        );
    }

    /**
     * Validate that required fields are present for API calls.
     *
     * @param string $action The action being attempted (for error message)
     *
     * @return array|true Returns true if valid, or normalized error array
     */
    protected function requires_license(string $action)
    {
        $missing = $this->get_missing_requirements();

        if ( ! empty($missing)) {
            return [
                'success' => false,
                'error'   => sprintf(
                    'Missing required configuration for "%s": %s',
                    $action,
                    implode(', ', $missing)
                ),
                'code'    => 'missing_configuration',
                'data'    => ['missing' => $missing],
            ];
        }

        return true;
    }

    /**
     * Build the standard payload sent to the license server.
     *
     * @return array
     */
    protected function build_payload(): array
    {
        return [
            // Required fields
            'license_key'  => $this->product['license_key'],
            'instance_id'  => $this->get_instance_id(),
            'product_slug' => $this->product['slug'],
            'site_url'     => $this->env->homeUrl(),
        ];
    }

    /**
     * Extract data from response, handling both old and new formats.
     *
     * @param array $response Normalized response from post()
     *
     * @return array Extracted data
     */
    public function extract_response_data(array $response): array
    {
        if (isset($response['data']['data']) && \is_array($response['data']['data'])) {
            return $response['data']['data'];
        }

        if (isset($response['data']) && \is_array($response['data'])) {
            return $response['data'];
        }

        return [];
    }

    /**
     * Determine whether a URL points to a local/development host.
     *
     * @param string $url
     *
     * @return bool
     */
    public function is_local_url(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        if ('' === $host) {
            return false;
        }

        $host = strtolower(explode(':', $host)[0]);

        $local_patterns = [
            'localhost',
            '127.0.0.1',
            '::1',
        ];

        if (\in_array($host, $local_patterns, true)) {
            return true;
        }

        $local_tlds = ['.local', '.test', '.localhost', '.invalid'];

        foreach ($local_tlds as $tld) {
            if (substr($host, -\strlen($tld)) === $tld) {
                return true;
            }
        }

        return false;
    }

    public function get(string $endpoint): array
    {
        $url = $this->store_endpoint . '/' . self::API_NAMESPACE . $endpoint;

        if (0 !== strpos($url, 'https://') && ! $this->is_local_url($url)) {
            return [
                'success' => false,
                'error'   => 'store_url must use HTTPS',
                'code'    => 'insecure_store_url',
                'data'    => [],
            ];
        }

        $response = $this->httpClient->get($url, [
            'timeout' => 15,
            'headers' => ['Accept' => 'application/json'],
        ]);

        if ($response['is_error']) {
            return [
                'success' => false,
                'error'   => $response['error_message'],
                'code'    => 'http_error',
                'data'    => [],
            ];
        }

        $http_code = (int) ($response['code'] ?? 0);
        $body = (string) ($response['body'] ?? '');
        $json = json_decode($body, true);

        if ( ! \is_array($json)) {
            return [
                'success' => false,
                'error'   => $this->describe_invalid_json_response($body, $http_code),
                'code'    => 'invalid_json_response',
                'data'    => [
                    'http_code' => $http_code,
                    'endpoint'  => $url,
                ],
            ];
        }

        if ($http_code < 200 || $http_code >= 300) {
            return [
                'success' => false,
                'error'   => (string) ($json['message'] ?? 'The server returned an unsuccessful HTTP response.'),
                'code'    => (string) ($json['code'] ?? 'http_response_error'),
                'data'    => $json,
            ];
        }

        return [
            'success' => true,
            'error'   => null,
            'code'    => null,
            'data'    => $json,
        ];
    }

    /**
     * POST request to the license server with normalized response handling.
     *
     * UPDATED for ESL v0.9.0:
     * - Only handles ESL v0.9.0 response format: { ok: bool, code: string, message: string, data: {} }
     * - Properly catches WordPress REST API errors (rest_no_route, rest_forbidden, etc.)
     * - Removed legacy response format handler (was causing false positives)
     * - Fail-safe: unknown response formats return failure, never assume success
     *
     * @param string $endpoint API endpoint (e.g., '/license/activate')
     * @param array  $data     Payload to send
     *
     * @return array Normalized response with 'success', 'error', 'code', 'data'
     */
    public function post(string $endpoint, array $data): array
    {
        $url = $this->store_endpoint . '/' . self::API_NAMESPACE . $endpoint;

        if (
            0 !== strpos($url, 'https://')
            && ! $this->is_local_url($url)
        ) {
            return [
                'success' => false,
                'error'   => 'store_url must use HTTPS to protect license credentials in transit',
                'code'    => 'insecure_store_url',
                'data'    => [],
            ];
        }

        // The store calls this site's ping route before it answers these
        // (domain verification mode). The route answers only while the
        // credential is stored, so it is stored for this request alone and
        // cleared right after, whatever the outcome. Every caller gets this,
        // so none can forget it.
        $domain_checked = \in_array($endpoint, self::DOMAIN_CHECKED_ENDPOINTS, true);

        if ($domain_checked) {
            $stored = $this->set_pingback_transient((string) ($data['license_key'] ?? ''), self::PINGBACK_TTL);

            if (empty($stored['success'])) {
                return [
                    'success' => false,
                    'error'   => 'Could not prepare license verification. Please try again.',
                    'code'    => 'verification_unavailable',
                    'data'    => [],
                ];
            }
        }

        try {
            $response = $this->httpClient->post($url, [
                'timeout' => 15,
                'headers' => [
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode($data),
            ]);
        } finally {
            if ($domain_checked) {
                $this->clear_pingback_transient();
            }
        }

        if ($response['is_error']) {
            return [
                'success' => false,
                'error'   => $response['error_message'],
                'code'    => 'http_error',
                'data'    => [],
            ];
        }

        $http_code = (int) ($response['code'] ?? 0);
        $body = (string) ($response['body'] ?? '');
        $json = json_decode($body, true);

        if ( ! \is_array($json)) {
            return [
                'success' => false,
                'error'   => $this->describe_invalid_json_response($body, $http_code),
                'code'    => 'invalid_json_response',
                'data'    => [
                    'http_code' => $http_code,
                    'endpoint'  => $url,
                ],
            ];
        }

        if ($http_code < 200 || $http_code >= 300) {
            return [
                'success' => false,
                'error'   => (string) ($json['message'] ?? 'The server returned an unsuccessful HTTP response.'),
                'code'    => (string) ($json['code'] ?? 'http_response_error'),
                'data'    => $json,
            ];
        }

        // ESL v0.6.0+ format: { ok: bool, code: string, message: string, data: {} }
        if (\array_key_exists('ok', $json)) {
            return [
                'success' => (bool) $json['ok'],
                'error'   => $json['ok'] ? null : ($json['message'] ?? $json['code'] ?? 'Unknown error'),
                'code'    => $json['code'] ?? null,
                'data'    => $json,
            ];
        }

        // WordPress REST API error format
        if (isset($json['code'], $json['message'])) {
            return [
                'success' => false,
                'error'   => $json['message'],
                'code'    => $json['code'],
                'data'    => $json,
            ];
        }

        return [
            'success' => false,
            'error'   => 'Unexpected response format from server',
            'code'    => 'unknown_response',
            'data'    => $json,
        ];
    }

    /**
     * Reject incomplete SDK configuration before it is used to derive any
     * endpoint, cache key, route identifier, or option name.
     *
     * @param array<string,mixed> $product
     */
    private function assert_required_configuration(string $plugin_basename, array $product): void
    {
        $basename_is_valid = '' !== trim($plugin_basename)
            && 1 !== preg_match('/[\x00-\x1F\x7F]/', $plugin_basename);

        if ( ! $basename_is_valid) {
            throw new InvalidArgumentException('A non-empty plugin basename is required.');
        }

        if (\array_key_exists('id', $product)) {
            throw new InvalidArgumentException('ESL products are identified by their slug: remove the id setting.');
        }

        $slug = $product['slug'] ?? null;

        if ( ! \is_string($slug)
            || 1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)
            || \strlen($slug) > 64
        ) {
            throw new InvalidArgumentException('A valid ESL product slug is required.');
        }

        $store_url = $product['store_url'] ?? null;

        if ( ! \is_string($store_url) || '' === trim($store_url)) {
            throw new InvalidArgumentException('A non-empty store_url is required.');
        }

        $scheme = strtolower((string) parse_url($store_url, PHP_URL_SCHEME));
        $host   = (string) parse_url($store_url, PHP_URL_HOST);

        if ( ! \in_array($scheme, ['http', 'https'], true) || '' === $host) {
            throw new InvalidArgumentException('store_url must be an absolute HTTP or HTTPS URL.');
        }

        $public_key = $product['public_key'] ?? null;

        if ( ! \is_string($public_key) || '' === trim($public_key)) {
            throw new InvalidArgumentException(
                'A non-empty RSA public_key is required to verify signed license responses.'
            );
        }

        $rest_prefix = $product['rest_prefix'] ?? null;

        if ( ! \is_string($rest_prefix)
            || '' === trim($rest_prefix, '/')
            || 1 === preg_match('/[\x00-\x1F\x7F]/', $rest_prefix)
        ) {
            throw new InvalidArgumentException('A valid REST prefix is required.');
        }

        $vendor = $product['vendor'] ?? null;

        if ( ! \is_string($vendor) || '' === trim($vendor)) {
            throw new InvalidArgumentException('A non-empty vendor namespace is required.');
        }
    }

    /**
     * Verify a successful activation or status response before it is accepted.
     *
     * @param array $response Normalized response from post().
     *
     * @return array The original response, or a normalized signature failure.
     */
    private function verify_signed_license_response(array $response): array
    {
        if ( ! ($response['success'] ?? false)) {
            return $response;
        }

        $data = $this->extract_response_data($response);
        $instance_id = (string) ($data['instance_id'] ?? '');
        $product_slug = (string) ($data['product_slug'] ?? '');

        $license_data = [
            'status'       => (string) ($data['license_status'] ?? ''),
            'expires_at'   => (string) ($data['expires_at'] ?? ''),
            'instance_id'  => $instance_id,
            'product_slug' => $product_slug,
            'is_activated' => $data['is_activated'] ?? null,
            'signed_token' => $data['signed_token'] ?? '',
        ];

        if (
            '' === $license_data['status']
            || $instance_id !== $this->get_instance_id()
            || $product_slug !== (string) $this->product['slug']
            || ! LicenseVerifier::verify($license_data, $this->product['public_key'])
        ) {
            return [
                'success' => false,
                'error'   => 'The license server returned an invalid signed response.',
                'code'    => 'invalid_signature',
                'data'    => [],
            ];
        }

        return $response;
    }

    /**
     * Build the store REST endpoint without duplicate path separators.
     *
     * @since 0.22.4
     */
    private function build_store_endpoint(string $store_url, string $rest_prefix): string
    {
        $store_url = rtrim(trim($store_url), '/');
        $rest_prefix = trim($rest_prefix, '/');

        if ('' === $store_url || '' === $rest_prefix) {
            return $store_url;
        }

        return $store_url . '/' . $rest_prefix;
    }



    /**
     * Describe a non-JSON API response without retaining its body.
     *
     * @since 0.22.4
     */
    private function describe_invalid_json_response(string $body, int $http_code): string
    {
        $normalized_body = strtolower($body);

        if (
            false !== strpos($normalized_body, 'wp-login.php')
            || false !== strpos($normalized_body, 'name="loginform"')
            || false !== strpos($normalized_body, 'id="loginform"')
            || false !== strpos($normalized_body, '<title>log in')
        ) {
            return 'The update endpoint returned the WordPress login page instead of JSON.';
        }

        if (false !== strpos($normalized_body, '<html')) {
            return 'The update endpoint returned HTML instead of JSON.';
        }

        if ($http_code < 200 || $http_code >= 300) {
            return sprintf('The update endpoint returned HTTP %d with a non-JSON body.', $http_code);
        }

        return 'The update endpoint returned invalid JSON.';
    }

    /**
     * Derive a human-readable plugin name from the product slug.
     *
     * Converts the slug to title case as a sensible default.
     * Developers with a display name that differs from the slug (e.g. "WPChirp Pro"
     * vs the slug "wp-chirp") should pass 'name' in the $overrides array.
     *
     * @since 0.15.0
     *
     * @param string $slug Derived product slug.
     *
     * @return string Plugin display name.
     */
    private static function derive_plugin_name(string $slug): string
    {
        // Convert slug to title case ('wp-chirp' -> 'Wp Chirp').
        return ucwords(str_replace(['-', '_'], ' ', $slug));
    }


}
