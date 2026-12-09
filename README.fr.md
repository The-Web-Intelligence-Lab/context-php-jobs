# context-php-jobs

> Un wrapper PHP haut niveau autour du SDK officiel [Context.dev](https://context.dev) ([`context-dev/context-dev-php`](https://github.com/context-hub/context-dev-php)) pour extraire des offres d'emploi structurées depuis des sites web.

[English](README.md)

## Prérequis et installation

- PHP **8.1+**
- Une clé API Context.dev

Le dépôt GitHub est public, mais le package n'est pas encore publié sur
Packagist : l'installation courte avec `composer require vendor/package` n'est
pas encore disponible. Pour lancer le package depuis ses sources :

```bash
git clone https://github.com/The-Web-Intelligence-Lab/context-php-jobs.git
cd context-php-jobs
composer install
export CONTEXT_DEV_API_KEY="sk-..."
```

Le package installe automatiquement `context-dev/context-dev-php` et Guzzle.

## Compte Context.dev et tarifs

> **Limite du mode keyless :** le mode sans clé de Context.dev ne prend pas en
> charge l'extraction JSON structurée. Ce package nécessite un compte Context.dev
> (gratuit ou payant) et une clé API.

Le compte gratuit inclut actuellement 1 000 crédits par mois, sans carte
bancaire. Une extraction JSON réussie coûte actuellement 5 crédits par page.
Les offres et tarifs pouvant évoluer, consultez la
[page officielle des tarifs](https://www.context.dev/pricing), la
[documentation sur le mode keyless](https://docs.context.dev/keyless.md) et la
[documentation de l'API](https://docs.context.dev/).

[Créer un compte avec mon lien](https://link.context.dev/davis-jerry?discount=DAVIS25OFF) :
25 % de réduction pendant six mois.

**Remerciement :** Context.dev a fourni les crédits API utilisés pour le
développement et les tests dans le cadre de son programme ambassadeur.

## Démarrage rapide

```php
<?php

use WIL\ContextJobs\ContextJobsClient;
use WIL\ContextJobs\Export\DataExporter;

$client = new ContextJobsClient();
$jobs = $client->extractJobs('https://example.com/careers'); // Une page d'offres connue
$siteJobs = $client->extractJobsFromSite('https://www.emploi.cm/', maxPages: 10); // Map puis extraction

(new DataExporter())->toFile($jobs, 'jobs.csv');
(new DataExporter())->toFile($jobs, 'jobs.json');
```

`extractJobs()` renvoie une liste de tableaux associatifs contenant notamment
`title`, `company`, `location`, `description`, `date`, les champs de salaire et
`link`. Les champs absents du site ne sont pas inventés.

### Périmètre des URL

Le package n'est pas limité aux sites d'emploi listés plus bas et ne contient
pas d'adaptateurs propres à un site. `extractJobs()` accepte toute URL HTTP(S)
publique et analyse uniquement cette page. `extractJobsFromSite()` accepte
l'URL d'un site, demande à Context.dev de mapper les URL pertinentes, puis
extrait les offres sur jusqu'à `maxPages` pages mappées. La valeur par défaut
est 10 pages et le maximum 100. La recherche thématique par défaut peut être
remplacée ; `urlRegex` et `excludeUrlRegex` permettent de filtrer les URL.

La carte est un inventaire, pas une exploration exhaustive garantie : sans
sitemap, Context.dev peut ne trouver que les liens de la page d'accueil. Une
carte partielle déclenche un avertissement PHP. Vérifiez les résultats et
ajustez le thème de recherche, les filtres ou la limite selon le site.

La méthode de site effectue une extraction JSON par page mappée. Le mapping
coûte 1 crédit, ou 2 avec la recherche thématique ; chaque extraction structurée
coûte actuellement 5 crédits. Avec la recherche par défaut et 10 pages,
prévoyez jusqu'à 52 crédits par appel. Réduisez `maxPages` pour les essais.

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://www.emploi.cm/',
    maxPages: 5,
    search: "offres d'emploi, job listings, vacancies",
);
```

## Sécurité des URL et des exports

Le client accepte les URL HTTP(S) publiques et rejette les adresses privées,
locales ou réservées. Il est possible de restreindre les hôtes :

```php
$client = new ContextJobsClient(
    securityConfig: [
        'allowList' => ['careers.example.com'],
        'denyList' => ['blocked.example.com'],
    ],
);
```

La validation DNS est une défense en profondeur; l'API Context.dev effectue la
récupération de page à distance. Les résultats d'extraction sont nettoyés avant
d'être renvoyés. L'export CSV neutralise aussi les valeurs interprétables comme
formules. Pour limiter les écritures à un dossier :

```php
use WIL\ContextJobs\Export\DataExporter;
use WIL\ContextJobs\Security\ExportPathGuard;

$exporter = new DataExporter(new ExportPathGuard(__DIR__.'/exports'));
```

## Quotas et limitation de débit

Le client suit les crédits renvoyés par le SDK. Il émet un avertissement quand
le solde connu atteint 10 crédits ou moins et empêche les appels ultérieurs
lorsque le solde est épuisé. `blockOnLowQuota: true` permet de bloquer dès le
seuil d'avertissement. En cas de HTTP 429, `RateLimitedException` expose le
délai `Retry-After`; les appels suivants sont refusés jusqu'à son expiration.

```php
use WIL\ContextJobs\Exception\QuotaExceededException;
use WIL\ContextJobs\Exception\RateLimitedException;

try {
    $jobs = $client->extractJobs($url);
} catch (QuotaExceededException|RateLimitedException $e) {
    error_log($e->getMessage());
}

$remainingCredits = $client->getQuotaTracker()->remaining();
```

Consultez [SECURITY.md](SECURITY.md), [PRIVACY.md](PRIVACY.md) et
[CONTRIBUTING.md](CONTRIBUTING.md) pour les politiques du projet.

## Développement

```bash
composer install
composer test
composer coverage
composer lint
composer analyse
composer audit
```

Les tests ciblent PHP 8.1, 8.2 et 8.3. La couverture minimale des statements
est de 80 %.

## Vérifications en direct

Résultats de tests des champs effectués le 9 décembre 2026. Les résultats
varient selon l'URL et l'appel ; une description non vide n'est pas forcément
une description complète du poste :

| Site | Résultat | URL testée |
| ---- | -------- | ---------- |
| Indeed | 15 offres ; descriptions 15/15 ; salaires explicites 14/15 | `https://www.indeed.com/q-Software-Engineer-Remote-jobs.html` |
| Welcome to the Jungle | 20 offres ; descriptions 20/20, mais les deux premières ne contenaient que le contrat et le télétravail ; salaires explicites 12/20 | `https://www.welcometothejungle.com/fr/pages/emploi-fonction-publique` |
| Emploi.cm | 9 offres ; descriptions 9/9 ; salaires explicites 0/9 | `https://www.emploi.cm/` |
| LinkedIn | Context.dev Web Search a renvoyé 5 URL publiques d'offres individuelles pour `site:linkedin.com/jobs/view/ inurl:jobs/view "Software Engineer" "United States"` ; l'extraction des pages n'a pas été testée. Les résultats peuvent être périmés. | Résultats de recherche publics uniquement ; aucune page privée consultée. |

Le flux de mapping a également été testé sur Emploi.cm : 3 pages mappées ont
renvoyé 8 offres. L'API a marqué la carte comme partielle ; ce résultat ne
représente donc pas un décompte exhaustif du site. Les offres échantillonnées
contenaient une description et aucun salaire indiqué ; l'appel a consommé
17 crédits.

Un premier test de la page générique `/fr/jobs` de Welcome to the Jungle n'a
renvoyé aucune offre. Les deux salaires vérifiés sur la page catégorie
correspondaient aux montants affichés. Les autres montants n'ont pas été
vérifiés individuellement.

## Avertissement

Ce package est fourni **en l'état**, sans garantie d'aucune sorte, expresse ou implicite.

Les mainteneurs de Web Intelligence Lab ne sont **pas responsables** de l'usage qui en
est fait. L'utilisateur est seul responsable de la conformité de son utilisation avec :

- Les conditions d'utilisation des sites web ciblés.
- Les lois applicables sur la protection des données (RGPD, réglementations locales).
- La [politique d'utilisation acceptable de Context.dev](https://www.context.ai/acceptable-use).

Certains sites (par exemple LinkedIn) interdisent explicitement le scraping automatisé.
Ce package ne met pas en œuvre son propre contournement anti-bot ; la récupération des
pages est effectuée par Context.dev. Il n'encourage ni ne facilite aucune violation des
conditions de tiers.

En utilisant ce package, vous reconnaissez avoir pris connaissance des obligations
légales et contractuelles associées à vos sites cibles et vous vous engagez à les respecter.

## Licence

Apache-2.0 © Web Intelligence Lab
