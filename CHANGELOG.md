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
