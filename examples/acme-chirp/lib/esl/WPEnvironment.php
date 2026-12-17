<?php

/*
 * ESL License SDK.
 *
 * WordPress environment.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

final class WPEnvironment implements EnvironmentInterface
{
    public function homeUrl(string $path = ''): string
    {
        return home_url($path);
    }

    public function currentTime(string $type)
    {
        return current_time($type);
    }

    public function now(): int
    {
        return time();
    }

    public function remoteAddress(): string
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

        return \is_string($address) ? $address : 'unknown';
    }

    public function sanitizeTextField(string $value): string
    {
        return sanitize_text_field($value);
    }

    public function sanitizeKey(string $key): string
    {
        return sanitize_key($key);
    }

    public function escHtml(string $value): string
    {
        return esc_html($value);
    }

    public function escUrl(string $url): string
    {
        return esc_url($url);
    }

    public function escAttr(string $value): string
    {
        return esc_attr($value);
    }

    public function wpKsesPost(string $value): string
    {
        return wp_kses_post($value);
    }

    public function getCurrentScreenId(): ?string
    {
        $screen = get_current_screen();

        if (null === $screen) {
            return null;
        }

        return $screen->id;
    }
}
