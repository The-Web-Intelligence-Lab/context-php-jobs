# context-php-jobs

> Un wrapper PHP haut niveau autour du SDK officiel [Context.dev](https://context.dev) ([`context-dev/context-dev-php`](https://github.com/context-hub/context-dev-php)) pour extraire des offres d'emploi structurées depuis des sites web.

[English](README.md)

## Prérequis et installation

- PHP **8.1+**
- Une clé API Context.dev

Installation depuis Packagist :

```bash
composer require web-intelligence-lab/context-php-jobs
```

Pour récupérer les sources du package :

```bash
git clone https://github.com/The-Web-Intelligence-Lab/context-php-jobs.git
cd context-php-jobs
composer install
export CONTEXT_DEV_API_KEY="sk-..."
```

Composer installe automatiquement la version stable de
`context-dev/context-dev-php` (`^2.53`) et Guzzle.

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

Le package n'est pas limité aux sites d'emploi listés plus bas.
`extractJobs()` accepte toute URL HTTP(S) publique et analyse uniquement cette
page. `extractJobsFromSite()` demande normalement à Context.dev de mapper les
URL pertinentes, puis extrait les offres sur jusqu'à `maxPages` pages mappées.
La valeur par défaut est 10 pages et le maximum 100. La recherche thématique
par défaut peut être remplacée ; `urlRegex` et `excludeUrlRegex` permettent de
filtrer les URL. CamerInd dispose d'un fournisseur intégré pour ses pages de
recherche et d'offres ; voir ci-dessous.

### Recherche et offres CamerInd

CamerInd affiche les résultats de recherche en JavaScript et expose les
données publiques des offres via l'API de son application. Le package utilise
directement cette API au lieu d'extraire la coquille de page avec Context.dev.
Cela fonctionne avec une URL de recherche comme avec le lien d'une offre :

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://www.camerind.com/search?q=ingenieur%20reseaux',
    maxPages: 10, // Nombre maximal d'offres renvoyées pour CamerInd.
);

$offer = $client->extractJobsFromSite(
    url: 'https://www.camerind.com/offres/ingenieur-reseaux-et-transmission-a006d308-8dad-4b6d-8613-549d2313cbd2',
    maxPages: 1,
);
```

Le fournisseur lit la recherche depuis `q` (ou `search`) dans l'URL ; sinon,
il utilise l'argument `search`. Sans l'un ni l'autre, il renvoie les offres
récentes. Il récupère à l'exécution la clé publique anonyme de l'API depuis la
page publique de CamerInd ; aucune clé privée ni session utilisateur n'est
utilisée. Les appels CamerInd ne consomment pas de crédits Context.dev. Les
résultats contiennent le lien de l'offre ainsi que les données disponibles sur
l'entreprise, le lieu, la description, le salaire, la date limite, le secteur,
l'expérience, le niveau d'études, le type d'emploi et les compétences. Les
données absentes restent à `null` ou donnent une liste de compétences vide.
Les options propres à Context.dev (`schema`, `instructions`, `waitFor`,
`maxAgeMs`, les filtres d'URL et le repli du mapping) ne s'appliquent pas à ce
fournisseur ; ses requêtes API sont exécutées en direct.

La carte est un inventaire, pas une exploration exhaustive garantie : sans
sitemap, Context.dev peut ne trouver que les liens de la page d'accueil. Une
carte partielle déclenche un avertissement PHP. Vérifiez les résultats et
ajustez le thème de recherche, les filtres ou la limite selon le site.

Pour les offres rendues en JavaScript, `waitFor` accepte un délai en
millisecondes ou un sélecteur CSS, et `maxAgeMs: 0` force une nouvelle
récupération. Ces options ne corrigent pas une route serveur qui renvoie la
page d'accueil ou une page de repli pour une URL d'offre. Si aucune offre n'est
extraite, le package émet un avertissement qui recommande d'inspecter le titre,
les en-têtes et le Markdown de la page. L'URL canonique peut simplement répéter
l'URL demandée même si le site a rendu sa page d'accueil ou une page de repli.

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

Pour les offres de Phenix, la recherche thématique par défaut peut sélectionner
des URL `/external-apply`. Excluez-les et limitez le mapping aux fiches d'offres :

```php
$jobs = $client->extractJobsFromSite(
    url: 'https://emploi.phenixdor.tech',
    maxPages: 2,
    urlRegex: '/fr/jobs/',
    excludeUrlRegex: '/external-apply',
    maxAgeMs: 0,
);
```

Pour diagnostiquer un résultat vide sur une URL précise, inspectez l'URL
canonique et le Markdown brut renvoyés par Context.dev :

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

Les offres contiennent aussi les métadonnées de candidature lorsque la source
les expose : `application_method`, `application_email`,
`application_email_subject`, `application_email_body`,
`application_instructions` et `application_url`. Pour les fiches Phenix, le
package lit la route de candidature du site puis inspecte sa redirection sans
la suivre. Il récupère ainsi les détails d'un `mailto:` propre à l'offre ou
enregistre une destination HTTP(S) externe ; il n'envoie aucune candidature et
n'ouvre aucun client mail. Une adresse générale de contact du site n'est pas
prise pour le destinataire d'une candidature.

### Changements de structure et résilience

L'extraction générique repose sur la sortie JSON guidée par schéma de
Context.dev plutôt que sur des sélecteurs fragiles. Le HTML d'un site peut
changer tout en conservant les mêmes champs d'offre lorsque son contenu reste
compréhensible. Le package valide la réponse, conserve les champs réussis et
retourne une liste vide avec un avertissement ou lève une
`ExtractionFailedException` pour une réponse malformée ; il n'invente jamais
les données manquantes.

Utilisez `scrape()` avec `includeMarkdown: true`, `waitFor` et `maxAgeMs: 0`
pour inspecter une page ayant changé. La réponse expose les métadonnées et le
Markdown Context.dev ; le SDK prend aussi en charge le HTML, les captures
d'écran et les règles `parse` personnalisées, mais ces formats ne sont pas
encore exposés par ce package. Ces règles sont utiles lorsqu'une structure CSS
stable existe, mais le JSON Schema reste le meilleur repli : il décrit les
champs de façon sémantique au lieu de dépendre d'une disposition DOM précise.

Les intégrations directes comme CamerInd et Phenix sont volontairement plus
étroites : elles dépendent d'une API publique, d'une route ou d'un contrat de
redirection. Quand ce contrat change, le résolveur échoue explicitement et le
chemin d'extraction générique reste disponible. Un adaptateur direct en échec
doit être corrigé ou désactivé plutôt que de deviner des informations de
candidature.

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
