<?php

/*
 * ESL License SDK.
 *
 * Boundary for site environment: URLs, time, request origin, sanitizing and escaping.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

interface EnvironmentInterface
{
    public function homeUrl(string $path = ''): string;

    /**
     * WordPress current_time(): 'mysql', 'timestamp' or a date format, in site time.
     *
     * @return int|string
     */
    public function currentTime(string $type);

    /**
     * Current Unix timestamp (UTC), as time() returns it.
     */
    public function now(): int;

    /**
     * The request's REMOTE_ADDR, or 'unknown'. Callers validate it.
     */
    public function remoteAddress(): string;

    public function sanitizeTextField(string $value): string;

    public function sanitizeKey(string $key): string;

    public function escHtml(string $value): string;

    public function escUrl(string $url): string;

    public function escAttr(string $value): string;

    public function wpKsesPost(string $value): string;

    public function getCurrentScreenId(): ?string;
}
