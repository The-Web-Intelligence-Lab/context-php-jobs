# Security Policy / Politique de sécurité

> **Context.dev supports this work** through its ambassador program. This package calls Context.dev to extract structured job listings from rendered pages. New Context.dev accounts get **25% off for 6 months** with the code `DAVIS25OFF` or [this link](https://link.context.dev/davis-jerry).


## Reporting a vulnerability / Signaler une vulnérabilité

Please do not publish exploitable details in a public issue. If private
vulnerability reporting is enabled for this repository, use GitHub's
**Security** tab to submit a report. Otherwise, contact a repository
maintainer privately.

Ne publiez pas les détails exploitables dans une issue publique. Si le
signalement privé est activé pour ce dépôt, utilisez l'onglet **Security** de
GitHub. Sinon, contactez un mainteneur en privé.

## Security measures / Mesures de sécurité

- `UrlValidator` accepts HTTP(S), rejects embedded credentials, checks host
  resolution, and blocks private, loopback, link-local, and reserved addresses.
- Host allow-lists and deny-lists can further restrict targets.
- `ContentSanitizer` removes control characters, redacts common API-key shapes,
  limits field length, and neutralizes spreadsheet formula prefixes.
- `DataExporter` checks file extensions, rejects traversal segments and
  existing symlink targets; `ExportPathGuard` can additionally confine writes
  to a configured directory.
- `QuotaTracker` records credit metadata and observes `Retry-After` backoff.

- `UrlValidator` accepte HTTP(S), rejette les identifiants intégrés à l'URL,
  vérifie la résolution de l'hôte et bloque les adresses privées, locales,
  link-local et réservées.
- Des listes d'autorisation et de refus peuvent restreindre les hôtes.
- `ContentSanitizer` retire les caractères de contrôle, masque des formats
  courants de clés API, limite la longueur des champs et neutralise les
  préfixes de formules de tableur.
- `DataExporter` vérifie les extensions, rejette les segments de traversée et
  les liens symboliques existants. `ExportPathGuard` peut aussi limiter les
  écritures à un dossier configuré.
- `QuotaTracker` suit les crédits et le délai `Retry-After`.

These controls are defense in depth, not a guarantee against DNS changes after
validation or filesystem races. The page fetch is performed by Context.dev;
review its [Acceptable Use Policy](https://www.context.ai/acceptable-use) and your target site's terms before use. `escapeHtml()`
only handles HTML output encoding; applications should still encode data for
the exact context where it is rendered.

Ces contrôles sont une défense en profondeur, pas une garantie contre les
changements DNS après validation ou les courses d'accès au système de fichiers.
La page est récupérée par Context.dev; vérifiez sa
[politique d'utilisation acceptable](https://www.context.ai/acceptable-use) ainsi
que les conditions du site cible. `escapeHtml()` ne couvre que l'encodage HTML : une
application doit toujours encoder les données pour leur contexte d'affichage.

## Dependencies / Dépendances

The CI workflow runs `composer audit`. Keep dependencies updated and report
vulnerabilities in this package or its dependency chain through the private
channel above.

La CI exécute `composer audit`. Maintenez les dépendances à jour et signalez
les vulnérabilités du package ou de ses dépendances par le canal privé indiqué
ci-dessus.

See [Acceptable Use](#acceptable-use) for intended and prohibited uses.
Consultez [Utilisation acceptable](#utilisation-acceptable) pour les usages prévus et interdits.

## Acceptable Use

This tool is intended for:

- Extracting publicly available job listings.
- Building RAG knowledge bases from public sources.
- Competitive intelligence on public pricing pages.
- Research and educational purposes.

This tool is **not** intended for:

- Scraping sites that explicitly prohibit it in their Terms of Service.
- Collecting personal data without a legal basis.
- Bypassing authentication or paywalls.
- High-volume requests that degrade target services.

Violations are the sole responsibility of the user.

## Utilisation acceptable

Cet outil est destiné aux usages suivants :

- Extraire des offres d'emploi accessibles au public.
- Construire des bases de connaissances RAG à partir de sources publiques.
- Analyser les tarifs publiés publiquement à des fins de veille concurrentielle.
- Effectuer des recherches et des activités pédagogiques.

Cet outil n'est **pas** destiné aux usages suivants :

- Extraire des données de sites qui l'interdisent explicitement dans leurs conditions d'utilisation.
- Collecter des données personnelles sans fondement juridique.
- Contourner une authentification ou un paywall.
- Envoyer un volume de requêtes qui dégrade les services ciblés.

L'utilisateur assume seul la responsabilité de tout usage non conforme.
