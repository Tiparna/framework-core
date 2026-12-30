# Changelog

All notable changes to `tiparna/framework-core` are documented in this file. Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versioning follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Pending entries live in the monorepo's [`changelog/core/`](https://github.com/tiparna/framework/tree/trunk/changelog/core) — add via `composer changelog:add core`. Aggregate them into a release as its [`CONTRIBUTING.md`](https://github.com/tiparna/framework/blob/trunk/CONTRIBUTING.md) describes.

## 2.0.0 - 2026-12-30
### Added
- Add `AbstractResult` with its outcomes `Success` and `Failure`, for an operation whose caller branches on why it failed.

### Changed
- Complete rewrite. The package holds the plugin kernel and boot boundary, admin notices, asset registration, capability grants, migrations and uninstall, over its infrastructure for caching, locking, logging, scheduling and storage.
