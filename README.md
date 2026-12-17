# ESL License SDK

Licensing and automatic updates for WordPress plugins sold through an [Easy Software License](https://github.com/devuri/wp-easy-software-license) store.

## Add it to your plugin

**1. Add the SDK** to your plugin's `composer.json` as a development dependency, with a sync script:

```json
{
    "name": "acme/chirp",
    "require-dev": { "devuri/esl-license-sdk": "^1.0" },
    "scripts": { "sdk:sync": "esl-sdk install lib/esl" }
}
```

Then run:

```bash
composer update devuri/esl-license-sdk
composer sdk:sync
```

`sdk:sync` copies the SDK into your plugin's `lib/esl` folder and gives that copy your plugin's own namespace (from `name`), so it never clashes with another plugin's copy. Commit `lib/esl` and ship it with your plugin. Composer is only used while you develop: your plugin loads `lib/esl` itself and doesn't need `vendor/` for the SDK.

**2. Add your store** to the plugin header:

```php
/**
 * Plugin Name: Acme Chirp
 * Update URI:  https://store.example.com/
 */
```

**3. Register** in your main plugin file, behind a function with your plugin's prefix:

```php
function acme_chirp_license() {
    static $license;

    return $license ??= (require __DIR__ . '/lib/esl/init.php')->register(__FILE__, [
        'product_id' => 42,
        'vendor'     => 'acme',
        'public_key' => ACME_PUBLIC_KEY,
    ]);
}

acme_chirp_license();
```

Done. Your plugin now has a license page (linked from the Plugins screen), expiry notices, update notifications and verified update downloads.

The function registers the plugin once, while it loads, and leaves no global variables behind. Call it anywhere in your plugin to check the license:

```php
if (acme_chirp_license()->is_license_valid()) {
    // premium features
}
```

In a namespaced plugin, a plain `license()` function in your namespace works the same way.

[`examples/acme-chirp`](examples/acme-chirp) is a complete plugin.

## Settings

| Setting | Required | What it is |
| --- | --- | --- |
| `product_id` | yes | The product's ID in your ESL store |
| `vendor` | yes | A short name for you, such as `acme`. Your plugins share one site ID |
| `public_key` | yes | Your store's public signing key (PEM); licenses are verified with it |
| `store_url` | no | Only if your store's API is not at the `Update URI` |
| `heartbeat` | no | `true` to let the store check the site's health |
| `admin_notices` | no | `false` to turn off expiry notices, or `['expiry_warning_days' => 14]` |
| `account_url`, `support_url` | no | Help links on the license page; `null` hides one |

The plugin name and text domain come from the plugin header.

## Updating the SDK

Run the same two commands again, then release your plugin. Your code doesn't change.

## Requirements

PHP 8.1+, WordPress 5.8+ and an ESL store. Composer, during development only.
