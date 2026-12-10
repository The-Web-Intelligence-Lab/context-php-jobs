# Changelog

Notable changes to this project are documented here.

## [0.3.0] - 2026-12-10

### Added

- Add application method, email recipient, prefilled email subject and body,
  application instructions, and destination URL to extracted job records.
- Resolve Phenix job application redirects to identify job-specific `mailto:`
  destinations or external application URLs without following the redirect.
- Document application metadata extraction in English and French.

### Safety

- Restrict Phenix enrichment to HTTPS job-detail pages on
  `emploi.phenixdor.tech` and same-host application routes.
- Do not follow email or external-site redirects, submit applications, or treat
  general website contact addresses as job application recipients.

## [0.2.0] - 2026-12-10

### Added

- Add built-in CamerInd search and direct offer extraction through its public
  API, preserving canonical offer links without consuming Context.dev credits.
- Return additional job fields when available: employment type, sector,
  deadline, required experience, education level, and skills.
- Add Context.dev scrape controls for rendering waits and cache freshness,
  plus a fallback to unfiltered URL mapping.
- Update the English and French setup guides.

### Fixed

- Handle SDK responses that omit optional metadata fields.

### Validation

- PHPUnit: 53 tests passed with 2 existing deprecation notices.
- PHPStan and PHP-CS-Fixer: clean.

## [0.1.2] - 2026-12-10

### Fixed

- Handle Context.dev responses that omit optional fields such as `partial` and
  `keyMetadata` in both URL mapping and scrape responses.
- Add regression tests for optional SDK response fields.

## [0.1.1] - 2026-12-09

### Fixed

- Require the stable `context-dev/context-dev-php` SDK (`^2.53`) instead of
  `dev-main`, so Composer installs succeed with the default stable
  minimum-stability.
- Update the English and French installation instructions.

## [0.1.0] - 2026-12-09

### Added

- Initial release with single-page structured job extraction and site URL
  mapping for multi-page extraction.
- Add quota safeguards and English/French documentation.
