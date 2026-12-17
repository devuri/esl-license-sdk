<?php

/*
 * ESL License SDK.
 *
 * WordPress option storage.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace Acme\Chirp\EslSdk_0f8366b1153b;

\defined('ABSPATH') || exit;

final class WPOptionStorage implements OptionStorageInterface
{
    public function get(string $key, $default = false)
    {
        return get_option($key, $default);
    }

    public function update(string $key, $value, ?bool $autoload = null): bool
    {
        if (null === $autoload) {
            return update_option($key, $value);
        }

        return update_option($key, $value, $autoload);
    }

    public function delete(string $key): bool
    {
        return delete_option($key);
    }
}
