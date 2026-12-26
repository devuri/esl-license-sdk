# Changelog

## [0.4.0](https://github.com/devuri/esl-license-sdk/compare/v0.3.0...v0.4.0) (2026-12-26)


### ⚠ BREAKING CHANGES

* register() no longer accepts product_id; products are named by their slug (plugin folder, or the slug setting). Requires an  ESL 0.64.0+ store. prepare_verification() and finish_verification() are removed. account_url and support_url defaults changed.

### Features

* match ESL 0.64.0: slug identity and domain-checked updates ([f88334e](https://github.com/devuri/esl-license-sdk/commit/f88334e265b723fabb58deac44af72052b0c058c))

## [0.3.0](https://github.com/devuri/esl-license-sdk/compare/v0.2.0...v0.3.0) (2026-12-20)


### ⚠ BREAKING CHANGES

* verify signed site activation and clear removed sites

### Features

* verify signed site activation and clear removed sites ([a7f2314](https://github.com/devuri/esl-license-sdk/commit/a7f2314ea362bb8d73ee763a757da995eb69bfbc))

## [0.2.0](https://github.com/devuri/esl-license-sdk/compare/v0.1.1...v0.2.0) (2026-12-18)


### ⚠ BREAKING CHANGES

* the SDK version is now 0.2.0 and its release namespace is ESL\SDK\V0_2_0. Plugins requiring devuri/esl-license-sdk "^1.0" must change the constraint to "^0.2", then run composer sdk:sync.

### Features

* bundle store public keys and resolve them by public_key_id ([9e9ec29](https://github.com/devuri/esl-license-sdk/commit/9e9ec29c96350a12b66e7efae0fdd79b3a2175f5))

## [0.1.1](https://github.com/devuri/esl-license-sdk/compare/v0.1.0...v0.1.1) (2026-12-17)


### Bug Fixes

* add esl-license-sdk name ([7f53710](https://github.com/devuri/esl-license-sdk/commit/7f53710321b8d98617edd259e7559c57471f0c67))
* add scripts ([3aeb82e](https://github.com/devuri/esl-license-sdk/commit/3aeb82e4ea2fe6dc2d4525adfabe94e0e53a66dc))
