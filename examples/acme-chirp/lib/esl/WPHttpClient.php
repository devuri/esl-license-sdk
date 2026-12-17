<?php

/*
 * ESL License SDK.
 *
 * WordPress HTTP API.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

final class WPHttpClient implements HttpClientInterface
{
    public function post(string $url, array $args = []): array
    {
        return $this->normalizeResponse(wp_remote_post($url, $args));
    }

    public function get(string $url, array $args = []): array
    {
        return $this->normalizeResponse(wp_remote_get($url, $args));
    }

    public function download(string $url, array $args = []): array
    {
        if ( ! \function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $file = download_url($url, (int) ($args['timeout'] ?? 300));

        if (is_wp_error($file)) {
            return [
                'is_error'      => true,
                'error_message' => $file->get_error_message(),
                'code'          => 0,
                'file'          => null,
            ];
        }

        return [
            'is_error'      => false,
            'error_message' => null,
            'code'          => 200,
            'file'          => (string) $file,
        ];
    }

    /**
     * @param array|\WP_Error $response
     */
    private function normalizeResponse($response): array
    {
        if (is_wp_error($response)) {
            return [
                'is_error'      => true,
                'error_message' => $response->get_error_message(),
                'code'          => 0,
                'body'          => '',
            ];
        }

        return [
            'is_error'      => false,
            'error_message' => null,
            'code'          => (int) wp_remote_retrieve_response_code($response),
            'body'          => wp_remote_retrieve_body($response),
        ];
    }
}
