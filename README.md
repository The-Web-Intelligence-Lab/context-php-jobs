# context-php-jobs

> A high-level PHP wrapper around the official [Context.dev](https://context.dev) PHP SDK ([`context-dev/context-dev-php`](https://github.com/context-hub/context-dev-php)) for extracting **structured job listings** from any website — no headless browser, no proxies, no anti-bot wrangling.

[Français](README.fr.md)

Scraping job boards is painful: JavaScript rendering, Cloudflare, rate limits, rotating proxies… Context.dev handles all of that **server-side**. You pass a URL and a JSON Schema, and get clean, typed data back. This package wraps that SDK with an opinionated, jobs-focused API:

```php
$jobs = (new ContextJobsClient())->extractJobs('https://weworkremotely.com/categories/remote-back-end-programming-jobs');
```

## Requirements

- PHP **8.1+**
- A Context.dev API key ([context.dev](https://context.dev))

## Installation

Install the package from Packagist:

```bash
composer require web-intelligence-lab/context-php-jobs
```

To run the package from source instead:

```bash
git clone https://github.com/The-Web-Intelligence-Lab/context-php-jobs.git
cd context-php-jobs
composer install
```

> The package depends on the stable `context-dev/context-dev-php` (`^2.53`)
> release and `guzzlehttp/guzzle` (`^7.0`), which Composer installs automatically.

## Configuration

The client reads your API key from the `CONTEXT_DEV_API_KEY` environment variable (same convention as the official SDK):

```bash
export CONTEXT_DEV_API_KEY="sk-..."
```

Alternatively, inject a pre-configured SDK client:

```php
use ContextDev\Client;
use WIL\ContextJobs\ContextJobsClient;

$client = new ContextJobsClient(sdk: new Client(apiKey: 'sk-...'));
```

## Context.dev account and pricing

> **Keyless limitation:** Context.dev's keyless mode does not support
> structured JSON extraction. This package requires a Context.dev account
> (Free or paid) and an API key.

The Free plan currently includes 1,000 credits per month and does not require
a credit card. A successful JSON extraction currently costs 5 credits per
page. Plans and pricing may change; see the
[official pricing](https://www.context.dev/pricing),
[keyless documentation](https://docs.context.dev/keyless.md), and
[API documentation](https://docs.context.dev/).

[Create an account with my referral link](https://link.context.dev/davis-jerry?discount=DAVIS25OFF):
25% off for six months.

**Acknowledgement:** Context.dev provided the API credits used for development
and testing through its Ambassador Program.

You can restrict target hosts with `allowList` and `denyList`. By default, the
client permits public HTTP(S) hosts and rejects private or reserved addresses:

```php
$client = new ContextJobsClient(
    securityConfig: [
        'allowList' => [], // Empty means any public host.
        'denyList' => ['blocked-domain.example'],
    ],
);
```

## Quick start

```php
<?php

use WIL\ContextJobs\ContextJobsClient;
use WIL\ContextJobs\Export\DataExporter;

$client   = new ContextJobsClient(); // reads CONTEXT_DEV_API_KEY
$jobs     = $client->extractJobs(url: 'https://example.com/careers'); // one known listings page
$siteJobs = $client->extractJobsFromSite(url: 'https://www.emploi.cm/', maxPages: 10); // map, then scrape
$exporter = new DataExporter();

// $jobs is a list of associative arrays:
// [
//   ['title' => 'Senior Backend Engineer', 'company' => 'Acme', 'location' => 'Remote (EU)',
//    'description' => '...', 'date' => '2026-12-01', 'salary_min' => 100000,
//    'salary_max' => 130000, 'salary_currency' => 'USD', 'salary_period' => 'year',
//    'link' => 'https://example.com/jobs/42'],
//   ...
// ]

$exporter->toFile($jobs, 'jobs.csv');   // CSV with header + UTF-8 BOM (Excel-friendly)
$exporter->toFile($jobs, 'jobs.json');  // pretty-printed JSON
$exporter->toFile($siteJobs, 'site-jobs.json');
```

Extracted fields are sanitized before they are returned. CSV export also
neutralizes spreadsheet formulas and validates output paths. To constrain
exports to one directory, configure a path guard:

```php
use WIL\ContextJobs\Export\DataExporter;
use WIL\ContextJobs\Security\ExportPathGuard;

$exporter = new DataExporter(new ExportPathGuard(__DIR__.'/exports'));
```

Job results also include application metadata when the source exposes it:
`application_method`, `application_email`, `application_email_subject`,
`application_email_body`, `application_instructions`, and `application_url`.
For Phenix job-detail pages, the package reads the first-party application
route and inspects its redirect without following it. This resolves job-specific
`mailto:` details or records an external HTTP(S) destination; it never submits
an application or opens an email client. General site contact addresses are
not treated as job application recipients.

### Structure changes and resilience

Generic extraction relies on Context.dev's schema-guided JSON output rather
than brittle selectors. A site may change its HTML and still return the same
job fields when the page content remains understandable. The package validates
the response, preserves successful fields, and either returns an empty list
with a warning or raises `ExtractionFailedException` for malformed responses;
it does not silently fabricate missing data.

Use `scrape()` with `includeMarkdown: true`, `waitFor`, and `maxAgeMs: 0` to
inspect a changed page. The returned response exposes Context.dev page metadata
and Markdown; the SDK also supports HTML, screenshots, and custom `parse`
rules, but those formats are not currently exposed by this wrapper. Custom
`parse` rules can be useful when a stable CSS structure exists, but JSON Schema
is the preferred fallback because it describes the fields semantically instead
of depending on a specific DOM layout.

Direct integrations such as CamerInd and Phenix are optional optimizations for
known public contracts, not a list of supported sites. CamerInd additionally
has a public HTML/JSON-LD fallback: after a direct extraction failure or empty
response, the client can read server-rendered offer pages and follow public
offer links. Its user-agent is explicit and configurable; the fallback does
not bypass authentication or impersonate a search crawler.

### Input scope

The package has no closed list of supported job boards. `extractJobs()`
accepts any public HTTP(S) URL and analyzes only that page.
`extractJobsFromSite()` normally asks Context.dev to map relevant URLs, then
extracts jobs from up to `maxPages` pages. The default is 10 pages; the maximum
is 100. While extracting a page, the package also follows visible pagination
URLs returned by Context.dev (`next_page_url` / `pagination_urls`) until this
same budget is reached. Its default topic search can be replaced, and
`urlRegex` / `excludeUrlRegex` can narrow the URLs. Site-specific providers are
used only when they provide a more reliable public extraction path; the
generic Context.dev route remains available for every public site.

### CamerInd search and offer pages

CamerInd renders its search results in JavaScript and exposes the public job
data through its application API. The package uses that API directly instead of
scraping the page shell with Context.dev. If that route changes or returns no
data, the public HTML/JSON-LD fallback handles server-rendered offer pages and
offer links. This works for both a search URL and an individual offer URL:

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://www.camerind.com/search?q=ingenieur%20reseaux',
    maxPages: 10, // Maximum number of offers returned for CamerInd.
);

$offer = $client->extractJobsFromSite(
    url: 'https://www.camerind.com/offres/ingenieur-reseaux-et-transmission-a006d308-8dad-4b6d-8613-549d2313cbd2',
    maxPages: 1,
);
```

The provider reads the query from `q` (or `search`) in the URL; otherwise, it
uses the `search` argument. With neither, it returns recent results. It fetches
CamerInd's public anonymous API key from the public homepage at runtime; no
private key or user session is used. CamerInd requests do not consume
Context.dev credits. Returned records include the offer link and available
company, location, description, salary, deadline, sector, experience,
education, employment type, and skills. Missing source data stays `null` or an
empty skills list. Context.dev-only options such as `schema`, `instructions`,
`waitFor`, `maxAgeMs`, URL filters, and mapping fallback do not apply to this
provider; its API requests are made live.

Mapping is an inventory, not a guaranteed exhaustive crawl: if a site has no
sitemap, Context.dev may only find links from its homepage. A partial map emits
a PHP warning. Check the returned results and tune the topic, URL filters, or
page limit for each site.

For JavaScript-rendered listings, `waitFor` accepts a delay in milliseconds or
a CSS selector, and `maxAgeMs: 0` forces a fresh fetch. These options cannot fix
a server route that returns a home/fallback page for a job URL. If no jobs are
extracted, the package emits a warning recommending that you inspect the page
title, headings, and Markdown. A canonical URL alone may still echo the
requested URL even when the site rendered its home/fallback page.

The site method performs one structured JSON+Markdown scrape per discovered
page. Mapping costs 1 credit, or 2 when topic search is enabled; each structured
extraction currently costs 5 credits. With the default topic search and 10
pages, budget up to 52 credits per call. Set a smaller `maxPages` when testing.

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://www.emploi.cm/',
    maxPages: 5,
    search: "offres d'emploi, job listings, vacancies",
);
```

For Phenix job pages, the default topic search may select `/external-apply`
URLs. Exclude those and limit the mapping to job-detail paths:

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://emploi.phenixdor.tech',
    maxPages: 2,
    urlRegex: '/fr/jobs/',
    excludeUrlRegex: '/external-apply',
    maxAgeMs: 0,
);
```

To diagnose an empty result from a specific URL, inspect the canonical URL
and raw Markdown returned by Context.dev:

```php
$response = $client->scrape(
    url: 'https://example.com/jobs/known-offer',
    includeMarkdown: true,
    maxAgeMs: 0,
);

var_dump($response->metadata->title ?? null);
var_dump($response->metadata->headings ?? []);
var_dump($response->metadata->canonicalURL ?? null);
echo $response->markdown->data ?? '';
```

### Quota and rate limits

The client tracks credit metadata from successful responses. A low-balance
warning is emitted at the default threshold of 10 credits. Requests are blocked
once the known balance is exhausted; set `blockOnLowQuota: true` to block at the
warning threshold as well. A `Retry-After` header on a 429 response is exposed
through `RateLimitedException` and subsequent calls are held off until it
expires:

```php
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;

try {
    $jobs = $client->extractJobs($url);
} catch (QuotaExceededException $e) {
    error_log(sprintf('Credits remaining: %s', $e->creditsRemaining ?? 'unknown'));
} catch (RateLimitedException $e) {
    error_log(sprintf('Retry after %s seconds', $e->retryAfterSeconds ?? 'unknown'));
}

$remainingCredits = $client->getQuotaTracker()->remaining();
```

### Custom schema

`extractJobs()` accepts any JSON Schema describing a top-level object with a `jobs` array (see `ContextJobsClient::DEFAULT_JOB_SCHEMA` as a starting point):

```php
$jobs = $client->extractJobs(
    url: 'https://example.com/careers',
    schema: [
        'type' => 'object',
        'properties' => [
            'jobs' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title'       => ['type' => 'string'],
                        'salary_min'  => ['type' => ['number', 'null']],
                        'seniority'   => ['type' => ['string', 'null']],
                    ],
                    'required' => ['title'],
                ],
            ],
        ],
        'required' => ['jobs'],
    ],
    instructions: 'Only keep engineering roles based in Europe.',
);
```

### Raw response access

Need the page Markdown or metadata too? Use the lower-level `scrape()`:

```php
$response = $client->scrape(url: 'https://example.com/careers', includeMarkdown: true);

echo $response->markdown->data;
$jobs = ContextJobsClient::parseJobsFrom($response, url: 'https://example.com/careers');
```

## Running the example

```bash
export CONTEXT_DEV_API_KEY="sk-..."
php examples/scrape_jobs.php "https://weworkremotely.com/categories/remote-back-end-programming-jobs"
# → writes ./jobs.csv (pass a second argument ending in .json to export JSON instead)
```

## Error handling

All package errors extend `WIL\ContextJobs\Exception\ContextJobsException`:

| Exception                  | When                                                        |
| -------------------------- | ----------------------------------------------------------- |
| `InvalidUrlException`      | The URL is not a valid `http(s)` URL.                       |
| `QuotaExceededException`   | The last known credit balance cannot cover another request. |
| `RateLimitedException`     | The API returned HTTP 429; includes the parsed retry delay. |
| `ExtractionFailedException`| The API call failed (`ContextDev\Core\Exceptions\APIException` — auth, timeout, non-429 status errors…) or the JSON output could not be produced. The original SDK exception is preserved via `getPrevious()`. |

```php
use ContextDev\Core\Exceptions\APIException;
use WIL\ContextJobs\Exception\ExtractionFailedException;

try {
    $jobs = $client->extractJobs($url);
} catch (ExtractionFailedException $e) {
    $cause = $e->getPrevious(); // instanceof APIException when the API itself failed
    error_log($e->getMessage());
}
```

## Compatibilité

Le package est conçu pour les sites publics contenant des offres d’emploi, sans
liste fermée de domaines supportés. Context.dev fournit l’extraction sémantique
générique ; le routeur complète cette extraction avec la pagination visible,
les liens SSR/Markdown et les adaptateurs spécifiques lorsqu’une intégration
directe est nécessaire.

Les résultats peuvent varier selon l’accessibilité publique du site, son rendu
JavaScript, ses protections et la qualité des liens de pagination exposés. Le
package signale les cartes partielles et les extractions vides au lieu de
présenter un résultat comme exhaustif sans preuve.

Always review the target site's Terms of Service and applicable laws (e.g. GDPR
for personal data) before scraping, and keep request rates reasonable.

## Development

```bash
composer install
composer test
composer coverage
composer lint
composer analyse
composer audit
```

See [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md), and
[PRIVACY.md](PRIVACY.md) for project policies.

## Releases

Releases are published automatically when a semantic-version tag is pushed:

```bash
git tag -a v0.5.0 -m "v0.5.0"
git push origin v0.5.0
```

The release workflow runs the test matrix, coverage, PHPStan, PHP-CS-Fixer, and
the dependency audit before creating the GitHub Release. To publish updates to
Packagist automatically, configure the repository webhook in Packagist once:
`Settings > Webhooks > Add webhook`, using the Packagist GitHub webhook URL and
the repository's Packagist package configuration. Packagist then refreshes the
package when the GitHub tag is created.

## Disclaimer

This package is provided **as-is**, without warranty of any kind, express or implied.

The maintainers of Web Intelligence Lab are **not responsible** for how this tool is
used. Users are solely responsible for ensuring that their use complies with:

- The Terms of Service of any website they scrape.
- Applicable data protection laws (GDPR, local regulations).
- [Context.dev's Acceptable Use Policy](https://www.context.ai/acceptable-use).

Some websites (e.g., LinkedIn) explicitly prohibit automated scraping. This package
does not implement its own anti-bot bypass; page fetching is performed by Context.dev.
It does not encourage or facilitate violations of third-party terms.

By using this package, you acknowledge that you have reviewed and will respect the
legal and contractual obligations associated with your target sites.

## License

Apache-2.0 © Web Intelligence Lab
