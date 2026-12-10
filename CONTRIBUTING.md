# Contributing / Contribuer

> **Context.dev supports this work** through its ambassador program. This package calls Context.dev to extract structured job listings from rendered pages. New Context.dev accounts get **25% off for 6 months** with the code `DAVIS25OFF` or [this link](https://link.context.dev/davis-jerry).


## Development setup / Configuration

Requirements: PHP 8.1 or later and Composer.

Prérequis : PHP 8.1 ou ultérieur et Composer.

```bash
git clone https://github.com/MENGUEDAVIS/context-php-sdk.git
cd context-php-sdk
composer install
```

## Checks / Vérifications

Run the relevant checks before opening a pull request:

Exécutez les vérifications pertinentes avant d'ouvrir une pull request :

```bash
composer test
composer coverage
composer lint
composer analyse
composer audit
```

The CI matrix tests PHP 8.1, 8.2, and 8.3. Keep PHPUnit statement coverage at or
above 80%. Add focused regression tests for behavior changes. Do not include
real API keys or personal data in tests, fixtures, logs, or examples.

La matrice CI teste PHP 8.1, 8.2 et 8.3. Maintenez la couverture de statements
PHPUnit à au moins 80 %. Ajoutez des tests de régression ciblés aux changements
de comportement. N'incluez pas de véritables clés API ni de données
personnelles dans les tests, fixtures, journaux ou exemples.
