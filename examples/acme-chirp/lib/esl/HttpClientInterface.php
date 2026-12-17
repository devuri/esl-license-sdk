<?php

/*
 * ESL License SDK.
 *
 * Boundary for outbound HTTP.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

interface HttpClientInterface
{
    /**
     * @return array{is_error: bool, error_message: ?string, code: int, body: string}
     */
    public function post(string $url, array $args = []): array;

    /**
     * @return array{is_error: bool, error_message: ?string, code: int, body: string}
     */
    public function get(string $url, array $args = []): array;

    /**
     * Download to a temporary file.
     *
     * @return array{is_error: bool, error_message: ?string, code: int, file: ?string}
     */
    public function download(string $url, array $args = []): array;
}
