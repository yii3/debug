# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.1 Under development

## 0.2.0 December 14, 2026

- feat: capture console commands in the built-in panel; update `debug-core` and `ui-awesome` for PHP `8.6`.
- fix: redact server header copies, confine mail files, retain log data only while capturing, harden console and mail lifecycle, fix navigator links.
- fix!: deny debugger access and capture for an empty IP allowlist.
- fix!: list `CONSOLE`-verb web requests as web requests, redact console exceptions with the host policy; share helpers with `debug-core`.

## 0.1.3 December 4, 2026

- fix: serve debugger pages and build their URLs on the application base URL (`Subfolder` URI prefix or `@baseUrl` alias) for subfolder apps.
- docs: add the middleware and logger integration example and the subfolder setup to `README.md`.

## 0.1.2 October 30, 2026

- docs: integrate Yii3 Debug into the hosted API reference and complete PHPDoc descriptions.

## 0.1.1 October 29, 2026

- docs: align guides and integration skill with stable 0.1 installation and verified container wiring.
- chore: remove unused dependencies from `composer.json` and delete `scaffold-lock.json`.

## 0.1.0 October 28, 2026

- feat: initial development release.
