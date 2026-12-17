<?php

/*
 * ESL License SDK.
 *
 * Inbound REST routes the ESL server calls: the domain-verification ping and the heartbeat.
 *
 * Ported from the Easy Software License plugin's client (ESL 0.39.0), which
 * remains the reference implementation.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

\defined('ABSPATH') || exit;

/**
 * Ping and heartbeat routes for one plugin: esl-client/v1/{ping|heartbeat}/{route_id}.
 */
final class LicenseEndpoints
{
    private LicenseSDK $sdk;
    private TransientStorageInterface $transientStorage;
    private EnvironmentInterface $env;
    private HooksInterface $hooks;

    /**
     * md5(product_slug . product_id); the server builds the same id.
     */
    private string $route_id;

    public function __construct(
        LicenseSDK $sdk,
        TransientStorageInterface $transientStorage,
        EnvironmentInterface $env,
        HooksInterface $hooks
    ) {
        $this->sdk              = $sdk;
        $this->transientStorage = $transientStorage;
        $this->env              = $env;
        $this->hooks            = $hooks;
        $this->route_id         = $sdk->get_route_id();
    }

    /**
     * Register the REST API pingback endpoint for domain verification.
     *
     * This endpoint is called by the license server during activation/deactivation
     * to verify that the requesting site owns the domain.
     *
     * NOTE: This is NOT for health checks. See register_heartbeat_route() for that.
     *
     * CHANGED in v0.9.0: Route now uses product_slug to match server's verify_domain URL.
     * CHANGED in v0.14.0: Uses can_handle_ping() instead of __return_true.
     */
    public function register_pingback_route(): void
    {
        $this->hooks->registerRestRoute(
            'esl-client/v1',
            "/ping/{$this->route_id}",
            [
                'methods'             => 'POST',
                'permission_callback' => [$this, 'can_handle_ping'],
                'callback'            => [$this, 'handle_ping'],
            ]
        );
    }

    /**
     * Register the REST API heartbeat endpoint for health checks.
     *
     * This endpoint is called by the license server to verify that client sites
     * with activated licenses are still reachable and operational.
     *
     * NOTE: This is separate from the pingback endpoint used for domain
     * verification during activation/deactivation.
     *
     * CHANGED in v0.14.0: Uses can_handle_heartbeat() instead of __return_true.
     *
     * @since 0.10.3
     */
    public function register_heartbeat_route(): void
    {
        $this->hooks->registerRestRoute(
            'esl-client/v1',
            "/heartbeat/{$this->route_id}",
            [
                'methods'             => 'POST',
                'permission_callback' => [$this, 'can_handle_heartbeat'],
                'callback'            => [$this, 'handle_heartbeat'],
            ]
        );
    }

    /**
     * Permission callback for domain-verification pingback requests.
     *
     * @since 0.14.0
     *
     * @param WP_REST_Request $request REST request.
     *
     * @return true|WP_Error
     */
    public function can_handle_ping(WP_REST_Request $request)
    {
        $limited = $this->sdk_endpoint_rate_limit('ping', 30, 300);

        if (is_wp_error($limited)) {
            return $limited;
        }

        $submitted_key = $this->env->sanitizeTextField($request->get_param('license_key') ?? '');
        $submitted_id  = $request->get_param('product_id') ?? '';

        $stored = $this->sdk->get_pingback_transient();

        if (
            false === $stored
            || ! \is_array($stored)
            || empty($stored['license_key'])
            || empty($stored['product_id'])
            || ! \is_string($stored['license_key'])
        ) {
            return $this->sdk_permission_error(
                'not_initialized',
                'License not initialized',
                503
            );
        }

        if ( ! hash_equals($stored['license_key'], $submitted_key)) {
            return $this->sdk_permission_error(
                'invalid_license',
                'Invalid or inactive license',
                403
            );
        }

        if ( ! self::validate_product_id((int) $stored['product_id'], $submitted_id)) {
            return $this->sdk_permission_error(
                'invalid_product',
                'Invalid Product',
                404
            );
        }

        return true;
    }

