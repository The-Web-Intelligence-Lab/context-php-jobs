# Privacy / Confidentialité

> **Context.dev supports this work** through its ambassador program. This package calls Context.dev to extract structured job listings from rendered pages. New Context.dev accounts get **25% off for 6 months** with the code `DAVIS25OFF` or [this link](https://link.context.dev/davis-jerry).


## Data handled / Données traitées

This package does not add telemetry or analytics. The URL passed to
`ContextJobsClient` and the page content fetched by Context.dev are transmitted
to Context.dev for processing. Extracted results remain in application memory
unless the application explicitly exports them to a file or stores them
elsewhere.

Ce package n'ajoute ni télémétrie ni analytique. L'URL transmise à
`ContextJobsClient` et le contenu de la page récupéré par Context.dev sont
envoyés à Context.dev pour traitement. Les résultats extraits restent en
mémoire, sauf si l'application les exporte explicitement ou les stocke ailleurs.

## Credentials / Identifiants

The SDK reads `CONTEXT_DEV_API_KEY` from the environment by default. A key can
also be passed to the SDK client constructor. This package does not persist API
keys. Error messages redact common token formats, but applications should not
log arbitrary exception data without reviewing it.

Par défaut, le SDK lit `CONTEXT_DEV_API_KEY` dans l'environnement. Une clé peut
aussi être transmise au constructeur du client SDK. Ce package ne persiste pas
les clés API. Les messages d'erreur masquent certains formats courants de
jetons, mais les applications devraient vérifier les exceptions avant de les
journaliser.

## Your responsibilities / Vos responsabilités

Review Context.dev's privacy terms, the target site's terms, and applicable
privacy laws before scraping. Job listings can contain personal data; configure
retention, access, and export policies in the consuming application.

Avant toute collecte, vérifiez les conditions de confidentialité de
Context.dev, celles du site cible et les lois applicables. Les offres peuvent
contenir des données personnelles; définissez les règles de conservation,
d'accès et d'export dans l'application cliente.
