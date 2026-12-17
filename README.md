# ESL License SDK

Licensing and automatic updates for WordPress plugins sold through an [Easy Software License](https://github.com/devuri/wp-easy-software-license) (ESL) store.

Once added, your plugin gets:

- a **License** page where customers enter and activate their license key, linked from your plugin's row on the Plugins screen;
- admin notices when no key is entered, when the license is about to expire or has expired, and when the activation limit is reached;
- updates from your store in **Dashboard → Updates**, like any other plugin, downloaded only for valid licenses and checked for integrity before installing;
- one call to check whether the license is valid, so you can turn premium features on and off.

## Before you start

You need:

- **PHP 8.1** or newer and **WordPress 5.8** or newer.
- **[Composer](https://getcomposer.org/download/)** on your computer. It's only used while you develop; your customers don't need it.
- From the store owner:
  - the **store URL**, for example `https://store.example.com/`;
  - your product's **ID**, shown in the store's ESL Products admin;
  - the store's **public key**, a block of text starting with `-----BEGIN PUBLIC KEY-----` (see [Settings](#settings)).

Your plugin's **folder name must match the product's slug in the store**. For example, a product with the slug `acme-chirp` lives in `wp-content/plugins/acme-chirp/`. If they differ, set [`slug`](#optional-settings).

## Add it to your plugin

### 1. Add the SDK

Add these lines to your plugin's `composer.json`. If your plugin doesn't have one yet, create the file in your plugin's main folder with exactly this content, changing `name`:

```json
{
    "name": "acme/chirp",
    "require-dev": { "devuri/esl-license-sdk": "^1.0" },
    "scripts": { "sdk:sync": "esl-sdk install lib/esl" }
}
```

`name` is `your-company/your-plugin`, lowercase, with no spaces. It's used to give the SDK copy a namespace of its own (see below).

Then run these two commands in your plugin's folder:

```bash
composer update devuri/esl-license-sdk
composer sdk:sync
```

The first downloads the SDK into `vendor/`. The second copies it into your plugin's `lib/esl` folder and renames its internal namespace so it's unique to your plugin. That way your copy never clashes with another plugin's copy of the SDK on the same site.

Commit `lib/esl` with your plugin and ship it. Don't edit the files in it; `composer sdk:sync` replaces them on every update. Your plugin loads the SDK from `lib/esl`, so you don't need to ship `vendor/` for the SDK.

### 2. Add your store's public key

Paste the public key into your main plugin file as a constant:

```php
const ACME_CHIRP_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA...
-----END PUBLIC KEY-----
PEM;
```

It's public, so it's fine to include in your plugin's code. Use your plugin's prefix in the name, as WordPress recommends.

### 3. Point the plugin header at your store

Add an `Update URI` line, set to your store URL, to the comment at the top of your main plugin file:

```php
/**
 * Plugin Name: Acme Chirp
 * Version:     1.0.0
 * Text Domain: acme-chirp
 * Update URI:  https://store.example.com/
 */
```

`Update URI` tells WordPress that updates for this plugin come from your store, not from WordPress.org. Without it, WordPress won't offer your updates.

### 4. Register the plugin

Add this to your main plugin file, using your plugin's prefix in the function name:

```php
function acme_chirp_license() {
    static $license;

    return $license ??= (require __DIR__ . '/lib/esl/init.php')->register(__FILE__, [
        'product_id' => 42,
        'vendor'     => 'acme',
        'public_key' => ACME_CHIRP_PUBLIC_KEY,
    ]);
}

acme_chirp_license();
```

How it works:

- The first call loads the SDK and registers your plugin. The `acme_chirp_license();` line makes that happen while your plugin loads, which is when WordPress needs it.
- `static $license` remembers the result, and `??=` only runs the right-hand side while `$license` is still empty. Every later call returns the same object without registering again.
- Keeping it inside a function means your plugin adds no global variables.
- If a required setting is missing or invalid, `register()` throws an error with a message saying what to fix (see [Troubleshooting](#troubleshooting)). It never returns `null`.

That's it. Go to **Plugins**, click **License** under your plugin, and activate a test key.

[`examples/acme-chirp`](examples/acme-chirp) is a complete plugin set up this way.

## Checking the license in your code

```php
if (acme_chirp_license()->is_license_valid()) {
    // premium features
}
```

`is_license_valid()` is `true` only when all of these hold:

- a key is activated on this site;
- its status is `active`;
- it hasn't expired;
- the store's signature on it is valid for this site.

Copying the license data to another site, or editing it in the database, makes it invalid.

To show license details, `get_license_data()` returns an array with, among others:

| Key | Example | Meaning |
| --- | --- | --- |
| `license_key` | `ESL-AAAA-BBBB-CCCC` | The activated key, or `''` |
| `status` | `active` | As reported by the store: `active`, `expired`, `suspended`, … |
| `expires_at` | `2027-12-17 00:00:00` | Expiry date, or `''` for licenses that don't expire |
| `seat_limit` | `3` | How many sites the license allows, or `null` |
| `seats_used` | `1` | How many sites use it |

## Settings

### Required settings

| Setting | Example | What it is | Where to get it |
| --- | --- | --- | --- |
| `product_id` | `42` | Your product's ID in the store | The store's ESL Products admin |
| `vendor` | `'acme'` | A short, lowercase name for you as a seller. Use the same value in all your plugins | You choose it |
| `public_key` | `ACME_CHIRP_PUBLIC_KEY` | The store's public key; the SDK uses it to check that licenses really come from your store | See below |

**The public key.** The store signs every license with a private key, saved in the store's `wp-config.php` as `ESL_SIGNING_PRIVATE_KEY`. The public key is the matching half. The store owner can save the private key to a file (for example `store-private.pem`) and derive the public key from it:

```bash
openssl rsa -in store-private.pem -pubout
```

The output is the public key to paste into your plugin. One public key is used for every product sold from the same store. Never put the private key in a plugin.

> **Don't change `vendor` after release.** Licenses are stored on your customers' sites under names built from `vendor` and the plugin folder name. Changing either makes existing customers activate again.

### Optional settings

| Setting | Default | What it does | Example |
| --- | --- | --- | --- |
| `store_url` | The `Update URI` header | Where the store's licensing API is. Only needed if it isn't at your `Update URI`. Must use `https://` | `'https://api.example.com/'` |
| `heartbeat` | `false` | Lets the store check, on a schedule, that the plugin is still installed and licensed on the site | `true` |
| `admin_notices` | `true` | License notices in the WordPress admin. `false` turns them off. An array changes them: `expiry_warning_days` (default `30`) is how many days before expiry the warning starts; `screens` (default: all) limits them to certain admin screens | `['expiry_warning_days' => 14]` |
| `cache_ttl` | `43200` (12 hours) | How long, in seconds, to remember the store's answer to "is there an update?" | `3600` |
| `account_url` | Your store URL + `account/` | The "account" help link on the License page. `null` hides it | `'https://store.example.com/my-account/'` |
| `support_url` | Your store URL + `support/` | The "support" help link on the License page. `null` hides it | `null` |
| `name` | The `Plugin Name` header | The plugin name shown in notices and on the License page | `'Acme Chirp Pro'` |
| `text_domain` | The `Text Domain` header, or else the plugin folder name | The text domain for the SDK's notices | `'acme-chirp'` |
| `slug` | The plugin folder name | Your product's slug in the store. Set it only if the folder name differs | `'acme-chirp'` |
| `update_uri` | The `Update URI` header | Overrides the header | `'https://store.example.com/'` |
| `option_key` | `{vendor}_{slug}_license`, for example `acme_acme_chirp_license` | The WordPress option the license is saved in. Only needed when moving an existing plugin that used another name | `'acme_chirp_license'` |

## Updating the SDK

Run the same two commands again, then release your plugin:

```bash
composer update devuri/esl-license-sdk
composer sdk:sync
```

Your code doesn't change.

## Troubleshooting

| What you see | Why | What to do |
| --- | --- | --- |
| `ESL SDK: the "product_id" setting is required.` (or `"vendor"`, `"public_key"`) | That setting is missing or empty in `register()` | Add it |
| `ESL SDK: add an "Update URI" header to the plugin file, or pass "store_url".` | The SDK doesn't know where your store is | Add `Update URI` to the plugin header |
| Activation fails with *Could not verify this site* | During activation the store calls back to the site to confirm it's real. It couldn't reach the site | Test on a site the store can reach over the internet. A `localhost` site can't be reached |
| Activation fails with *invalid signed response* | The public key doesn't match the store's signing key, or the folder name doesn't match the product's slug | Check the key against the Diagnostics fingerprint, and check the slug |
| Activation fails with *must use HTTPS* | The store URL starts with `http://` | Use the store's `https://` address |
| No updates appear | WordPress checks for updates about twice a day | **Dashboard → Updates → Check again**. Also check that `Update URI` is your store's address and that the license is active |
| `composer sdk:sync` fails because the `esl-sdk` command isn't found | The SDK isn't downloaded yet | Run `composer update devuri/esl-license-sdk` first |
| `composer sdk:sync` says `refusing to replace lib/esl` | `lib/esl` contains files that aren't the SDK | Move your own files out of `lib/esl` |

