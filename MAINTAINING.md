# Maintaining the ESL License SDK

Internals for people who maintain the SDK. Plugin developers only need the [README](README.md).

The SDK is ported from the ESL plugin's own client, which remains the reference implementation for the server protocol. SDK 0.4.0 matches the protocol of ESL 0.64.0: products named by slug only, REST routes and route IDs (`md5('esl-route|' . slug)`), stored data, RSA signature verification (the signed fields are `status|expires_at|instance_id|product_slug|is_activated`), the heartbeat signature (`HMAC-SHA256(timestamp\nproduct_slug\ninstance_id)`), the domain check and package delivery. The test suite compares the SDK with ESL's client.

**Domain check.** For a product in domain verification mode the store calls the site's ping route before it answers `/license/activate`, `/license/check`, `/license/deactivate` and `/package/authorize` (`LicenseSDK::DOMAIN_CHECKED_ENDPOINTS`). The route answers only while the pingback credential is stored. `post()` stores it for exactly those requests, for at most `PINGBACK_TTL` (300 s), and clears it when the request returns, whatever the outcome; if it can't be stored, nothing is sent and the result is `verification_unavailable`. No caller sets or clears it. Update installs go through `authorize_package()`. The reference tests hold the list, the lifetime and the ping address equal to ESL's, and ESL's own tests hold its list equal to the store routes.

## All settings