    /**
     * Permission callback for authenticated heartbeat requests.
     *
     * @since 0.14.0
     *
     * @param WP_REST_Request $request REST request.
     *
     * @return true|WP_Error
     */
    public function can_handle_heartbeat(WP_REST_Request $request)
    {
        $limited = $this->sdk_endpoint_rate_limit('heartbeat', 120, 300);

        if (is_wp_error($limited)) {
            return $limited;
        }

        $clock_skew_limit = 300;

        $timestamp_raw = $request->get_header('x-esl-timestamp');

        if (null === $timestamp_raw || '' === $timestamp_raw) {
            return $this->sdk_permission_error(
                'missing_timestamp',
                'X-ESL-Timestamp header is required',
                401
            );
        }

        if ( ! ctype_digit((string) $timestamp_raw)) {
            return $this->sdk_permission_error(
                'invalid_timestamp',
                'X-ESL-Timestamp must be a positive integer Unix timestamp',
                401
            );
        }

        $timestamp = (int) $timestamp_raw;

        if (abs($this->env->now() - $timestamp) > $clock_skew_limit) {
            return $this->sdk_permission_error(
                'stale_request',
                'Heartbeat request timestamp is outside the accepted window',
                401
            );
        }

        $signature = $request->get_header('x-esl-signature');

        if (null === $signature || '' === $signature) {
            return $this->sdk_permission_error(
                'missing_signature',
                'X-ESL-Signature header is required',
                401
            );
        }

        $license_data = $this->sdk->get_license_data();

        if (empty($license_data['license_key'])) {
            return $this->sdk_permission_error(
                'not_activated',
                'No license activated on this site',
                404
            );
        }

        $heartbeat_secret = $license_data['heartbeat_secret'] ?? '';

        if ('' === $heartbeat_secret) {
            return $this->sdk_permission_error(
                'no_heartbeat_secret',
                'No heartbeat secret stored; please reactivate your license',
                503
            );
        }

        $instance_id = $this->sdk->get_instance_id();
        $product_id  = (int) $this->sdk->get_product()['id'];

        $expected_signature = hash_hmac(
            'sha256',
            $timestamp . "\n" . $product_id . "\n" . $instance_id,
            $heartbeat_secret
        );

        if ( ! hash_equals($expected_signature, (string) $signature)) {
            return $this->sdk_permission_error(
                'invalid_signature',
                'Heartbeat signature verification failed',
                403
            );
        }

        $submitted_slug = $this->env->sanitizeTextField($request->get_param('product_slug') ?? '');
        $submitted_id   = $request->get_param('product_id') ?? '';

        if ('' === $submitted_slug) {
            return $this->sdk_permission_error(
                'missing_product_slug',
                'Product slug is required',
                400
            );
        }

        if ('' === (string) $submitted_id) {
            return $this->sdk_permission_error(
                'missing_product_id',
                'Product ID is required',
                400
            );
        }

        if ( ! hash_equals((string) $this->sdk->get_product()['slug'], $submitted_slug)) {
            return $this->sdk_permission_error(
                'invalid_product_slug',
                'Product slug does not match',
                403
            );
        }

        if ( ! hash_equals((string) $product_id, (string) ((int) $submitted_id))) {
            return $this->sdk_permission_error(
                'invalid_product',
                'Product ID does not match',
                403
            );
        }

        return true;
    }

