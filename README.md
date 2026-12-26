# ESL License SDK

Licensing and automatic updates for WordPress plugins sold through an [Easy Software License](https://github.com/devuri/wp-easy-software-license) (ESL) store.

Once added, your plugin gets:

- a **License** page where customers enter and activate their license key, linked from your plugin's row on the Plugins screen;
- admin notices when no key is entered, when the license is about to expire or has expired, and when the activation limit is reached;
- updates from your store in **Dashboard → Updates**, like any other plugin, downloaded only for valid licenses and checked for integrity before installing;
- one call to check whether the license is valid, so you can turn premium features on and off.

>  **Important** you can use the Basic WordPress Plugin tempate https://github.com/devuri/wp-basic-plugin

## Before you start

You need:

- **PHP 8.1** or newer and **WordPress 5.8** or newer.
- A store running **ESL 0.64.0** or newer, the release this SDK is tested against. Earlier stores identify products or sign licenses in ways this SDK release doesn't accept.
- **[Composer](https://getcomposer.org/download/)** on your computer. It's only used while you develop; your customers don't need it.
- From the store owner:
  - the **store URL**, for example `https://store.example.com/`;
  - the store's **public key ID**, such as `esl_pk_001`, if the SDK bundles the store's key; otherwise the **public key** itself, a block of text starting with `-----BEGIN PUBLIC KEY-----` (see [The store's public key](#the-stores-public-key)).

Your plugin's **folder name must match the product's slug in the store**. For example, a product with the slug `acme-chirp` lives in `wp-content/plugins/acme-chirp/`. If they differ, set [`slug`](#optional-settings).

## Add it to your plugin

### 1. Add the SDK

Open a terminal in your plugin's main folder and run:

```bash
composer require --dev devuri/esl-license-sdk
```

Composer downloads the SDK into `vendor/` and adds it to `require-dev`. If you don't already have a `composer.json` file, Composer creates one for you.

Open `composer.json`. If it doesn't have a `name`, add one, and add the `sdk:sync` script. Here is an example of a complete minimal file:

```json
{
    "name": "acme/chirp",
    "require-dev": { "devuri/esl-license-sdk": "^0.4" },
    "scripts": { "sdk:sync": "esl-sdk install lib/esl" }
}
```

Use your own company and plugin name (lowercase, with no spaces), or keep the name you already have. Keep the SDK version constraint that Composer wrote in `require-dev`; `^0.4` is only an example. If your project already has other settings or scripts, keep them and add `sdk:sync` to the existing `scripts` section.

Now copy the SDK into your plugin:

```bash
composer sdk:sync
```

You should now see `lib/esl/init.php` in your plugin folder. The sync command renames the SDK's internal PHP namespace based on your Composer package name, so your copy won't clash with another plugin's copy on the same site.

Commit `composer.json`, `composer.lock` and `lib/esl` with your plugin. Ship `lib/esl` with your plugin; you don't need to ship `vendor/` for the SDK. Don't edit the files in `lib/esl`; `composer sdk:sync` replaces them on every update.

### 2. Get your store's public key

The SDK uses the store's public key to check that licenses really come from your store.

Ask your store owner for the public key ID, for example `esl_pk_001`. You will use this ID in step 4. The SDK includes the matching public key in `lib/esl/keys`, so you don't need to paste a key into your plugin.

#### Using your own copy of the key (optional)

If the store owner gives you the key itself, or you prefer to keep it in your plugin, paste it into your main plugin file as a constant before the licensing initialization:

```php
const ACME_CHIRP_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA...
-----END PUBLIC KEY-----
PEM;
```

Replace the example with your store's complete public key. It's public, so it's fine to include in your plugin's code. Use your plugin's prefix in the name.

Use either the key ID or the public key, never both. If you have a bundled key ID, skip this optional example and continue to step 3.

### 3. Point the plugin header at your store

Add an `Update URI` line, set to your store URL, to the comment at the top of your main plugin file:

```php
/**
 * Plugin Name: Acme Chirp
 * Version:     1.0.0
 * Text Domain: acme-chirp
 * Requires at least: 5.8
 * Requires PHP: 8.1
 * Update URI:  https://store.example.com/
 */
```

`Update URI` keeps your plugin from being mistaken for a WordPress.org plugin and lets the SDK connect WordPress's update checks to your store. Replace the example URL with your store's HTTPS address. Without the `Update URI` header, the standard integration shown here won't offer updates from your store.

### 4. Register the plugin

Add this to your main plugin file, using your plugin's prefix in the function name. Replace the vendor and public key ID with your own values. The store knows your product by its slug, your plugin folder name, so there is no product ID to set:

```php
function acme_chirp_license() {
    static $license;

    return $license ??= (require __DIR__ . '/lib/esl/init.php')->register(__FILE__, [
        'vendor'        => 'acme',
        'public_key_id' => 'esl_pk_001',
    ]);
}

acme_chirp_license();
```

If you're [using your own copy of the key](#using-your-own-copy-of-the-key-optional), use `'public_key' => ACME_CHIRP_PUBLIC_KEY,` in place of the `public_key_id` line.

That's it. Go to **Plugins**, click **License** under your plugin, and activate a test key.

How it works:

- The first call loads the SDK and registers your plugin. The `acme_chirp_license();` line makes that happen while your plugin loads, which is when WordPress needs it.
- `static $license` remembers the result, and `??=` only runs the right-hand side while `$license` is still empty. Every later call returns the same object without registering again.
- Keeping it inside a function means your plugin adds no global variables.
- If a required setting is missing or invalid, `register()` throws an error with a message saying what to fix (see [Troubleshooting](#troubleshooting)). It never returns `null`.

[`examples/acme-chirp`](examples/acme-chirp) is a complete plugin set up this way. If you prefer using classes, see [Advanced integration: using a class](#advanced-integration-using-a-class) after the next section.

## Checking the license in your code

The SDK handles licensing and updates. Your plugin decides which features require a valid license. For example, use this check before enabling a premium feature:

```php
if (acme_chirp_license()->is_license_valid()) {
    // premium features
}
```

`is_license_valid()` is `true` only when all of these hold:

- a key is activated on this site, and the store confirms this site is activated;
- its status is `active`;
- it hasn't expired;
- the store's signature on it is valid for this site.

Copying the license data to another site, or editing it in the database, makes it invalid.

The SDK checks the license with the store whenever WordPress checks for plugin updates (about twice a day, and when you click **Check again** under **Dashboard → Updates**). If the customer has removed this site from their account in the store, the SDK removes the license from this site and `is_license_valid()` returns `false`. If the store can't be reached, nothing changes.

To show license details, `get_license_data()` returns an array with, among others:

| Key | Example | Meaning |
| --- | --- | --- |
| `license_key` | `ESL-AAAA-BBBB-CCCC` | The activated key, or `''` |
| `status` | `active` | As reported by the store: `active`, `expired`, `suspended`, … |
| `expires_at` | `2027-12-17 00:00:00` | Expiry date, or `''` for licenses that don't expire |
| `seat_limit` | `3` | How many sites the license allows, or `null` |
| `seats_used` | `1` | How many sites use it |

## Advanced integration: using a class

If your plugin is organized into classes, you can keep the licensing code in a dedicated class instead of using the function in step 4. Steps 1–3 stay the same. Use one approach or the other; don't register the plugin twice.

For example, your plugin might look like this:

```text
acme-chirp/
├── acme-chirp.php
├── includes/
│   └── class-license.php
└── lib/
    └── esl/
        └── init.php
```

Create `includes/class-license.php`:

```php
<?php

namespace Acme\Chirp;

defined('ABSPATH') || exit;

final class License
{
    private static $instance = null;

    private function __construct()
    {
    }

    public static function init(string $pluginFile)
    {
        return self::$instance ??= (
            require dirname($pluginFile) . '/lib/esl/init.php'
        )->register($pluginFile, [
            'vendor'        => 'acme',
            'public_key_id' => 'esl_pk_001',
        ]);
    }

    public static function get()
    {
        if (self::$instance === null) {
            throw new \LogicException('The license has not been initialized.');
        }

        return self::$instance;
    }
}
```

If you're [using your own copy of the key](#using-your-own-copy-of-the-key-optional), use `'public_key' => \ACME_CHIRP_PUBLIC_KEY,` in place of the `public_key_id` line.

Then load the class and initialize it in your main plugin file, `acme-chirp.php`, instead of adding the function from step 4:

```php
<?php
/**
 * Plugin Name: Acme Chirp
 * Version:     1.0.0
 * Text Domain: acme-chirp
 * Requires at least: 5.8
 * Requires PHP: 8.1
 * Update URI:  https://store.example.com/
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/class-license.php';

\Acme\Chirp\License::init(__FILE__);
```

Pass `__FILE__` from the main plugin file, not from the class file. The SDK needs the main plugin file to identify your plugin and read its headers. Call `init()` while your plugin loads, just as in step 4. Later calls to `init()` return the same object without registering again.

To check the license after initialization, use:

```php
if (\Acme\Chirp\License::get()->is_license_valid()) {
    // premium features
}
```

`License::get()` returns the registered object, so all the same license methods are available. It throws an error if you call it before `init()`.

## Settings

### Required settings

| Setting | Example | What it is | Where to get it |
| --- | --- | --- | --- |
| `vendor` | `'acme'` | A short, lowercase name for you as a seller. Use the same value in all your plugins | You choose it |
| `public_key_id` | `'esl_pk_001'` | The ID of the store's public key bundled with the SDK | The store owner |
| *or* `public_key` | `ACME_CHIRP_PUBLIC_KEY` | The store's public key itself (PEM) | See below |

Set exactly one of `public_key_id` and `public_key`. The product itself is named by its slug (your folder name, or [`slug`](#optional-settings)); there is no product ID setting.

### The store's public key

**Bundled keys.** Each key bundled with the SDK is a file in `lib/esl/keys` named after its ID: `lib/esl/keys/esl_pk_001.pem` is key `esl_pk_001`. The keys a release bundles are exactly the files in its `lib/esl/keys`, and the changelog says which release added each one. The SDK doesn't know which store a key belongs to; the store owner tells you which ID is theirs.

- IDs are `esl_pk_` followed by a number: three digits (`esl_pk_001` … `esl_pk_999`), then more as needed (`esl_pk_1000`).
- An ID always means the same key. A store with a new key gets a new ID, so an ID in your plugin never starts meaning a different key after an SDK update.
- The SDK uses only the key you name. It never picks a key for you, falls back to another key, or tries several.
- The key is read from your plugin's own `lib/esl/keys`. To use a key added in a newer SDK release, update the SDK (see [Updating the SDK](#updating-the-sdk)).

**Your own copy.** The store signs every license with a private key, saved in the store's `wp-config.php` as `ESL_SIGNING_PRIVATE_KEY`. The public key is the matching half. The store owner can save the private key to a file (for example `store-private.pem`) and derive the public key from it:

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
| `account_url` | Your store URL + `esl-account/licenses/`, the store's license portal | The "account" help link on the License page. `null` hides it | `'https://store.example.com/my-account/'` |
| `support_url` | None | A "support" help link on the License page, shown only when set | `'https://store.example.com/support/'` |
| `name` | The `Plugin Name` header | The plugin name shown in notices and on the License page | `'Acme Chirp Pro'` |
| `text_domain` | The `Text Domain` header, or else the plugin folder name | The text domain for the SDK's notices | `'acme-chirp'` |
| `slug` | The plugin folder name | Your product's slug in the store. Set it only if the folder name differs | `'acme-chirp'` |
| `update_uri` | The `Update URI` header | Overrides the header | `'https://store.example.com/'` |
| `option_key` | `{vendor}_{slug}_license`, for example `acme_acme_chirp_license` | The WordPress option the license is saved in. Only needed when moving an existing plugin that used another name | `'acme_chirp_license'` |

## Before releasing your plugin

- [ ] Run `composer sdk:sync` and include `lib/esl/` in the release ZIP.
- [ ] Check the product ID, vendor, public key ID (or public key), plugin slug and store URL.
- [ ] Install the ZIP on a clean WordPress site that your store can reach and activate a test license.
- [ ] Check that premium features are available with a valid license and that your plugin behaves as intended without one.
- [ ] Test deactivation, reactivation and renewal, and check what happens if the store is temporarily unavailable.
- [ ] Increase the version in your plugin header and test updating from an older version through **Dashboard → Updates**.

## Updating the SDK

If you're working on a fresh copy of an existing project with a `composer.lock` file, restore its development dependencies first:

```bash
composer install --dev
composer sdk:sync
```

When you want to upgrade the SDK to a newer version allowed by your `composer.json`, run:

```bash
composer update devuri/esl-license-sdk
composer sdk:sync
```

Your integration code doesn't need to change for this update. Commit the updated `composer.lock` and `lib/esl`, run through the release checklist, then release your plugin.

Composer updates the SDK within the version constraint in your `composer.json`. For example, `^0.4` allows 0.4.x releases but not 0.5. To move to a 0.5 release, change that constraint to `^0.5` first, then run the update. Use the constraint appropriate for the version Composer installed.

## Troubleshooting

| What you see | Why | What to do |
| --- | --- | --- |
| `ESL SDK: the "vendor" setting is required.` (or `"public_key"`) | That setting is missing or empty in `register()` | Add it. For the key, add `public_key_id` or `public_key` |
| `ESL SDK: products are identified by their slug: remove the "product_id" setting.` | `register()` has a `product_id` (or `id`) setting | Remove it. The store finds your product by its slug |
| `ESL SDK: set either "public_key" or "public_key_id", not both.` | Both are in `register()` | Keep one |
| `ESL SDK: "public_key_id" must be a bundled key ID such as "esl_pk_001" …` | The ID isn't written like a key ID | Copy the ID exactly as the store owner gave it: lowercase, with three or more digits |
| `ESL SDK: this SDK copy has no bundled public key "esl_pk_…" …` | Your `lib/esl/keys` doesn't have that key. The ID is wrong, or the key came in a newer SDK release | Check the ID, then [update the SDK](#updating-the-sdk) |
| `ESL SDK: the bundled public key "esl_pk_…" is not a valid RSA public key …` (or `could not be read`) | The key file in `lib/esl/keys` is damaged | Run `composer sdk:sync` to restore `lib/esl` |
| `ESL SDK: add an "Update URI" header to the plugin file, or pass "store_url".` | The SDK doesn't know where your store is | Add `Update URI` to the plugin header |
| Activation, a license refresh or an update fails with *Could not verify this site* or *Could not verify site ownership* | For a product that verifies sites, the store calls back to the site to confirm it's real before it activates, checks or deactivates a license, or authorizes an update. It couldn't reach the site | Test on a site the store can reach over the internet. A `localhost` site can't be reached. Check that nothing (a firewall, security plugin or login wall) blocks the site's `/wp-json/esl-client/v1/ping/` route |
| *Could not prepare license verification* | The site couldn't save the short-lived WordPress transient the store's call back checks, so nothing was sent | Check the site's database or object cache, then try again |
| Activation fails with *invalid signed response* | The public key doesn't match the store's signing key, or the folder name doesn't match the product's slug | Check the key against the Diagnostics fingerprint, and check the slug |
| Activation fails with *must use HTTPS* | The store URL starts with `http://` | Use the store's `https://` address |
| No updates appear | WordPress checks for updates about twice a day | **Dashboard → Updates → Check again**. Also check that `Update URI` is your store's address and that the license is active |
| Composer cannot find the `esl-sdk` command | The development dependency isn't installed | If the SDK is already listed in `composer.json`, run `composer install --dev`. Otherwise, follow step 1 |
| Composer says it cannot update only some packages without a lock file | The project has no `composer.lock` yet | Run `composer update` to create one, then `composer sdk:sync` |
| The SDK installer says `refusing to replace lib/esl` | `lib/esl` contains files that aren't the SDK, or folders other than `keys` | Move your own files out of `lib/esl` |