| Key | Required | Meaning |
| --- | --- | --- |
| `vendor` | yes | Vendor slug; a vendor's plugins share one site `instance_id` |
| `public_key_id` | one of these two | ID of a key bundled in `lib/esl/keys` (`esl_pk_001`). `init.php` resolves it to that file's PEM, sets `public_key` and drops `public_key_id` before calling `LicenseSDK::register_plugin()` |
| `public_key` | one of these two | The store's RSA public key (PEM) used to verify signed licenses. Setting both is an error; setting neither gives the existing `"public_key" setting is required` error |
| `store_url` | no | Store URL; defaults to the `Update URI` header. Set it when the API is served from a different URL |
| `admin_notices` | no | `true` (default), `false`, or settings such as `['expiry_warning_days' => 14]` |
| `heartbeat` | no | `true` enables the heartbeat route (default `false`) |
| `cache_ttl` | no | Update-check cache lifetime in seconds (default 12 hours) |
| `account_url` | no | Help link; default `{store_url}/esl-account/licenses/` (the store's license portal); `null` hides it |
| `support_url` | no | Help link; no default, shown only when set |
| `name`, `text_domain`, `slug`, `option_key`, `update_uri` | no | Override values derived from the plugin |

The plugin name, text domain and `Update URI` come from the plugin header; the slug and basename come from `__FILE__`. The slug is the product's identity on the store; a `product_id` or `id` setting, or an `id` override to `configure()`, is refused. Storage names are derived exactly as ESL derives them, so a plugin that moves from ESL's bundled client to this SDK keeps its activations.

## How SDK copies coexist

Plugins never reference SDK classes: `init.php` loads them and returns the entry point.

- A copy installed with `esl-sdk install`, directly or through Composer, lives in the **plugin's own namespace**, so it never shares a class with another plugin.
- A copy taken as-is from a release keeps its **release namespace** (`ESL\SDK\V0_4_0` for 0.4.0). Plugins bundling different releases never share a class name; plugins bundling the same release load its classes once, and the copies are identical.
- The SDK defines no global functions, constants or classes.

Never ship a plugin built against an untagged SDK, and never edit a bundled copy.

To give a copy a namespace of its own, run the installer that comes with each release from the plugin's root:

```bash
php path/to/esl-license-sdk/bin/esl-sdk install lib/esl --namespace='Acme\Chirp\EslSdk'
```

Without `--namespace`, the namespace is derived from the plugin's composer.json name (`acme/chirp` → `Acme\Chirp\EslSdk_0f8366b1153b`; the suffix is the first 12 hex digits of the SHA-256 of the name, so names that read alike such as `chirp-pro` and `chirp_pro` stay distinct). The installer copies `lib/esl/keys` unchanged and rewrites the namespace in the PHP files only. It replaces only a directory that is empty or already holds an SDK copy (files, plus a `keys` directory holding files), and refuses targets under `vendor/`. It checks the whole copy before removing anything.

## Composer details

Composer can fetch and version the SDK during development. It plays no part at runtime and is never required: an explicit `sdk:sync` maintenance command runs `esl-sdk install`, which copies the SDK into `lib/esl/`, and the plugin loads that copy through `lib/esl/init.php`, as the README shows.

```json
{
    "name": "acme/chirp",
    "require-dev": { "devuri/esl-license-sdk": "^0.4" },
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
| `init.php` | Loads this copy's classes once and returns the entry point with `register()`, which resolves `public_key_id` from its own directory |
| `BundledPublicKeys` | Validates a key ID, reads `keys/esl_pk_NNN.pem` from the given SDK copy's directory, and checks it is one RSA public key of at least 2048 bits. No list of keys: the files are the collection |
| `keys/esl_pk_NNN.pem` | Bundled store public keys, one per file, named by permanent ID. Data only. `keys` is the only subdirectory of `lib/esl` |
| `LicenseSDK` | Configuration, registration, license storage, the site instance id, server requests, activation, status, deactivation, admin notices |
| `LicenseUpdater` | Update checks, the update details screen, package authorization and download integrity |
| `LicenseEndpoints` | The ping and heartbeat REST routes, their permission checks and rate limiting |
| `LicenseVerifier` | RSA-SHA256 verification of signed licenses (ESL's file, unchanged) |
| `LicensePage` | The license page and its form handling (ESL's ModernTemplate design). Form fields and the nonce action are scoped to the plugin, so a submission is handled only by the page that rendered it |
| `*Interface`, `WP*` | ESL's adapters: options, transients, HTTP, hooks and environment (including the clock and client address), with their WordPress implementations |

The business classes reach WordPress only through the adapters, so they are unit-tested with in-memory doubles. `LicensePage` is the WordPress UI layer and is verified on a real site.

## Bundled public keys

`lib/esl/keys/esl_pk_NNN.pem` files let plugins write `'public_key_id' => 'esl_pk_001'` instead of pasting the store's PEM. This is a convenience only. The PEM that `public_key_id` resolves to reaches `LicenseSDK` and `LicenseVerifier` exactly as a pasted `public_key` would; signing, verification, payloads and the server are unchanged.

### Adding a key

Adding a key is a data-only change: no PHP, resolver, installer or test changes.

1. **Obtain the public key** from the store owner. Check you have the right one: compare its SHA-256 fingerprint, `openssl pkey -pubin -in key.pem -outform DER | openssl dgst -sha256`, with the one the store owner reads from their store. Only add genuine keys the store owner has approved, never a private key.
2. **Assign the next unused ID.** Take the highest number ever used, in any release, plus one. List the IDs in this checkout with `ls lib/esl/keys`, and check `git log --all --oneline -- lib/esl/keys` for any removed ones.
3. **Save it as `lib/esl/keys/<key-id>.pem`**, for example `lib/esl/keys/esl_pk_002.pem`. The file must hold exactly one `-----BEGIN PUBLIC KEY-----` block (an RSA key of 2048 bits or more) and nothing else.
4. **Commit the file** with a message that names the ID, for example `feat: bundle public key esl_pk_002`. The changelog then records which release added each key.
5. **Run the standard release process** ([Releasing a new SDK version](#releasing-a-new-sdk-version)). The key file is step 1 there. Until step 4, syncing the example plugin, the test that checks the example's copy fails, as it does for any change in `lib/esl`.

Which store a key belongs to is recorded outside the SDK. Don't put store, company or environment names in IDs, files or commit messages.

### Rules

- **IDs are permanent.** An ID always names the same key. Never edit, replace or reuse a key file. A store with a new key gets a new ID, and plugins move to it when they choose to.
- **Formats.** `esl_pk_` and three digits, zero-padded (`esl_pk_001` … `esl_pk_999`), then four or more digits with no leading zero (`esl_pk_1000`). No other spellings are accepted, so each number has exactly one ID.
- **No defaults.** The SDK never chooses, falls back to or tries other keys.
- **Removing a key breaks the plugins that use it** as soon as they update the SDK. Treat it as a breaking change for those plugins.

### What the tests check

The tests find the bundled keys themselves, so a new key file needs no new test:

- `lib/esl` holds only PHP files and the `keys` directory, and `keys` holds only correctly named `esl_pk_NNN.pem` files;
- every key file is one RSA public key of at least 2048 bits, with no private key material, and resolves to the same configuration as passing its PEM directly;
- no key is bundled under two IDs;
- every key file in any release tag is unchanged in the working tree. This uses the git history, so it needs the tags (`git fetch --tags`) and is skipped in an exported package.

Each SDK copy resolves keys from its own `keys` directory (`init.php` passes its `__DIR__`), even when copies of one release share their classes.

## Tests

```bash
composer install
vendor/bin/phpunit
ESL_REFERENCE=/path/to/easy-software-license vendor/bin/phpunit
```

No WordPress installation, database, web server or ESL server is involved.

- **unit** — configuration derivation, bundled public keys (`public_key_id` resolution and rejection, and the shipped key files), registration wiring, licensing (requests, signed responses, failures), storage (instance id, existing ESL license state), RSA verification (including rejected EC and Ed25519 keys), updates, package authorization and integrity, the domain-check credential held by `post()` (`DomainCheckTest`), ping and heartbeat permissions with a frozen clock, and release invariants. The doubles in `tests/Doubles` are ESL's own test doubles.
- **isolation** — plugins with SDK copies loaded together in a separate PHP process: copies of one release, other releases, plugin-namespaced copies and the example plugin, including plugins that register with `public_key_id` from copies bundling different keys; no global symbols; `init.php` outside WordPress; the `esl-sdk install` command, including bundled key files.
- **reference** — with `ESL_REFERENCE` pointing at an ESL plugin checkout (with its Composer autoloader), every scenario runs against ESL's own client and the SDK; requests, stored data and results must be identical. Skipped otherwise.

`tests/Fixtures` holds RSA, EC and Ed25519 test keys and the license state ESL's own client stores after activation (`esl-activated-options.json`; the reference tests check it is still what ESL stores).

## Releasing a new SDK version

Versions and tags come from release-please, from the commit messages merged to `main`. The SDK's versions start at 0.1.0. While they are below 1.0 (see `release-please-config.json`):

- `fix:` and `feat:` give a patch release (0.4.0 → 0.4.1);
- a breaking change, `feat!:` or a `BREAKING CHANGE:` footer, gives a minor release (0.4.0 → 0.5.0).

`LicenseSDK::SDK_VERSION` and the release namespace are in the code, and release-please doesn't change them. They must equal the version release-please is about to release:

1. Make the change in `lib/esl/` (a code change, or a new key file; see [Adding a key](#adding-a-key)).
2. Set `LicenseSDK::SDK_VERSION` to the next version, and replace the release namespace to match (for example `V0_4_0` → `V0_4_1`) throughout `lib/` and `tests/`. Do this in the change itself or on release-please's release PR, before that PR is merged.
3. Run the tests; they fail if the namespace and version disagree.
4. Update the example: set the version in the path repository in `examples/acme-chirp/composer.json` to the new version, then run `php ../../bin/esl-sdk install lib/esl` in `examples/acme-chirp`.
5. Merge release-please's release PR. It tags the release (`v0.4.1`) and writes the changelog. Releases are immutable; a fix is a new version.

Every release needs a new release namespace, even one that only adds a key file. Plugins bundling different releases must never share a class name.

## Differences from ESL's bundled client

- License form field names and the nonce action carry a plugin-specific suffix (for example `esl_plugin_activate_wpdistro_acme_acme_chirp`), so neither SDK pages nor ESL's bundled pages act on each other's submissions.
- One license page design is included (ModernTemplate, the one ESL uses itself). The presenter, page interfaces, page factory and other templates are not part of the SDK.
- `register()` is split into `configure()` (pure derivation) and `apply()` (wiring); `init.php`'s `register()` adds the plugin-header step.
- The environment adapter also provides the clock and client address, so the endpoints are testable with a frozen clock. Unused adapter methods (`adminUrl()`, `TransientStorageInterface::put()`) were left out.
- The two calls to ESL's `esl_log_error()` (undefined outside ESL) write the same log line through the SDK. The `esl_error_logged` action is not fired.
- `PingbackHelper` is inlined as `LicenseSDK::route_id_for()`; route IDs are ESL's.
- `refresh_license_status()` is public because `LicenseUpdater` calls it at the start of each update check; in ESL's client it is private.
- `LicenseVerifier.php` is ESL's file with the namespace changed; the reference tests compare the two.
- The error message map uses the server's `esl_rate_limited` code and has messages for `activation_failed`, `deactivation_failed`, `server_config_error` and `product_configuration_error`. The unused `rate_limited` and `activation_locked` entries are gone.
