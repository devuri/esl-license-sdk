# Maintaining the ESL License SDK

Internals for people who maintain the SDK. Plugin developers only need the [README](README.md).

The SDK is ported from the ESL plugin's own client (ESL 0.39.0), which remains the reference implementation. Server protocol, REST routes, stored data, RSA signature verification and package delivery are unchanged, and the test suite compares the SDK with ESL's client.

## All settings

| Key | Required | Meaning |
| --- | --- | --- |
| `product_id` | yes | Product ID shown in the ESL Products admin |
| `vendor` | yes | Vendor slug; a vendor's plugins share one site `instance_id` |
| `public_key` | yes | The store's RSA public key (PEM) used to verify signed licenses |
| `store_url` | no | Store URL; defaults to the `Update URI` header. Set it when the API is served from a different URL |
| `admin_notices` | no | `true` (default), `false`, or settings such as `['expiry_warning_days' => 14]` |
| `heartbeat` | no | `true` enables the heartbeat route (default `false`) |
| `cache_ttl` | no | Update-check cache lifetime in seconds (default 12 hours) |
| `account_url`, `support_url` | no | Help links; default `{store_url}/account/` and `/support/`; `null` hides them |
| `name`, `text_domain`, `slug`, `option_key`, `update_uri` | no | Override values derived from the plugin |

The plugin name, text domain and `Update URI` come from the plugin header; the slug and basename come from `__FILE__`. Storage names are derived exactly as ESL derives them, so a plugin that moves from ESL's bundled client to this SDK keeps its activations.

## How SDK copies coexist

Plugins never reference SDK classes: `init.php` loads them and returns the entry point.

- A copy installed with `esl-sdk install`, directly or through Composer, lives in the **plugin's own namespace**, so it never shares a class with another plugin.
- A copy taken as-is from a release keeps its **release namespace** (`ESL\SDK\V1_0_0` for 1.0.0). Plugins bundling different releases never share a class name; plugins bundling the same release load its classes once, and the copies are identical.
- The SDK defines no global functions, constants or classes.

Never ship a plugin built against an untagged SDK, and never edit a bundled copy.

To give a copy a namespace of its own, run the installer that comes with each release from the plugin's root:

```bash
php path/to/esl-license-sdk/bin/esl-sdk install lib/esl --namespace='Acme\Chirp\EslSdk'
```

Without `--namespace`, the namespace is derived from the plugin's composer.json name (`acme/chirp` → `Acme\Chirp\EslSdk_0f8366b1153b`; the suffix is the first 12 hex digits of the SHA-256 of the name, so names that read alike such as `chirp-pro` and `chirp_pro` stay distinct). The installer replaces only a directory that is empty or already holds an SDK copy, and refuses targets under `vendor/`.

## Composer details

Composer can fetch and version the SDK during development. It plays no part at runtime and is never required: an explicit `sdk:sync` maintenance command runs `esl-sdk install`, which copies the SDK into `lib/esl/`, and the plugin loads that copy through `lib/esl/init.php`, as the README shows.

```json
{
    "name": "acme/chirp",
    "require-dev": { "devuri/esl-license-sdk": "^1.0" },
    "scripts": {
        "sdk:sync": "esl-sdk install lib/esl"
    }
}
```

```bash
composer update devuri/esl-license-sdk   # fetch a new SDK release into vendor/
composer sdk:sync                    # copy it into lib/esl/
```

- `sdk:sync` is a command you run, not an install or update hook, so ordinary installs, including production installs with `composer install --no-dev`, never run it and never need the SDK.
- Commit `lib/esl/` and ship it with the plugin. Plugins never need Composer's `vendor/` directory for ESL: nothing of ESL is loaded from it. A plugin may still ship `vendor/` for its own, unrelated Composer dependencies.

## Structure

| File | Responsibility |
| --- | --- |
| `init.php` | Loads this copy's classes once and returns the entry point with `register()` |
| `LicenseSDK` | Configuration, registration, license storage, the site instance id, server requests, activation, status, deactivation, admin notices |
| `LicenseUpdater` | Update checks, the update details screen, package authorization and download integrity |
| `LicenseEndpoints` | The ping and heartbeat REST routes, their permission checks and rate limiting |
| `LicenseVerifier` | RSA-SHA256 verification of signed licenses (ESL's file, unchanged) |
| `LicensePage` | The license page and its form handling (ESL's ModernTemplate design). Form fields and the nonce action are scoped to the plugin, so a submission is handled only by the page that rendered it |
| `*Interface`, `WP*` | ESL's adapters: options, transients, HTTP, hooks and environment (including the clock and client address), with their WordPress implementations |

The business classes reach WordPress only through the adapters, so they are unit-tested with in-memory doubles. `LicensePage` is the WordPress UI layer and is verified on a real site.

## Tests

```bash
composer install
vendor/bin/phpunit
ESL_REFERENCE=/path/to/easy-software-license vendor/bin/phpunit
```

No WordPress installation, database, web server or ESL server is involved.

- **unit** — configuration derivation, registration wiring, licensing (requests, signed responses, failures), storage (instance id, existing ESL license state), RSA verification (including rejected EC and Ed25519 keys), updates, package authorization and integrity, ping and heartbeat permissions with a frozen clock, and release invariants. The doubles in `tests/Doubles` are ESL's own test doubles.
- **isolation** — plugins with SDK copies loaded together in a separate PHP process: copies of one release, other releases, plugin-namespaced copies and the example plugin; no global symbols; `init.php` outside WordPress; the `esl-sdk install` command.
- **reference** — with `ESL_REFERENCE` pointing at an ESL plugin checkout (with its Composer autoloader), every scenario runs against ESL's own client and the SDK; requests, stored data and results must be identical. Skipped otherwise.

`tests/Fixtures` holds RSA, EC and Ed25519 test keys and the license state ESL 0.39.0 stores after activation.

## Releasing a new SDK version

1. Make the change in `lib/esl/`.
2. Set `LicenseSDK::SDK_VERSION` and replace the release namespace (for example `V1_0_0` → `V1_0_1`) throughout `lib/` and `tests/`.
3. Run the tests; they fail if the namespace and version disagree.
4. Run `composer update devuri/esl-license-sdk && composer sdk:sync` in `examples/acme-chirp` so the example ships the new copy.
5. Tag the release (`v1.0.1`). Releases are immutable; a fix is a new version.

## Differences from ESL's bundled client

- License form field names and the nonce action carry a plugin-specific suffix (for example `esl_plugin_activate_wpdistro_acme_acme_chirp`), so neither SDK pages nor ESL's bundled pages act on each other's submissions.
- One license page design is included (ModernTemplate, the one ESL uses itself). The presenter, page interfaces, page factory and other templates are not part of the SDK.
- `register()` is split into `configure()` (pure derivation) and `apply()` (wiring); `init.php`'s `register()` adds the plugin-header step.
- The environment adapter also provides the clock and client address, so the endpoints are testable with a frozen clock. Unused adapter methods (`adminUrl()`, `TransientStorageInterface::put()`) were left out.
- The two calls to ESL's `esl_log_error()` (undefined outside ESL) write the same log line through the SDK. The `esl_error_logged` action is not fired.
- `PingbackHelper` is inlined; route IDs are unchanged.
