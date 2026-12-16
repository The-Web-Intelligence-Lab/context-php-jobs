# Changelog

Notable changes to this project are documented here.

## [0.4.1] - 2026-12-16
### Changed
- Update the development lock to Context.dev PHP SDK 2.61.0, keeping the existing Composer constraint.
- Adapt test fixtures to the new Changes, Network and Map cache metadata fields. No changes to the public extraction API.

## [0.4.0] - 2026-12-11

### Added

- Add a public CamerInd HTML/JSON-LD fallback for direct extraction failures
  and unexpected empty responses.
- Add injectable HTML fallback transport and tests for offer pages and listing
  page link discovery.
- Follow visible generic pagination links discovered in Context.dev Markdown,
  including `rel="next"`, translated next/previous labels, and common page URL
  patterns, within the configured `maxPages` budget.
- Add a generic pagination discovery strategy that normalizes relative URLs,
  removes fragments, deduplicates links, and supports Markdown and HTML anchor
  formats.

### Changed

- Treat `maxPages` as the total budget for mapped and pagination-discovered
  pages, rather than only the initial URL-map results.
- Prioritize the requested entry URL and first pagination page before later
  pages when Context.dev returns mapped URLs out of order.
- Request Markdown alongside structured JSON during site extraction so visible
  pagination can be discovered even when the model does not return pagination
  metadata.
- Clarify that the package has no closed list of supported job boards and that
  CamerInd/Phenix are reliability optimizations over the generic route.

### Fixed

- Prevent pagination links from leaving the mapped host or bypassing the
  package's public-URL validation.
- Remove PHPUnit's local no-coverage runner warning by keeping coverage output
  attached to the explicit `composer coverage` command.
- Fix PHP 8.5 deprecations in the test suite for `str_getcsv()` and
  `DATE_RFC7231`.

### Validation

- Add regression coverage for generic pagination traversal, link discovery,
  CamerInd JSON-LD extraction, and listing-page offer-link discovery.
- PHPUnit: 66 tests and 192 assertions pass locally.
- PHPStan: clean.
- Add a GitHub Actions release workflow that verifies tagged releases before
  publishing the GitHub Release automatically.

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
