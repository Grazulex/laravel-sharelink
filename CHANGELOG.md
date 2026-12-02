# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed
- Route resources now accept `route` and `parameters` as aliases of the canonical `name` and `params` keys, so the README "Route Sharing" example no longer throws `Route resource must have a non-empty "name" key.` Aliases are normalized to the canonical keys before storage; existing `name`/`params` usage is unchanged (#12).
- README examples now use the canonical `name`/`params` keys and hour-based `expiresIn()` values (#12).

## [v1.10.0] - 2026-12-02

### Security

- The revoke and extend management endpoints now require authorization. A configured `sharelink.management.gate` decides; without a gate, only the authenticated user recorded as the link creator (`created_by`) may manage a link, and every other request gets 403. See [GHSA-9qr5-99hp-7hqm](https://github.com/Grazulex/laravel-sharelink/security/advisories/GHSA-9qr5-99hp-7hqm).
- Every ranged request now counts against an active `max_downloads` limit, and click and download counters are consumed with a single conditional update, so limits can no longer be exceeded with Range requests or concurrent requests. See [GHSA-76xh-g4x6-rpg5](https://github.com/Grazulex/laravel-sharelink/security/advisories/GHSA-76xh-g4x6-rpg5).
- IP filters now match IPv6 addresses and CIDR blocks; an invalid mask no longer causes a 500 error for every visitor.

### Fixed

- Range responses send exactly the requested bytes (the length was computed with `mb_strlen` on binary data).
- A non-string `password` parameter is treated as invalid instead of failing with a 500 error.

### Upgrade notes

- If you call the management endpoints without a gate, make sure the caller is authenticated as the link creator, or define `sharelink.management.gate`.
- On a link limited in downloads, a resumed (Range) download counts as one more download.

## [v1.4.2] - 2026-11-03

### Fixed
- Restore the `php` `^8.4` and `illuminate/support` `^12.0|^13.0` constraints. Merging #13, opened against an older `composer.json`, had reverted them to `^8.3` and `^11.0|^12.0|^13.0` in v1.4.1, re-allowing PHP 8.3 and Laravel 11, both dropped earlier (v1.4.0 and v1.3.0).

## [v1.4.1] - 2026-11-02

### Changed
- Dev dependencies updated: Pint `^1.32`, Pest `^3.8|^4.7`, Pest Laravel plugin `^3.2|^4.1`, Larastan `^3.13`, Rector `^2.8`, `doctrine/dbal` `^4.5`.
- `nesbot/carbon` now requires `^3.15`; `symfony/yaml` now accepts `^7.4|^8.1`.

## [v1.4.0] - 2026-10-08

### Changed
- **Minimum PHP version is now 8.4**: PHP 8.3 is no longer supported (#17)
- CI test matrix now runs PHP 8.4 and 8.5 (#17)
- `docker-compose.yml` development container now uses PHP 8.4 (#17)
- Rector configuration updated for Rector 2.x (the removed `strictBooleans` prepared set was breaking `vendor/bin/rector`); Rector applied to `src/`.
- GitHub Actions bumped: `actions/checkout` v4 -> v5, `softprops/action-gh-release` v1 -> v2.

### Removed
- Duplicate `Code Quality` workflow (superseded by the `Code Style` and `Static Analysis` workflows).

## [v1.3.0] - 2026-09-17

### Added
- Laravel 13 support (`illuminate/support` `^12.0|^13.0`, `orchestra/testbench` `^10.0|^11.0`).
- Dedicated `Code Style` (Pint) and `Static Analysis` (PHPStan) GitHub Actions workflows.

### Changed
- Minimum PHP version is now 8.3 (explicitly enforced across the CI matrix).
- Development dependencies updated: Pest `^3.8|^4.0`, Pest Laravel plugin `^3.2|^4.0`, Pint `^1.24`.
- CI test matrix now covers PHP 8.3 / 8.4 with Laravel 12 / 13 (prefer-lowest and prefer-stable).
- Release workflow validates the package against Laravel 13.

### Removed
- Laravel 11 support (end of life).

## [v1.2.0] - 2025-10-13

### Fixed
- `ShareLink::create()` now accepts array resources (#7).

## [v1.1.0] - 2025-08-20

### Changed
- Documentation and repository housekeeping.

## [v1.0.0] - 2025-08-08

### Added
- Initial release: temporary share links for files, routes and model previews with expiration, click limits, password protection, rate limiting, IP filtering, signed URLs, burn-after-reading, auditing and Artisan commands.

[v1.4.2]: https://github.com/Grazulex/laravel-sharelink/compare/v1.4.1...v1.4.2
[v1.4.1]: https://github.com/Grazulex/laravel-sharelink/compare/v1.4.0...v1.4.1
[v1.4.0]: https://github.com/Grazulex/laravel-sharelink/compare/v1.3.0...v1.4.0
[v1.3.0]: https://github.com/Grazulex/laravel-sharelink/compare/V1.2.0...v1.3.0
[v1.2.0]: https://github.com/Grazulex/laravel-sharelink/compare/v1.1.0...V1.2.0
[v1.1.0]: https://github.com/Grazulex/laravel-sharelink/compare/v1.0.0...v1.1.0
[v1.0.0]: https://github.com/Grazulex/laravel-sharelink/releases/tag/v1.0.0
