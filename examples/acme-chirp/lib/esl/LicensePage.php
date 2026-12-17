<?php

declare(strict_types=1);

/*
 * ESL License SDK.
 *
 * License administration page and notices. Ported from ESL 0.39.0's LicensePage
 * with the ModernTemplate design (the one ESL itself uses) merged in.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

/**
 * License administration UI: a hidden settings page reached from the plugin's
 * action link, with activation, deactivation and refresh forms.
 */
class LicensePage
{
    /**
     * Nonce action for license operations; form_action() scopes it to the plugin.
     */
    protected const NONCE_ACTION = 'esl_plugin_license_action';

    /**
     * Nonce field name; form_field() scopes it to the plugin.
     */
    protected const NONCE_FIELD = '_esl_plugin_nonce';

    /**
     * The LicenseSDK instance.
     *
     * Nullable until set_sdk() is called. All render and action methods guard
     * against a missing SDK: register() always calls set_sdk() before boot(),
     * before any hook fires.
     *
     * @var LicenseSDK
     */
    protected LicenseSDK $sdk;

    /**
     * The slug name to refer to this menu.
     *
     * @var string
     */
    protected string $page_menu_slug;

    /**
     * The full page screen ID.
     *
     * @var string
     */
    protected string $page_screen_id;

    /**
     * Suffix that scopes this page's form fields and nonce action to its plugin.
     *
     * Every license page on a site handles admin_init, including ESL's bundled
     * client in other plugins, which reads the unscoped field names. Scoped names
     * mean a submission is handled only by the page that rendered it.
     */
    protected string $form_scope;

    /**
     * Inject the configured SDK instance into the page.
     *
     * Sets the SDK and derives the page slug and screen ID from the product
     * config. Must be called before boot() or any WordPress hook fires.
     *
     * @since 0.15.0
     *
     * @param LicenseSDK $sdk Configured SDK instance.
     */
    public function set_sdk(LicenseSDK $sdk): void
    {
        $this->sdk            = $sdk;
        // Slug is derived from the SDK's product config (vendor + product slug)
        // so it is unique per plugin and consistent with the action link URL.
        $this->page_menu_slug = $sdk->get_product()['admin_slug'];
        // Hidden pages registered with add_submenu_page('') use the 'admin_page_'
        // prefix, not 'settings_page_' which add_options_page() would produce.
        $this->page_screen_id = 'admin_page_' . $this->page_menu_slug;
        $this->form_scope     = str_replace('-', '_', $this->page_menu_slug);
    }

    /**
     * This plugin's name for a form field, e.g. esl_plugin_activate_wpdistro_acme_acme_chirp.
     */
    protected function form_field(string $name): string
    {
        return $name . '_' . $this->form_scope;
    }

    /**
     * This plugin's nonce action.
     */
    protected function form_action(): string
    {
        return self::NONCE_ACTION . '_' . $this->form_scope;
    }

