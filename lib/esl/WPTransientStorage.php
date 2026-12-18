<?php

/*
 * ESL License SDK.
 *
 * WordPress transient storage.
 *
 * Ported from ESL 0.39.0 (src/Adapters), trimmed to the methods the SDK uses.
 */

namespace ESL\SDK\V0_2_0;

\defined('ABSPATH') || exit;

final class WPTransientStorage implements TransientStorageInterface
{
    public function get(string $key)
    {
        return get_transient($key);
    }

    public function set(string $key, $value, int $expiration): bool
    {
        return set_transient($key, $value, $expiration);
    }

    public function delete(string $key): bool
    {
        return delete_transient($key);
    }
}