    /**
     * Handle incoming pingback requests from the license server.
     *
     * CHANGED in v0.9.0: Now expects numeric product_id in body (not slug).
     *
     * @param WP_REST_Request $request The REST request
     *
     * @return WP_REST_Response
     */
    public function handle_ping(WP_REST_Request $request): WP_REST_Response
    {
        $submitted_key = $this->env->sanitizeTextField($request->get_param('license_key') ?? '');
        $submitted_id  = $request->get_param('product_id') ?? '';

        $stored = $this->sdk->get_pingback_transient();

        if (false === $stored || empty($stored)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'not_initialized',
                    'message' => 'License not initialized',
                ],
                503
            );
        }

        if (
            ! \is_array($stored)
            || empty($stored['license_key'])
            || empty($stored['product_id'])
            || ! \is_string($stored['license_key'])
        ) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'not_initialized',
                    'message' => 'License not initialized',
                ],
                503
            );
        }

        if ( ! hash_equals($stored['license_key'], $submitted_key)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_license',
                    'message' => 'Invalid or inactive license',
                ],
                403
            );
        }

        if ( ! self::validate_product_id((int) $stored['product_id'], $submitted_id)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_product',
                    'message' => 'Invalid Product',
                ],
                404
            );
        }

        return new WP_REST_Response([
            'ok'          => true,
            'code'        => 'valid',
            'status'      => 'valid', // Backward compatibility
            'product_id'  => (int) $stored['product_id'],
            'instance_id' => $this->sdk->get_instance_id(),
        ]);
    }

    /**
     * Handle incoming heartbeat requests from the license server.
     *
     * This endpoint allows the license server to verify that client sites
     * with activated licenses are still reachable and operational.
     *
     * PURPOSE:
     * - Confirm the licensed site is still online
     * - Detect abandoned or decommissioned installations
     * - Support license cleanup/reclamation workflows
     *
     * AUTHENTICATION (added v0.10.4):
     * The server must include two headers on every heartbeat request:
     *   X-ESL-Timestamp: <unix seconds>
     *   X-ESL-Signature: hex(HMAC-SHA256(timestamp . "\n" . product_id . "\n" . instance_id, heartbeat_secret))
     *
     * The heartbeat_secret is issued by the server during activation (response field
     * `heartbeat_secret`) and stored by the client alongside the license data. This
     * lets the server sign outbound requests without ever storing raw license keys.
     *
     * The timestamp must be within 300 s of the site clock.
     * Requests with an invalid or missing signature are rejected by can_handle_heartbeat()
     * before this handler is reached.
     *
     * NOTE: This is separate from handle_ping() which is used for domain
     * verification during activation/deactivation.
     *
     * @since 0.10.3
     *
     * @updated 0.10.4 - Added HMAC/timestamp authentication.
     * @updated 0.14.0 - Auth checks moved to can_handle_heartbeat(); handler is now
     *                   the final source of truth for the business response only.
     *
     * @param WP_REST_Request $request The REST request
     *
     * @return WP_REST_Response
     */
    public function handle_heartbeat(WP_REST_Request $request): WP_REST_Response
    {
        /**
         * Maximum clock skew (seconds) accepted between server timestamp and local clock.
         */
        $clock_skew_limit = 300;

        // 1. Validate timestamp header
        $timestamp_raw = $request->get_header('x-esl-timestamp');

        if (null === $timestamp_raw || '' === $timestamp_raw) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'missing_timestamp',
                    'message' => 'X-ESL-Timestamp header is required',
                ],
                401
            );
        }

        if ( ! ctype_digit((string) $timestamp_raw)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_timestamp',
                    'message' => 'X-ESL-Timestamp must be a positive integer Unix timestamp',
                ],
                401
            );
        }

        $timestamp = (int) $timestamp_raw;

        if (abs($this->env->now() - $timestamp) > $clock_skew_limit) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'stale_request',
                    'message' => 'Heartbeat request timestamp is outside the accepted window',
                ],
                401
            );
        }

        // 2. Validate signature header is present
        $signature = $request->get_header('x-esl-signature');

        if (null === $signature || '' === $signature) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'missing_signature',
                    'message' => 'X-ESL-Signature header is required',
                ],
                401
            );
        }

        // 3. Load and validate license data
        $license_data = $this->sdk->get_license_data();

        if (empty($license_data['license_key'])) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'not_activated',
                    'message' => 'No license activated on this site',
                ],
                404
            );
        }

        $heartbeat_secret = $license_data['heartbeat_secret'] ?? '';

        if ('' === $heartbeat_secret) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'no_heartbeat_secret',
                    'message' => 'No heartbeat secret stored; please reactivate your license',
                ],
                503
            );
        }

        // 4. Verify HMAC signature
        $instance_id = $this->sdk->get_instance_id();
        $product_id  = (int) $this->sdk->get_product()['id'];

        $expected_signature = hash_hmac(
            'sha256',
            $timestamp . "\n" . $product_id . "\n" . $instance_id,
            $heartbeat_secret
        );

        if ( ! hash_equals($expected_signature, $signature)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_signature',
                    'message' => 'Heartbeat signature verification failed',
                ],
                403
            );
        }

        // 5. Validate product slug and ID from request body
        $submitted_slug = $this->env->sanitizeTextField($request->get_param('product_slug') ?? '');
        $submitted_id   = $request->get_param('product_id') ?? '';

        if (empty($submitted_slug)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'missing_product_slug',
                    'message' => 'Product slug is required',
                ],
                400
            );
        }

        if (empty($submitted_id)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'missing_product_id',
                    'message' => 'Product ID is required',
                ],
                400
            );
        }

        if ( ! hash_equals($this->sdk->get_product()['slug'], $submitted_slug)) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_product_slug',
                    'message' => 'Product slug does not match',
                ],
                403
            );
        }

        if ( ! hash_equals((string) $product_id, (string) ((int) $submitted_id))) {
            return new WP_REST_Response(
                [
                    'ok'      => false,
                    'code'    => 'invalid_product',
                    'message' => 'Product ID does not match',
                ],
                403
            );
        }

        // 6. All checks passed.
        // NOTE: instance_id is intentionally omitted from the response.
        // The server already knows the instance_id from activation; echoing it
        // here would expose it to any party that can observe the response.
        return new WP_REST_Response([
            'ok'             => true,
            'code'           => 'healthy',
            'message'        => 'Site is operational',
            'product_id'     => $product_id,
            'license_status' => $license_data['status'] ?? 'unknown',
        ]);
    }

    /**
     * Lightweight standalone rate limiter for SDK public endpoints.
     *
     * @since 0.14.0
     *
     * @param string $endpoint     Endpoint bucket name.
     * @param int    $max_requests Maximum allowed requests in the window.
     * @param int    $window       Window duration in seconds.
     *
     * @return true|WP_Error
     */
    private function sdk_endpoint_rate_limit(string $endpoint, int $max_requests, int $window)
    {
        $ip = $this->env->remoteAddress();

        if ( ! \is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            $ip = 'unknown';
        }

        $key = '_esl_sdk_rl_' . hash(
            'sha256',
            $this->route_id . '|' . $endpoint . '|' . $ip
        );

        $data = $this->transientStorage->get($key);

        if (
            ! \is_array($data)
            || ! isset($data['count'], $data['expires_at'])
            || $this->env->now() >= (int) $data['expires_at']
        ) {
            $data = [
                'count'      => 0,
                'expires_at' => $this->env->now() + $window,
            ];
        }

        if ((int) $data['count'] >= $max_requests) {
            return $this->sdk_permission_error(
                'rate_limited',
                'Too many requests. Please wait and try again.',
                429,
                ['retry_after' => max(1, (int) $data['expires_at'] - $this->env->now())]
            );
        }

        $data['count'] = (int) $data['count'] + 1;

        $this->transientStorage->set(
            $key,
            $data,
            max(1, (int) $data['expires_at'] - $this->env->now())
        );

        return true;
    }

    /**
     * Build a REST permission WP_Error with a consistent shape.
     *
     * @since 0.14.0
     *
     * @param string $code    Error code.
     * @param string $message Human-readable error message.
     * @param int    $status  HTTP status code.
     * @param array  $extra   Additional error data merged into the data array.
     *
     * @return WP_Error
     */
    private function sdk_permission_error(string $code, string $message, int $status, array $extra = []): WP_Error
    {
        return new WP_Error(
            $code,
            $message,
            array_merge(['status' => $status], $extra)
        );
    }

    /**
     * Product IDs match when the submitted value casts to the stored integer.
     * Same rule as ESL's PingbackHelper::validateProductId().
     *
     * @param mixed $received Submitted product ID.
     */
    private static function validate_product_id(int $expected, $received): bool
    {
        return $expected === (int) $received;
    }
}
