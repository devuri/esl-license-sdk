# Acme Chirp — example plugin

A minimal plugin licensed and updated through the ESL SDK.

- `acme-chirp.php` loads the SDK and registers in two statements, and gates a `[acme_chirp]` shortcode on `is_license_valid()`.
- `lib/esl/` is the SDK copy the plugin ships and loads; `init.php` is its only entry point. It is in the plugin's own namespace (`Acme\Chirp\EslSdk_0f8366b1153b`, derived from the package name `acme/chirp`).
- `composer.json` is optional, development-time tooling: it lists `devuri/esl-license-sdk` under `require-dev` and defines `composer sdk:sync`, which copies the SDK into `lib/esl` after `composer update devuri/esl-license-sdk`. Nothing runs on `composer install`. The plugin never loads anything from `vendor/` and does not ship it for ESL. The repository entry points at this repo's root for local use.

To try it on a WordPress site, set `STORE_PUBLIC_KEY`, the product ID, the vendor and `Update URI` to your ESL store's values, then install the folder as a plugin.