    /**
     * Register the three WordPress hooks that drive the license page.
     *
     * Also registers the "License" action link on the Plugins screen — the page
     * is hidden from the nav so this is the only way users can reach it.
     *
     * Must be called after set_sdk().
     *
     * @since 0.15.0
     */
    public function boot(): void
    {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'handle_form_submission']);
        add_action('admin_notices', [$this, 'display_admin_notices']);

        // The action link is always registered — the license page is hidden
        // (no menu entry) so this is the only way users can reach it from
        // the Plugins screen. It is not optional.
        $this->sdk->register_action_link();
    }


    /**
     * Get the SDK instance.
     *
     * @since 0.3.0
     *
     * @return LicenseSDK
     */
    public function get_sdk(): LicenseSDK
    {
        return $this->sdk;
    }

    /**
     * Register the license settings page.
     *
     * Uses add_submenu_page() with an empty string parent slug — the canonical
     * PHP 8.1+-safe way to create a navigable admin page with no menu entry.
     * The page is reachable at /wp-admin/admin.php?page={admin_slug} and is
     * surfaced to users exclusively via the "License" action link on the
     * Plugins screen, which LicensePage::init() always registers.
     *
     * NOTE: Do NOT use null as the parent slug. Passing null causes PHP 8.1
     * deprecation warnings and must not be used.
     *
     * @since 0.3.0
     */
    public function register_menu(): void
    {
        add_submenu_page(
            '',  // Empty string = hidden page. No menu entry is created.
            __('License', 'easy-software-license'),
            '',  // Menu title is never displayed for hidden pages but must not be empty.
            'manage_options',
            $this->page_menu_slug,
            [$this, 'render_page']
        );
    }

    /**
     * Handle form submissions for license activation/deactivation.
     *
     * Validates nonce and capability, resolves which action was submitted,
     * then calls the appropriate SDK method. All business logic (pingback
     * lifecycle, error mapping, seat messaging) lives in the SDK.
     *
     * @since 0.3.0
     */
    public function handle_form_submission(): void
    {
        // Only this plugin's form carries this field; other submissions are not ours.
        $nonce_value = $_POST[$this->form_field(self::NONCE_FIELD)] ?? null;

        if ( ! \is_scalar($nonce_value)) {
            return;
        }

        $nonce = sanitize_text_field(wp_unslash((string) $nonce_value));

        if ( ! wp_verify_nonce($nonce, $this->form_action())) {
            $this->set_admin_notice('error', __('Security check failed. Please try again.', 'easy-software-license'));

            return;
        }

        if ( ! current_user_can('manage_options')) {
            $this->set_admin_notice('error', __('You do not have permission to manage licenses.', 'easy-software-license'));

            return;
        }

        $action = $this->resolve_form_action();

        if ('' === $action) {
            return;
        }

        if ('activate' === $action) {
            $this->process_activation();

            return;
        }

        if ('deactivate' === $action) {
            $this->process_deactivation();

            return;
        }

        if ('refresh' === $action) {
            $this->process_refresh();
        }
    }

    /**
     * Display admin notices from transient.
     *
     * @since 0.3.0
     */
    public function display_admin_notices(): void
    {
        $notice = get_transient($this->get_notice_transient_key());

        if (false === $notice) {
            return;
        }

        $notice_is_valid = \is_array($notice)
            && isset($notice['type'], $notice['message'])
            && \is_string($notice['type'])
            && \is_string($notice['message']);

        if ( ! $notice_is_valid) {
            self::log_error('License page notice transient is malformed');
            delete_transient($this->get_notice_transient_key());

            return;
        }

        delete_transient($this->get_notice_transient_key());

        $screen = get_current_screen();

        if (null === $screen || $this->page_screen_id !== $screen->id) {
            return;
        }

        $class = 'notice notice-' . esc_attr($notice['type']) . ' is-dismissible';

        printf(
            '<div class="%1$s"><p>%2$s</p></div>',
            esc_attr($class),
            esc_html($notice['message'])
        );
    }


    /**
     * Render seat usage display.
     *
     * @since 0.4.0
     *
     * @param array $license_data License data array.
     */
    protected function render_seat_usage(array $license_data): void
    {
        $seat_limit = $license_data['seat_limit'] ?? null;
        $seats_used = $license_data['seats_used'] ?? null;

        if (null === $seat_limit || null === $seats_used) {
            return;
        }

        $seat_limit = (int) $seat_limit;
        $seats_used = (int) $seats_used;

        if (0 === $seat_limit) {
            return;
        }

        $remaining    = $seat_limit - $seats_used;
        $percentage   = min(100, ($seats_used / $seat_limit) * 100);
        $status_class = $this->get_seats_status_class($remaining);

        ?>
        <div class="esl-detail-item esl-detail-item--seats">
            <span class="esl-detail-label"><?php esc_html_e('Site Activations', 'easy-software-license'); ?></span>
            <span class="esl-detail-value">
                <span class="esl-seats-count <?php echo esc_attr($status_class); ?>">
                    <?php
                    printf(
                        // translators: %1$d: sites used, %2$d: total sites allowed
                        esc_html__('%1$d of %2$d sites', 'easy-software-license'),
                        $seats_used,
                        $seat_limit
                    );
        ?>
                </span>
                <?php if ($remaining > 0) { ?>
                    <span class="esl-seats-meta">
                        <?php
            printf(
                // translators: %d: number of remaining activations
                esc_html(_n('%d activation remaining', '%d activations remaining', $remaining, 'easy-software-license')),
                $remaining
            );
                    ?>
                    </span>
                <?php } else { ?>
                    <span class="esl-seats-meta esl-seats-meta--danger">
                        <?php esc_html_e('Limit reached', 'easy-software-license'); ?>
                    </span>
                <?php } ?>
                <div class="esl-seats-progress">
                    <div class="esl-seats-progress-bar <?php echo esc_attr($status_class); ?>" style="width: <?php echo esc_attr((string) $percentage); ?>%"></div>
                </div>
            </span>
        </div>
        <?php
    }

    /**
     * Render activation status for this specific site.
     *
     * @since 0.5.0
     *
     * @param array $license_data License data array.
     */
    protected function render_activation_status(array $license_data): void
    {
        if ( ! isset($license_data['is_activated'])) {
            return;
        }

        $is_activated = (bool) $license_data['is_activated'];

        ?>
        <div class="esl-detail-item">
            <span class="esl-detail-label"><?php esc_html_e('This Site', 'easy-software-license'); ?></span>
            <span class="esl-detail-value">
                <?php if ($is_activated) { ?>
                    <span class="esl-site-status esl-site-status--active">
                        <span class="esl-site-dot"></span>
                        <?php esc_html_e('Activated', 'easy-software-license'); ?>
                    </span>
                <?php } else { ?>
                    <span class="esl-site-status esl-site-status--inactive">
                        <span class="esl-site-dot"></span>
                        <?php esc_html_e('Not activated', 'easy-software-license'); ?>
                    </span>
                <?php } ?>
            </span>
        </div>
        <?php
    }

    /**
     * Render a status badge.
     *
     * @since 0.3.0
     *
     * @param string $status License status.
     */
    protected function render_status_badge(string $status): void
    {
        $label = $this->sdk->get_status_label($status);

        printf(
            '<span class="esl-status-badge esl-status-badge--%1$s"><span class="esl-status-dot"></span>%2$s</span>',
            esc_attr($status),
            esc_html($label)
        );
    }

    /**
     * Render the help section.
     *
     * Account and support links are driven by the 'account_url' and 'support_url'
     * keys in the product configuration passed to LicenseSDK::init(). If either
     * key is null (the default), that link is simply omitted — no broken or
     * hardcoded URLs are ever output.
     *
     * @since 0.3.0
     *
     * @param bool $has_license Whether a license is active.
     */
    protected function render_help_section(bool $has_license = false): void
    {
        $product     = $this->sdk->get_product();
        $account_url = $product['account_url'] ?? null;
        $support_url = $product['support_url'] ?? null;
        ?>
        <div class="esl-help-card">
            <div class="esl-help-body">
                <h3>
                    <?php echo $this->get_icon('help', '#2271b1'); ?>
                    <?php
                    if ($has_license) {
                        esc_html_e('Need help with your license?', 'easy-software-license');
                    } else {
                        esc_html_e("Can't find your license key?", 'easy-software-license');
                    }
        ?>
                </h3>
                <ul class="esl-help-list">
                    <?php if ( ! $has_license) { ?>
                        <li><?php esc_html_e('Check your email spam/junk folder for the purchase confirmation', 'easy-software-license'); ?></li>
                    <?php } ?>
                    <?php if ($account_url) { ?>
                        <li>
                            <?php
                            printf(
                                // translators: %s: URL to account page
                                esc_html__('%s to view and manage your licenses', 'easy-software-license'),
                                '<a href="' . esc_url($account_url) . '" target="_blank" rel="noopener">' . esc_html__('Log in to your account', 'easy-software-license') . '</a>'
                            );
                        ?>
                        </li>
                    <?php } ?>
                    <?php if ($has_license) { ?>
                        <li><?php esc_html_e('You can deactivate and reactivate on a different site anytime', 'easy-software-license'); ?></li>
                    <?php } ?>
                    <?php if ($support_url) { ?>
                        <li>
                            <?php
                        printf(
                            // translators: %s: URL to support page
                            esc_html__('%s if you need further assistance', 'easy-software-license'),
                            '<a href="' . esc_url($support_url) . '" target="_blank" rel="noopener">' . esc_html__('Contact support', 'easy-software-license') . '</a>'
                        );
                        ?>
                        </li>
                    <?php } ?>
                </ul>
            </div>
        </div>
        <?php
    }
    /**
     * Render debug section (collapsed by default).
     *
     * Shows instance_id and other technical details for support purposes.
     *
     * @since 0.4.0
     */
    protected function render_debug_section(): void
    {
        if ( ! current_user_can('manage_options')) {
            return;
        }

        $instance_id  = $this->sdk->get_instance_id();
        $product      = $this->sdk->get_product();
        $license_data = $this->sdk->get_license_data();

        // Collect environment data once so both the rendered section and the
        // "Copy all" payload are built from the same values.
        $env = $this->collect_environment_info();
        ?>
        <details class="esl-debug-card">
            <summary class="esl-debug-summary">
                <?php echo $this->get_icon('code', '#646970'); ?>
                <?php esc_html_e('Technical Details', 'easy-software-license'); ?>
                <span class="esl-debug-hint"><?php esc_html_e('(for support)', 'easy-software-license'); ?></span>
            </summary>
            <div class="esl-debug-body">
                <div class="esl-debug-content">
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('Instance ID', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($instance_id); ?></code>
                        <button type="button" class="esl-copy-btn" data-copy="<?php echo esc_attr($instance_id); ?>" title="<?php esc_attr_e('Copy to clipboard', 'easy-software-license'); ?>">
                            <?php echo $this->get_icon('copy', '#646970'); ?>
                        </button>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('Product Slug', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($product['slug'] ?? 'N/A'); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('Site URL', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html(home_url()); ?></code>
                    </div>
                    <?php if ( ! empty($license_data['license_key'])) { ?>
                        <div class="esl-debug-item">
                            <span class="esl-debug-label"><?php esc_html_e('License Valid', 'easy-software-license'); ?></span>
                            <code class="esl-debug-value">
                                <?php echo $this->sdk->is_license_valid() ? esc_html__('Yes', 'easy-software-license') : esc_html__('No', 'easy-software-license'); ?>
                            </code>
                        </div>
                        <div class="esl-debug-item">
                            <span class="esl-debug-label"><?php esc_html_e('Can Update', 'easy-software-license'); ?></span>
                            <code class="esl-debug-value">
                                <?php echo ! empty($license_data['can_update']) ? esc_html__('Yes', 'easy-software-license') : esc_html__('No', 'easy-software-license'); ?>
                            </code>
                        </div>
                    <?php } ?>
                    <p class="esl-debug-note">
                        <?php esc_html_e('Share these details with support if requested. The Instance ID uniquely identifies this WordPress installation.', 'easy-software-license'); ?>
                    </p>

                    <?php // ── System Environment ────────────────────────────────────?>
                    <div class="esl-debug-divider"></div>

                    <p class="esl-debug-section-heading">
                        <?php esc_html_e('System Environment', 'easy-software-license'); ?>
                    </p>

                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('WP Version', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['wp_version']); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('Multisite', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['multisite']); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('WP Debug', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['wp_debug']); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('PHP Version', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['php_version']); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('PHP Memory', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['php_memory']); ?></code>
                    </div>
                    <div class="esl-debug-item">
                        <span class="esl-debug-label"><?php esc_html_e('cURL', 'easy-software-license'); ?></span>
                        <code class="esl-debug-value"><?php echo esc_html($env['curl']); ?></code>
                    </div>

                    <?php // ── Active Plugins ─────────────────────────────────────────?>
                    <div class="esl-debug-divider"></div>

                    <p class="esl-debug-section-heading">
                        <?php esc_html_e('Active Plugins', 'easy-software-license'); ?>
                    </p>

                    <div class="esl-debug-item esl-debug-item--plugins">
                        <code class="esl-debug-value esl-debug-value--plugins">
                            <?php foreach ($env['active_plugins'] as $p) { ?>
                                <span class="esl-debug-plugin-row">
                                    <?php echo esc_html($p['name']); ?>
                                    <span class="esl-debug-plugin-meta">
                                        v<?php echo esc_html($p['version']); ?>
                                        <?php if ( ! empty($p['author'])) { ?>
                                            &mdash; <?php echo esc_html($p['author']); ?>
                                        <?php } ?>
                                    </span>
                                </span>
                            <?php } ?>
                        </code>
                    </div>

                    <?php if ( ! empty($env['mu_plugins'])) { ?>
                        <div class="esl-debug-divider"></div>

                        <p class="esl-debug-section-heading">
                            <?php esc_html_e('Must-Use Plugins', 'easy-software-license'); ?>
                        </p>

                        <div class="esl-debug-item esl-debug-item--plugins">
                            <code class="esl-debug-value esl-debug-value--plugins">
                                <?php foreach ($env['mu_plugins'] as $p) { ?>
                                    <span class="esl-debug-plugin-row">
                                        <?php echo esc_html($p['name']); ?>
                                        <span class="esl-debug-plugin-meta">
                                            v<?php echo esc_html($p['version']); ?>
                                            <?php if ( ! empty($p['author'])) { ?>
                                                &mdash; <?php echo esc_html($p['author']); ?>
                                            <?php } ?>
                                        </span>
                                    </span>
                                <?php } ?>
                            </code>
                        </div>
                    <?php } ?>

                    <?php // ── Copy all ────────────────────────────────────────────────?>
                    <div class="esl-debug-divider"></div>

                    <div class="esl-debug-copy-all-row">
                        <button
                            type="button"
                            class="esl-btn esl-btn--secondary esl-copy-all-btn"
                            data-debug-card
                            title="<?php esc_attr_e('Copy all details to clipboard', 'easy-software-license'); ?>"
                        >
                            <?php echo $this->get_icon('copy', '#646970'); ?>
                            <?php esc_html_e('Copy all', 'easy-software-license'); ?>
                        </button>
                    </div>

                    <?php // Hidden pre-formatted text payload for "Copy all" — never visible.?>
                    <textarea
                        class="esl-debug-copy-payload"
                        readonly
                        aria-hidden="true"
                        tabindex="-1"
                    ><?php echo esc_textarea($this->build_debug_copy_payload($instance_id, $product, $license_data, $env)); ?></textarea>
                </div>
            </div>
        </details>
        <?php $this->render_copy_button_script(); ?>
        <?php
    }

    /**
     * Render the active license state (masked key, dates, seat usage, site status).
     *
     * Extracted from render_page() to keep the main template scannable.
     *
     * @since 0.6.0
     *
     * @param array $license_data License data array.
     */
    protected function render_license_active_state(array $license_data): void
    {
        ?>
        <div class="esl-detail-item">
            <span class="esl-detail-label"><?php esc_html_e('License Key', 'easy-software-license'); ?></span>
            <span class="esl-detail-value esl-detail-value--key">
                <?php echo esc_html($this->sdk->mask_license_key($license_data['license_key'])); ?>
            </span>
        </div>

        <div class="esl-license-details">
            <?php if ( ! empty($license_data['activated_at'])) { ?>
                <div class="esl-detail-item">
                    <span class="esl-detail-label"><?php esc_html_e('Activated On', 'easy-software-license'); ?></span>
                    <span class="esl-detail-value">
                        <?php
                        $activated = strtotime($license_data['activated_at']);
                if (false !== $activated) {
                    echo esc_html(date_i18n(get_option('date_format'), $activated));
                }
                ?>
                    </span>
                </div>
            <?php } ?>

            <?php if ( ! empty($license_data['expires_at'])) { ?>
                <?php $this->render_expiry_display($license_data); ?>
            <?php } ?>

            <?php $this->render_seat_usage($license_data); ?>
            <?php $this->render_activation_status($license_data); ?>
        </div>
        <?php
    }

    /**
     * Render the inactive (no license) state with the key input and activate button.
     *
     * Extracted from render_page() to keep the main template scannable.
     *
     * @since 0.6.0
     */
    protected function render_license_inactive_state(): void
    {
        ?>
        <div class="esl-input-group">
            <label for="<?php echo esc_attr($this->form_field('esl_plugin_license_key')); ?>">
                <?php esc_html_e('License Key', 'easy-software-license'); ?>
            </label>
            <div class="esl-input-wrapper">
                <input
                    type="text"
                    id="<?php echo esc_attr($this->form_field('esl_plugin_license_key')); ?>"
                    name="<?php echo esc_attr($this->form_field('esl_plugin_license_key')); ?>"
                    class="esl-license-input"
                    placeholder="XXXX-XXXX-XXXX-XXXX"
                    autocomplete="off"
                    spellcheck="false"
                />
                <button type="submit" name="<?php echo esc_attr($this->form_field('esl_plugin_activate')); ?>" class="esl-btn esl-btn--primary">
                    <?php echo $this->get_icon('arrow'); ?>
                    <?php esc_html_e('Activate', 'easy-software-license'); ?>
                </button>
            </div>
            <p class="esl-input-hint">
                <?php esc_html_e('Enter the license key from your purchase confirmation email.', 'easy-software-license'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Render the expiry date row, including days-remaining meta and progress bar.
     *
     * Extracted from render_license_active_state() to isolate the expiry
     * arithmetic and its associated markup.
     *
     * @since 0.6.0
     *
     * @param array $license_data License data array (must contain 'expires_at').
     */
    protected function render_expiry_display(array $license_data): void
    {
        $expires = strtotime($license_data['expires_at']);

        if (false === $expires) {
            return;
        }

        $expiry = $this->sdk->get_expiry_info($expires, $license_data);
        ?>
        <div class="esl-detail-item">
            <span class="esl-detail-label"><?php esc_html_e('Expires', 'easy-software-license'); ?></span>
            <span class="esl-detail-value">
                <?php echo esc_html(date_i18n(get_option('date_format'), $expires)); ?>

                <?php if ($expiry['days_left'] > 0) { ?>
                    <span class="esl-expiry-meta <?php echo esc_attr($expiry['meta_class']); ?>">
                        <?php
                        printf(
                            // translators: %d: Number of days
                            esc_html(_n('%d day remaining', '%d days remaining', $expiry['days_left'], 'easy-software-license')),
                            esc_html((string) $expiry['days_left'])
                        );
                    ?>
                    </span>
                <?php } elseif (0 === $expiry['days_left']) { ?>
                    <span class="esl-expiry-meta <?php echo esc_attr($expiry['meta_class']); ?>">
                        <?php esc_html_e('Expires today', 'easy-software-license'); ?>
                    </span>
                <?php } else { ?>
                    <span class="esl-expiry-meta <?php echo esc_attr($expiry['meta_class']); ?>">
                        <?php esc_html_e('Expired', 'easy-software-license'); ?>
                    </span>
                <?php } ?>

                <div class="esl-expiry-progress">
                    <div
                        class="esl-expiry-progress-bar <?php echo esc_attr($expiry['bar_class']); ?>"
                        style="width: <?php echo esc_attr((string) $expiry['progress']); ?>%"
                    ></div>
                </div>
            </span>
        </div>
        <?php
    }

    /**
     * Resolve which form action was submitted.
     *
     * Extracted from handle_form_submission() to make action detection
     * independently testable without WordPress globals.
     *
     * @since 0.6.0
     *
     * @return string One of 'activate', 'deactivate', 'refresh', or ''.
     */
    protected function resolve_form_action(): string
    {
        if (isset($_POST[$this->form_field('esl_plugin_activate')])) {
            return 'activate';
        }

        if (isset($_POST[$this->form_field('esl_plugin_deactivate')])) {
            return 'deactivate';
        }

        if (isset($_POST[$this->form_field('esl_plugin_refresh')])) {
            return 'refresh';
        }

        return '';
    }


    /**
     * Get SVG icon markup.
     *
     * @since 0.3.0
     *
     * @param string $icon  Icon name.
     * @param string $color Icon color.
     *
     * @return string SVG markup.
     */
    protected function get_icon(string $icon, string $color = '#646970'): string
    {
        $icons = [
            'lock'    => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
            'shield'  => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg>',
            'help'    => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
            'arrow'   => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg>',
            'refresh' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M23 4v6h-6M1 20v-6h6"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>',
            'code'    => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>',
            'copy'    => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="' . esc_attr($color) . '" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
        ];

        return $icons[$icon] ?? '';
    }

    /**
     * Process license activation.
     *
     * Validates the submitted key format, then delegates entirely to the SDK.
     * The SDK owns pingback lifecycle, error mapping, and result messaging.
     *
     * @since 0.15.0 (extracted from handle_form_submission)
     */
    private function process_activation(): void
    {
        $license_key_value = $_POST[$this->form_field('esl_plugin_license_key')] ?? '';
        $license_key = \is_scalar($license_key_value)
            ? sanitize_text_field(wp_unslash((string) $license_key_value))
            : '';

        if ('' === $license_key) {
            $this->set_admin_notice('error', __('Please enter a license key.', 'easy-software-license'));

            return;
        }

        if ( ! $this->is_valid_license_key_input($license_key)) {
            $this->set_admin_notice('error', __('Please enter a valid license key.', 'easy-software-license'));

            return;
        }

        $verification = $this->sdk->prepare_verification($license_key);

        if ( ! $verification['success']) {
            $this->set_admin_notice('error', $verification['error'] ?? __('Could not prepare license verification. Please try again.', 'easy-software-license'));

            return;
        }

        $response = $this->sdk->activate($license_key);
        $this->sdk->finish_verification();

        if ($response['success']) {
            $this->set_admin_notice('success', $this->sdk->get_activation_result_message());
        } else {
            $this->sdk->delete_license_data();
            $this->set_admin_notice('error', $this->build_activation_error_message($response));
        }
    }

    /**
     * Process license deactivation.
     *
     * @since 0.15.0 (extracted from handle_form_submission)
     */
    private function process_deactivation(): void
    {
        $license_data = $this->sdk->get_license_data();

        if (empty($license_data['license_key'])) {
            $this->set_admin_notice('error', __('No license to deactivate.', 'easy-software-license'));

            return;
        }

        $verification = $this->sdk->prepare_verification($license_data['license_key']);

        if ( ! $verification['success']) {
            $this->set_admin_notice('error', $verification['error'] ?? __('Could not prepare license verification. Please try again.', 'easy-software-license'));

            return;
        }

        $response = $this->sdk->deactivate();
        $this->sdk->finish_verification();

        if ($response['success']) {
            $this->set_admin_notice('success', $this->sdk->get_deactivation_result_message($response));
        } else {
            $this->set_admin_notice('error', $this->sdk->get_user_friendly_error(
                $response['error'] ?? __('Deactivation failed. Please try again.', 'easy-software-license'),
                $response['code'] ?? null
            ));
        }
    }

    /**
     * Process license status refresh.
     *
     * @since 0.15.0 (extracted from handle_form_submission)
     */
    private function process_refresh(): void
    {
        $license_data = $this->sdk->get_license_data();

        if (empty($license_data['license_key'])) {
            $this->set_admin_notice('error', __('No license to refresh.', 'easy-software-license'));

            return;
        }

        $verification = $this->sdk->prepare_verification($license_data['license_key']);

        if ( ! $verification['success']) {
            $this->set_admin_notice('error', $verification['error'] ?? __('Could not prepare license verification. Please try again.', 'easy-software-license'));

            return;
        }

        $this->sdk->clear_cache();
        $response = $this->sdk->status();
        $this->sdk->finish_verification();

        if ($response['success']) {
            if ($this->sdk->is_license_valid()) {
                $this->set_admin_notice('success', __('License status refreshed.', 'easy-software-license'));
            } else {
                $license_data = $this->sdk->get_license_data();
                $status       = $license_data['status'] ?? 'unknown';

                $this->set_admin_notice(
                    'warning',
                    sprintf(
                        // translators: %s: license status
                        __('License status refreshed. Current status: %s', 'easy-software-license'),
                        $this->sdk->get_status_label($status)
                    )
                );
            }
        } else {
            $this->set_admin_notice('warning', $this->sdk->get_user_friendly_error(
                $response['error'] ?? __('Could not refresh license status.', 'easy-software-license'),
                $response['code'] ?? null
            ));
        }
    }

    /**
     * Validate a license key string before sending it to the server.
     *
     * Enforces a maximum length and restricts to characters that appear in
     * normal license keys, preventing junk from reaching the remote API.
     * This is pure input validation — a UI concern — so it stays on the page.
     *
     * @since 0.3.0
     *
     * @param string $license_key
     *
     * @return bool
     */
    private function is_valid_license_key_input(string $license_key): bool
    {
        return \strlen($license_key) <= 128
            && 1 === preg_match('/^[A-Za-z0-9\-]+$/', $license_key);
    }

    /**
     * Build the error message for a failed activation.
     *
     * Handles the seat-limit special case — which requires inspecting the
     * response body for seat_limit — then falls back to the SDK's general
     * error resolver for everything else.
     *
     * @since 0.15.0
     *
     * @param array $response SDK response array from activate().
     *
     * @return string
     */
    private function build_activation_error_message(array $response): string
    {
        $error_code    = $response['code'] ?? null;
        $error_message = $response['error'] ?? __('Activation failed. Please try again.', 'easy-software-license');

        if ($this->sdk->is_seat_limit_error($response)) {
            $response_data = $response['data']['data'] ?? $response['data'] ?? [];

            if (isset($response_data['seat_limit'])) {
                $error_message = sprintf(
                    // translators: %d: seat limit
                    __('Activation limit reached (%d sites). Deactivate another site first or upgrade your license.', 'easy-software-license'),
                    (int) $response_data['seat_limit']
                );
            }
        }

        return $this->sdk->get_user_friendly_error($error_message, $error_code);
    }

    /**
     * Return the CSS modifier class for a seat-count status.
     *
     * Pure CSS concern — stays on the page.
     *
     * @since 0.6.0
     *
     * @param int $remaining Seats remaining.
     *                       /**
     *                       Collect environment data for the system info section of the debug card.
     *
     * Gathers WordPress environment, PHP configuration, and plugin lists.
     * All values are returned as plain strings ready for display and for the
     * "Copy all" payload — no HTML, no escaping applied here.
     *
     * @since 0.15.0
     *
     * @return array{
     *     wp_version: string,
     *     multisite: string,
     *     wp_debug: string,
     *     php_version: string,
     *     php_memory: string,
     *     curl: string,
     *     active_plugins: array<array{name: string, version: string, author: string}>,
     *     mu_plugins: array<array{name: string, version: string, author: string}>
     * }
     */
    private function collect_environment_info(): array
    {
        global $wp_version;

        // cURL: check extension + version if available.
        $curl = 'Not available';

        if (\function_exists('curl_version')) {
            $curl_info = curl_version();
            $curl      = 'Yes (v' . ($curl_info['version'] ?? 'unknown') . ')';
        }

        // Active plugins: load header data for each.
        $active_plugins = [];

        if ( ! \function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins    = get_plugins();
        $active_basenames = (array) get_option('active_plugins', []);

        foreach ($active_basenames as $basename) {
            if ( ! isset($all_plugins[$basename])) {
                continue;
            }
            $data             = $all_plugins[$basename];
            $active_plugins[] = [
                'name'    => $data['Name'] ?? $basename,
                'version' => $data['Version'] ?? '',
                'author'  => wp_strip_all_tags($data['Author'] ?? ''),
            ];
        }

        // Must-use plugins.
        $mu_plugins = [];

        if ( ! \function_exists('get_mu_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        foreach (get_mu_plugins() as $mu_data) {
            $mu_plugins[] = [
                'name'    => $mu_data['Name'] ?? '',
                'version' => $mu_data['Version'] ?? '',
                'author'  => wp_strip_all_tags($mu_data['Author'] ?? ''),
            ];
        }

        return [
            'wp_version'     => $wp_version ?? 'unknown',
            'multisite'      => is_multisite() ? 'Yes' : 'No',
            'wp_debug'       => (\defined('WP_DEBUG') && WP_DEBUG) ? 'Active' : 'Inactive',
            'php_version'    => PHP_VERSION,
            'php_memory'     => \ini_get('memory_limit') ?: 'unknown',
            'curl'           => $curl,
            'active_plugins' => $active_plugins,
            'mu_plugins'     => $mu_plugins,
        ];
    }

    /**
     * Build the plain-text payload copied by the "Copy all" button.
     *
     * Formats the full debug card — license info and system environment —
     * as a support-ticket-ready block. Plain text only, no HTML.
     *
     * @since 0.15.0
     *
     * @param string $instance_id  The site's instance ID.
     * @param array  $product      Product configuration from the SDK.
     * @param array  $license_data Stored license data from the SDK.
     * @param array  $env          Environment data from collect_environment_info().
     *
     * @return string Formatted plain-text block.
     */
    private function build_debug_copy_payload(
        string $instance_id,
        array $product,
        array $license_data,
        array $env
    ): string {
        $lines = [];

        $lines[] = '== License ==';
        $lines[] = 'Instance ID:   ' . $instance_id;
        $lines[] = 'Product Slug:  ' . ($product['slug'] ?? 'N/A');
        $lines[] = 'Site URL:      ' . home_url();

        if ( ! empty($license_data['license_key'])) {
            $lines[] = 'License Valid: ' . ($this->sdk->is_license_valid() ? 'Yes' : 'No');
            $lines[] = 'Can Update:    ' . ( ! empty($license_data['can_update']) ? 'Yes' : 'No');
        }

        $lines[] = '';
        $lines[] = '== Environment ==';
        $lines[] = 'WP Version:    ' . $env['wp_version'];
        $lines[] = 'Multisite:     ' . $env['multisite'];
        $lines[] = 'WP Debug:      ' . $env['wp_debug'];
        $lines[] = 'PHP Version:   ' . $env['php_version'];
        $lines[] = 'PHP Memory:    ' . $env['php_memory'];
        $lines[] = 'cURL:          ' . $env['curl'];

        if ( ! empty($env['active_plugins'])) {
            $lines[] = '';
            $lines[] = '== Active Plugins ==';

            foreach ($env['active_plugins'] as $p) {
                $meta    = 'v' . $p['version'];
                $meta   .= $p['author'] ? ' — ' . $p['author'] : '';
                $lines[] = $p['name'] . ' (' . $meta . ')';
            }
        }

        if ( ! empty($env['mu_plugins'])) {
            $lines[] = '';
            $lines[] = '== Must-Use Plugins ==';

            foreach ($env['mu_plugins'] as $p) {
                $meta    = 'v' . $p['version'];
                $meta   .= $p['author'] ? ' — ' . $p['author'] : '';
                $lines[] = $p['name'] . ' (' . $meta . ')';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Return the CSS modifier class for a seat-count status.
     *
     * Pure CSS concern — stays on the page.
     *
     * @since 0.6.0
     *
     * @return string CSS BEM modifier class, or '' when no modifier applies.
     */
    private function get_seats_status_class(int $remaining): string
    {
        if ($remaining <= 0) {
            return 'esl-seats--danger';
        }

        if ($remaining <= 1) {
            return 'esl-seats--warning';
        }

        return '';
    }

    /**
     * Set an admin notice to be displayed.
     *
     * @since 0.3.0
     *
     * @param string $type    Notice type: 'success', 'error', 'warning', 'info'.
     * @param string $message Notice message.
     */
    private function set_admin_notice(string $type, string $message): void
    {
        $stored = set_transient(
            $this->get_notice_transient_key(),
            [
                'type'    => $type,
                'message' => $message,
            ],
            30
        );

        if ( ! $stored) {
            self::log_error('License page notice could not be persisted', [
                'type' => $type,
            ]);
        }
    }

    /**
     * Build a product-scoped transient key for admin notices.
     *
     * Using a global key causes collisions when multiple plugins using this
     * SDK are installed on the same site. Scoping by product slug gives each
     * plugin its own notice slot without pulling in user state.
     *
     * @since 0.3.0
     *
     * @return string
     */
    private function get_notice_transient_key(): string
    {
        $product_slug = (string) ($this->sdk->get_product()['slug'] ?? 'license');

        return 'esl_plugin_admin_notice_' . md5($product_slug);
    }

    /**
     * Render the clipboard copy-button script used in the debug section.
     *
     * @since 0.6.0
     */
    /**
     * Render the clipboard copy-button script used in the debug section.
     *
     * Handles two behaviours:
     *   - .esl-copy-btn     — copies the value of its data-copy attribute
     *                         (used by the Instance ID button, unchanged).
     *   - .esl-copy-all-btn — copies the full pre-formatted payload stored
     *                         in the sibling .esl-debug-copy-payload textarea.
     *
     * @since 0.6.0
     */
    private function render_copy_button_script(): void
    {
        ?>
        <script>
        document.querySelectorAll('.esl-copy-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var text = this.getAttribute('data-copy');
                navigator.clipboard.writeText(text).then(function() {
                    btn.classList.add('esl-copy-btn--success');
                    setTimeout(function() { btn.classList.remove('esl-copy-btn--success'); }, 1500);
                });
            });
        });

        document.querySelectorAll('.esl-copy-all-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var content = btn.closest('.esl-debug-content');
                if ( ! content) { return; }
                var payload = content.querySelector('.esl-debug-copy-payload');
                if ( ! payload) { return; }
                navigator.clipboard.writeText(payload.value).then(function() {
                    btn.classList.add('esl-copy-btn--success');
                    setTimeout(function() { btn.classList.remove('esl-copy-btn--success'); }, 2000);
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Render the license page with a branded header above the card.
     *
     * The page header sits between the
     * WordPress <h1> and the license card. All card content is still produced
     * by the render_* methods.
     *
     * @since 0.15.0
     */
    public function render_page(): void
    {
        if ( ! current_user_can('manage_options')) {
            wp_die('Access denied');
        }

        $license_data = $this->sdk->get_license_data();
        $has_license  = ! empty($license_data['license_key']);

        $this->render_styles();

        ?>
        <div class="esl-modern-root">
            <div class="wrap">
                <h1 style="display:none;"><?php echo esc_html(get_admin_page_title()); ?></h1>

                <?php $this->render_page_header($has_license, $license_data); ?>

                <form method="post" action="">
                    <?php wp_nonce_field($this->form_action(), $this->form_field(self::NONCE_FIELD)); ?>

                    <div class="esl-license-card">
						<div class="esl-license-header">
                            <h2>
                                <span class="esl-license-icon">
                                    <?php
                                    if ($has_license && 'active' === $license_data['status']) {
                                        echo $this->get_icon('shield', '#1e7e34');
                                    } else {
                                        echo $this->get_icon('lock');
                                    }
        ?>
                                </span>
                                <?php
                                if ($has_license) {
                                    esc_html_e('License Details', 'easy-software-license');
                                } else {
                                    esc_html_e('License Activation', 'easy-software-license');
                                }
        ?>
                            </h2>
                            <?php $this->render_status_badge($has_license ? $license_data['status'] : 'unlicensed'); ?>
                        </div>

                        <div class="esl-license-body">
                            <?php if ($has_license) { ?>
                                <?php $this->render_license_active_state($license_data); ?>
                            <?php } else { ?>
                                <?php $this->render_license_inactive_state(); ?>
                            <?php } ?>
                        </div>

                        <?php if ($has_license) { ?>
                            <div class="esl-license-footer">
                                <button
                                    type="submit"
                                    name="<?php echo esc_attr($this->form_field('esl_plugin_refresh')); ?>"
                                    class="esl-btn esl-btn--secondary"
                                    title="<?php esc_attr_e('Refresh license status from server', 'easy-software-license'); ?>"
                                >
                                    <?php echo $this->get_icon('refresh'); ?>
                                    <?php esc_html_e('Refresh', 'easy-software-license'); ?>
                                </button>
                                <button
                                    type="submit"
                                    name="<?php echo esc_attr($this->form_field('esl_plugin_deactivate')); ?>"
                                    class="esl-btn esl-btn--danger"
                                    onclick="return confirm('<?php echo esc_js(__('Are you sure you want to deactivate this license?', 'easy-software-license')); ?>');"
                                >
                                    <?php esc_html_e('Deactivate License', 'easy-software-license'); ?>
                                </button>
                            </div>
                        <?php } ?>
                    </div>
                </form>

                <?php $this->render_help_section($has_license); ?>
                <?php $this->render_debug_section(); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Output the modern theme CSS.
     *
     * Defines design tokens on .esl-modern-root and reassigns all esl-* class
     * rules against those tokens. The default template's class names are reused
     * exactly — only the values change — so any render_* method inherited from
     * LicensePage picks up the modern theme automatically.
     *
     * @since 0.15.0
     */
    protected function render_styles(): void
    {
        ?>
        <style>
            /* ── ModernTemplate design tokens ───────────────────────────── */

            .esl-modern-root {
                /* Card */
				--esl-card-width:    748px;

                /* Surfaces */
                --esl-bg-card:       #ffffff;
                --esl-bg-header:     #f8f9ff;
                --esl-bg-footer:     #f4f6fb;
                --esl-bg-input:      #ffffff;
                --esl-bg-muted:      #f8f9fb;

                /* Brand */
                --esl-primary:       #4f46e5;
                --esl-primary-hover: #4338ca;
                --esl-primary-light: #ede9fe;

                /* Borders */
                --esl-border:        #e5e7f0;
                --esl-border-focus:  #4f46e5;

                /* Text */
                --esl-text-primary:  #111827;
                --esl-text-secondary:#374151;
                --esl-text-muted:    #6b7280;
                --esl-text-hint:     #9ca3af;

                /* Semantic */
                --esl-success:       #059669;
                --esl-success-bg:    #d1fae5;
                --esl-warning:       #d97706;
                --esl-warning-bg:    #fef3c7;
                --esl-danger:        #dc2626;
                --esl-danger-bg:     #fee2e2;

                /* Elevation */
                --esl-shadow-sm:     0 1px 3px rgba(0,0,0,0.08), 0 1px 2px rgba(0,0,0,0.06);
                --esl-shadow-md:     0 4px 16px rgba(79,70,229,0.10), 0 1px 4px rgba(0,0,0,0.06);
                --esl-shadow-focus:  0 0 0 3px rgba(79,70,229,0.20);

                /* Radii */
                --esl-radius:        12px;
                --esl-radius-sm:     8px;
                --esl-radius-pill:   50px;
            }

            /* ── Page heading ───────────────────────────────────────────── */

            .esl-modern-root .wrap {
                max-width: 780px;
                margin: 0 auto;
            }

            .esl-modern-root .esl-page-header {
                max-width: 748px;
                margin-bottom: 24px;
                padding: 28px 32px;
                background: linear-gradient(135deg, var(--esl-primary) 0%, #6366f1 60%, #818cf8 100%);
                /* border-radius: var(--esl-radius); */
                box-shadow: var(--esl-shadow-md);
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 20px;
                position: relative;
                overflow: hidden;
            }

            /* Decorative background shape */
            .esl-modern-root .esl-page-header::before {
                content: '';
                position: absolute;
                top: -40px;
                right: -40px;
                width: 180px;
                height: 180px;
                border-radius: 50%;
                background: rgba(255,255,255,0.06);
                pointer-events: none;
            }

            .esl-modern-root .esl-page-header::after {
                content: '';
                position: absolute;
                bottom: -60px;
                right: 80px;
                width: 240px;
                height: 240px;
                border-radius: 50%;
                background: rgba(255,255,255,0.04);
                pointer-events: none;
            }

            .esl-modern-root .esl-page-header-content {
                position: relative;
                z-index: 1;
            }

            .esl-modern-root .esl-page-header-title {
                margin: 0 0 4px;
                font-size: 20px;
                font-weight: 800;
                color: #fff;
                letter-spacing: -0.3px;
                line-height: 1.2;
            }

            .esl-modern-root .esl-page-header-subtitle {
                margin: 0;
                font-size: 13px;
                color: rgba(255,255,255,0.75);
                font-weight: 400;
                line-height: 1.4;
            }

            .esl-modern-root .esl-page-header-badge {
                position: relative;
                z-index: 1;
                flex-shrink: 0;
                padding: 8px 16px;
                border-radius: var(--esl-radius-pill);
                font-size: 12px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.6px;
                border: 2px solid rgba(255,255,255,0.30);
            }

            .esl-modern-root .esl-page-header-badge--active {
                background: rgba(255,255,255,0.15);
                color: #fff;
            }

            .esl-modern-root .esl-page-header-badge--inactive {
                background: rgba(0,0,0,0.15);
                color: rgba(255,255,255,0.80);
            }

            .esl-modern-root .esl-page-header-badge--warning {
                background: rgba(251,191,36,0.20);
                color: #fef3c7;
                border-color: rgba(251,191,36,0.35);
            }

            /* ── License card ───────────────────────────────────────────── */

            .esl-modern-root .esl-license-card {
                background: var(--esl-bg-card);
                border: 1px solid var(--esl-border);
                border-radius: var(--esl-radius);
                box-shadow: var(--esl-shadow-md);
                overflow: hidden;
            }

            .esl-modern-root .esl-license-header {
                background: var(--esl-bg-header);
                border-bottom: 1px solid var(--esl-border);
                padding: 22px 28px;
                display: flex;
                align-items: center;
                justify-content: space-between;
            }

            .esl-modern-root .esl-license-header h2 {
                margin: 0;
                font-size: 17px;
                font-weight: 700;
                color: var(--esl-text-primary);
                letter-spacing: -0.2px;
                display: flex;
                align-items: center;
                gap: 10px;
            }

            .esl-modern-root .esl-license-body {
                padding: 28px;
                background: var(--esl-bg-card);
            }

            .esl-modern-root .esl-license-footer {
                display: flex;
                justify-content: flex-end;
                align-items: center;
                gap: 12px;
                padding: 18px 28px;
                background: var(--esl-bg-footer);
                border-top: 1px solid var(--esl-border);
            }

            /* ── Status badges ──────────────────────────────────────────── */

            .esl-modern-root .esl-status-badge {
                display: inline-flex;
                align-items: center;
                gap: 6px;
                padding: 6px 14px;
                border-radius: var(--esl-radius-pill);
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.7px;
            }

            .esl-modern-root .esl-status-badge--active {
                background: var(--esl-success-bg);
                color: var(--esl-success);
            }

            .esl-modern-root .esl-status-badge--inactive,
            .esl-modern-root .esl-status-badge--deactivated {
                background: #f3f4f6;
                color: var(--esl-text-muted);
            }

            .esl-modern-root .esl-status-badge--expired,
            .esl-modern-root .esl-status-badge--suspended,
            .esl-modern-root .esl-status-badge--revoked,
            .esl-modern-root .esl-status-badge--cancelled {
                background: var(--esl-danger-bg);
                color: var(--esl-danger);
            }

            .esl-modern-root .esl-status-badge--unlicensed {
                background: var(--esl-warning-bg);
                color: var(--esl-warning);
            }

            .esl-modern-root .esl-status-dot {
                width: 7px;
                height: 7px;
                border-radius: 50%;
                background: currentColor;
                animation: esl-modern-pulse 2s infinite;
            }

            @keyframes esl-modern-pulse {
                0%, 100% { opacity: 1; transform: scale(1); }
                50%       { opacity: 0.6; transform: scale(0.85); }
            }

            /* ── Detail labels and values ───────────────────────────────── */

            .esl-modern-root .esl-license-details {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
                gap: 24px;
                margin-top: 24px;
            }

            .esl-modern-root .esl-detail-item {
                display: flex;
                flex-direction: column;
                gap: 5px;
            }

            .esl-modern-root .esl-detail-label {
                font-size: 11px;
                font-weight: 600;
                color: var(--esl-text-hint);
                text-transform: uppercase;
                letter-spacing: 0.7px;
            }

            .esl-modern-root .esl-detail-value {
                font-size: 14px;
                font-weight: 600;
                color: var(--esl-text-primary);
            }

            .esl-modern-root .esl-detail-value--key {
                font-family: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace;
                letter-spacing: 1.5px;
                font-size: 15px;
                color: var(--esl-primary);
                border-bottom: 1px solid var(--esl-border);
                padding: 18px 28px;
                background: var(--esl-primary-light);
            }

            /* ── Input ──────────────────────────────────────────────────── */

            .esl-modern-root .esl-input-group label {
                font-size: 13px;
                font-weight: 600;
                color: var(--esl-text-secondary);
                margin-bottom: 8px;
                display: block;
            }

            .esl-modern-root .esl-input-wrapper {
                display: flex;
                gap: 10px;
            }

            .esl-modern-root .esl-license-input {
                flex: 1;
                max-width: 300px;
                padding: 11px 16px;
                font-size: 14px;
                font-family: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace;
                letter-spacing: 1px;
                border: 2px solid var(--esl-border);
                border-radius: var(--esl-radius-sm);
                background: var(--esl-bg-input);
                color: var(--esl-text-primary);
                transition: border-color 0.15s, box-shadow 0.15s;
            }

            .esl-modern-root .esl-license-input:focus {
                outline: none;
                border-color: var(--esl-border-focus);
                box-shadow: var(--esl-shadow-focus);
            }

            .esl-modern-root .esl-input-hint {
                margin-top: 8px;
                font-size: 12px;
                color: var(--esl-text-hint);
            }

            /* ── Buttons ────────────────────────────────────────────────── */

            .esl-modern-root .esl-btn {
                display: inline-flex;
                align-items: center;
                gap: 7px;
                padding: 11px 20px;
                font-size: 13px;
                font-weight: 700;
                border-radius: var(--esl-radius-sm);
                cursor: pointer;
                transition: all 0.15s ease;
                text-decoration: none;
                border: none;
                letter-spacing: 0.1px;
            }

            .esl-modern-root .esl-btn--primary {
                background: var(--esl-primary);
                color: #fff;
                box-shadow: 0 2px 8px rgba(79,70,229,0.30);
            }

            .esl-modern-root .esl-btn--primary:hover {
                background: var(--esl-primary-hover);
                box-shadow: 0 4px 12px rgba(79,70,229,0.40);
                transform: translateY(-1px);
            }

            .esl-modern-root .esl-btn--secondary {
                background: #fff;
                color: var(--esl-text-secondary);
                border: 2px solid var(--esl-border);
            }

            .esl-modern-root .esl-btn--secondary:hover {
                border-color: var(--esl-primary);
                color: var(--esl-primary);
                transform: translateY(-1px);
            }

            .esl-modern-root .esl-btn--danger {
                background: var(--esl-danger);
                color: #fff;
            }

            .esl-modern-root .esl-btn--danger:hover {
                background: #b91c1c;
                transform: translateY(-1px);
            }

            /* ── Progress bars ──────────────────────────────────────────── */

            .esl-modern-root .esl-expiry-progress,
            .esl-modern-root .esl-seats-progress {
                margin-top: 10px;
                height: 6px;
                background: #e5e7eb;
                border-radius: 3px;
                overflow: hidden;
                max-width: 200px;
            }

            .esl-modern-root .esl-expiry-progress-bar,
            .esl-modern-root .esl-seats-progress-bar {
                height: 100%;
                border-radius: 3px;
                background: linear-gradient(90deg, var(--esl-primary), #818cf8);
                transition: width 0.4s ease;
            }

            .esl-modern-root .esl-expiry-progress-bar--warning,
            .esl-modern-root .esl-seats-progress-bar.esl-seats--warning {
                background: linear-gradient(90deg, #b45309, var(--esl-warning));
            }

            .esl-modern-root .esl-expiry-progress-bar--danger,
            .esl-modern-root .esl-seats-progress-bar.esl-seats--danger {
                background: linear-gradient(90deg, #991b1b, var(--esl-danger));
            }

            /* ── Meta text ──────────────────────────────────────────────── */

            .esl-modern-root .esl-expiry-meta       { display: block; font-size: 12px; color: var(--esl-text-hint); font-weight: 500; margin-top: 3px; }
            .esl-modern-root .esl-expiry-meta--warning { color: var(--esl-warning); }
            .esl-modern-root .esl-expiry-meta--danger  { color: var(--esl-danger); }

            .esl-modern-root .esl-seats-meta        { display: block; font-size: 12px; color: var(--esl-text-hint); font-weight: 500; margin-top: 3px; }
            .esl-modern-root .esl-seats-meta--danger { color: var(--esl-danger); }
            .esl-modern-root .esl-seats--warning    { color: var(--esl-warning); }
            .esl-modern-root .esl-seats--danger     { color: var(--esl-danger); }
            .esl-modern-root .esl-seats-count       { font-weight: 700; }

            /* ── Site activation dot ────────────────────────────────────── */

            .esl-modern-root .esl-site-status {
                display: inline-flex;
                align-items: center;
                gap: 7px;
                font-size: 13px;
                font-weight: 600;
            }

            .esl-modern-root .esl-site-status--active  { color: var(--esl-success); }
            .esl-modern-root .esl-site-status--inactive { color: var(--esl-text-muted); }

            .esl-modern-root .esl-site-dot {
                width: 8px;
                height: 8px;
                border-radius: 50%;
                background: currentColor;
            }

            /* ── Help card ──────────────────────────────────────────────── */

            .esl-modern-root .esl-help-card {
                margin-top: 20px;
                background: var(--esl-bg-card);
                border: 1px solid var(--esl-border);
                /* border-radius: var(--esl-radius); */
                box-shadow: var(--esl-shadow-sm);
            }

            .esl-modern-root .esl-help-body         { padding: 24px 28px; }

            .esl-modern-root .esl-help-card h3 {
                margin: 0 0 16px;
                font-size: 14px;
                font-weight: 700;
                color: var(--esl-text-primary);
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .esl-modern-root .esl-help-list {
                list-style: none;
                margin: 0;
                padding: 0;
                display: flex;
                flex-direction: column;
                gap: 10px;
            }

            .esl-modern-root .esl-help-list li {
                display: flex;
                align-items: flex-start;
                gap: 10px;
                font-size: 13px;
                color: var(--esl-text-muted);
                line-height: 1.5;
            }

            .esl-modern-root .esl-help-list li::before { content: "→"; color: var(--esl-primary); font-weight: 700; flex-shrink: 0; }
            .esl-modern-root .esl-help-list a          { color: var(--esl-primary); text-decoration: none; font-weight: 500; }
            .esl-modern-root .esl-help-list a:hover    { text-decoration: underline; }

            /* ── Debug card ─────────────────────────────────────────────── */

            .esl-modern-root .esl-debug-card {
                margin-top: 20px;
                background: var(--esl-bg-muted);
                border: 1px solid var(--esl-border);
                /* border-radius: var(--esl-radius); */
            }

            .esl-modern-root .esl-debug-summary {
                padding: 14px 20px;
                cursor: pointer;
                display: flex;
                align-items: center;
                gap: 8px;
                font-size: 12px;
                color: var(--esl-text-muted);
                user-select: none;
                border-bottom: 1px solid var(--esl-border);
            }

            .esl-modern-root .esl-debug-summary:hover  { color: var(--esl-text-secondary); }
            .esl-modern-root .esl-debug-hint           { font-size: 11px; color: var(--esl-text-hint); margin-left: auto; }
            .esl-modern-root .esl-debug-body           { padding: 0 20px 20px; }
            .esl-modern-root .esl-debug-content        { display: flex; flex-direction: column; gap: 12px; }
            .esl-modern-root .esl-debug-item           { display: flex; align-items: center; gap: 12px; }
            .esl-modern-root .esl-debug-label          { font-size: 12px; color: var(--esl-text-hint); min-width: 100px; font-weight: 500; }

            .esl-modern-root .esl-debug-value {
                font-size: 12px;
                background: #fff;
                padding: 6px 10px;
                border-radius: 6px;
                border: 1px solid var(--esl-border);
                color: var(--esl-text-primary);
                word-break: break-all;
                flex: 1;
            }

            .esl-modern-root .esl-debug-note            { font-size: 11px; color: var(--esl-text-hint); margin: 6px 0 0; line-height: 1.5; }
            .esl-modern-root .esl-debug-section-heading { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.7px; color: var(--esl-text-hint); margin: 0; }
            .esl-modern-root .esl-debug-divider         { height: 1px; background: var(--esl-border); margin: 2px 0; }
            .esl-modern-root .esl-debug-item--plugins   { align-items: flex-start; }
            .esl-modern-root .esl-debug-value--plugins  { display: flex; flex-direction: column; gap: 4px; }
            .esl-modern-root .esl-debug-plugin-row      { display: flex; align-items: baseline; gap: 6px; font-size: 12px; }
            .esl-modern-root .esl-debug-plugin-meta     { color: var(--esl-text-hint); font-size: 11px; }

            .esl-modern-root .esl-copy-btn {
                background: none;
                border: 1px solid var(--esl-border);
                border-radius: 6px;
                padding: 5px 8px;
                cursor: pointer;
                display: flex;
                align-items: center;
                justify-content: center;
                transition: all 0.15s;
            }

            .esl-modern-root .esl-copy-btn:hover       { background: var(--esl-primary-light); border-color: var(--esl-primary); }
            .esl-modern-root .esl-copy-btn--success    { background: var(--esl-success-bg); border-color: var(--esl-success); }
            .esl-modern-root .esl-debug-copy-all-row   { display: flex; justify-content: flex-end; padding-top: 4px; }

            .esl-modern-root .esl-debug-copy-payload {
                position: absolute;
                width: 1px;
                height: 1px;
                padding: 0;
                overflow: hidden;
                clip: rect(0, 0, 0, 0);
                white-space: nowrap;
                border: 0;
            }

            /* ── Responsive ─────────────────────────────────────────────── */

            @media (max-width: 600px) {
                .esl-modern-root .esl-input-wrapper   { flex-direction: column; }
                .esl-modern-root .esl-license-input   { max-width: 100%; }
                .esl-modern-root .esl-license-header  { flex-direction: column; align-items: flex-start; gap: 12px; }
                .esl-modern-root .esl-license-details { grid-template-columns: 1fr; }
                .esl-modern-root .esl-license-footer  { flex-direction: column; gap: 8px; }
                .esl-modern-root .esl-license-footer .esl-btn { width: 100%; }
                .esl-modern-root .esl-debug-item      { flex-direction: column; align-items: flex-start; gap: 4px; }
            }
        </style>
        <?php
    }

    /**
     * Render the branded page header above the license card.
     *
     * Outputs a gradient banner with the plugin name, a short tagline based
     * on license state, and a status pill in the top-right corner.
     *
     * Subclasses can override this method to provide custom
     * header copy, a logo, or a different layout without touching the card.
     *
     * @since 0.15.0
     *
     * @param bool  $has_license  Whether a license is stored.
     * @param array $license_data Full license data array.
     */
    protected function render_page_header(bool $has_license, array $license_data): void
    {
        $product = $this->sdk->get_product();
        $name    = $product['name'] ?: $product['slug'];

        if ($has_license && 'active' === $license_data['status']) {
            $subtitle    = __('Your license is active. Updates and support are enabled.', 'easy-software-license');
            $badge_label = __('Active', 'easy-software-license');
            $badge_class = 'esl-page-header-badge--active';
        } elseif ($has_license) {
            $status      = $this->sdk->get_status_label($license_data['status'] ?? '');
            // translators: %s: license status label
            $subtitle    = sprintf(__('License status: %s', 'easy-software-license'), $status);
            $badge_label = $status;
            $badge_class = 'esl-page-header-badge--warning';
        } else {
            $subtitle    = __('Enter your license key to enable updates and support.', 'easy-software-license');
            $badge_label = __('Not activated', 'easy-software-license');
            $badge_class = 'esl-page-header-badge--inactive';
        }
        ?>
        <div class="esl-page-header">
            <div class="esl-page-header-content">
                <h2 class="esl-page-header-title">
                    <?php echo esc_html($name); ?>
                </h2>
                <p class="esl-page-header-subtitle">
                    <?php echo esc_html($subtitle); ?>
                </p>
            </div>
            <span class="esl-page-header-badge <?php echo esc_attr($badge_class); ?>">
                <?php echo esc_html($badge_label); ?>
            </span>
        </div>
        <?php
    }

    /**
     * Log an SDK error. Same format as ESL's esl_log_error(), which client
     * plugins cannot rely on.
     */
    private static function log_error(string $message, array $context = []): void
    {
        error_log(sprintf('[ESL] %s | %s', $message, wp_json_encode($context)));
    }
}
