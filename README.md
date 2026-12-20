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
- A store running **ESL 0.47.3** or newer. Earlier stores sign licenses in a format this SDK release doesn't accept.
- **[Composer](https://getcomposer.org/download/)** on your computer. It's only used while you develop; your customers don't need it.
- From the store owner:
  - the **store URL**, for example `https://store.example.com/`;
  - your product's **ID**, shown in the store's ESL Products admin;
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
    "require-dev": { "devuri/esl-license-sdk": "^0.3" },
    "scripts": { "sdk:sync": "esl-sdk install lib/esl" }
}
```

Composer updates the SDK within the version constraint in your `composer.json`. For example, `^0.2` allows 0.2.x releases but not 0.3. To move to a 0.3 release, change that constraint to `^0.3` first, then run the update. Use the constraint appropriate for the version Composer installed.

## Troubleshooting

| What you see | Why | What to do |
| --- | --- | --- |
| `ESL SDK: the "product_id" setting is required.` (or `"vendor"`, `"public_key"`) | That setting is missing or empty in `register()` | Add it. For the key, add `public_key_id` or `public_key` |
| `ESL SDK: set either "public_key" or "public_key_id", not both.` | Both are in `register()` | Keep one |
| `ESL SDK: "public_key_id" must be a bundled key ID such as "esl_pk_001" …` | The ID isn't written like a key ID | Copy the ID exactly as the store owner gave it: lowercase, with three or more digits |
| `ESL SDK: this SDK copy has no bundled public key "esl_pk_…" …` | Your `lib/esl/keys` doesn't have that key. The ID is wrong, or the key came in a newer SDK release | Check the ID, then [update the SDK](#updating-the-sdk) |
| `ESL SDK: the bundled public key "esl_pk_…" is not a valid RSA public key …` (or `could not be read`) | The key file in `lib/esl/keys` is damaged | Run `composer sdk:sync` to restore `lib/esl` |
| `ESL SDK: add an "Update URI" header to the plugin file, or pass "store_url".` | The SDK doesn't know where your store is | Add `Update URI` to the plugin header |
| Activation fails with *Could not verify this site* | During activation the store calls back to the site to confirm it's real. It couldn't reach the site | Test on a site the store can reach over the internet. A `localhost` site can't be reached |
| Activation fails with *invalid signed response* | The public key doesn't match the store's signing key, or the folder name doesn't match the product's slug | Check the key against the Diagnostics fingerprint, and check the slug |
| Activation fails with *must use HTTPS* | The store URL starts with `http://` | Use the store's `https://` address |
| No updates appear | WordPress checks for updates about twice a day | **Dashboard → Updates → Check again**. Also check that `Update URI` is your store's address and that the license is active |
| Composer cannot find the `esl-sdk` command | The development dependency isn't installed | If the SDK is already listed in `composer.json`, run `composer install --dev`. Otherwise, follow step 1 |
| Composer says it cannot update only some packages without a lock file | The project has no `composer.lock` yet | Run `composer update` to create one, then `composer sdk:sync` |
| The SDK installer says `refusing to replace lib/esl` | `lib/esl` contains files that aren't the SDK, or folders other than `keys` | Move your own files out of `lib/esl` |
