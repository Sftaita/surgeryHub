# Recette navigateur (Playwright)

Scénarios réels joués dans un navigateur, sur un environnement isolé et des données fictives. Rien ici ne vise la production :
le seed et la remise à zéro n'utilisent que des bases `surgicalhub_*_e2e`, et tous les e-mails sont captés par Mailpit.

| Fichier | Rôle |
|---|---|
| `tests/` | les scénarios, un fichier par module (A à N, X) |
| `lib/` | gestes communs, environnement des piles, `rapide.mjs` (suite rapide et défauts connus) |
| `stack/seed.php` | comptes, sites, postes et catalogue fictifs (`<prénom>@surgicalhub.test`) |
| `stack/start.mjs` | piles isolées : base, serveurs PHP en mode production, bundle, boîte mail |
| `stack/report.mjs` + `anomalies.json` | rapport `rapport/index.html` et `matrice.json` |
| `INVENTAIRE.md` | inventaire fonctionnel qui a servi à écrire la matrice |

## Sur GitHub (sans dépendre d'un PC)

Workflow **Recette navigateur** (`.github/workflows/e2e.yml`) :

- **suite rapide** : obligatoire (contrôle « recette »), sur chaque PR qui touche `backend/`, `frontend/` ou `e2e/` ; Chromium, environ 40 scénarios ;
- **suite exhaustive** : tous les scénarios, Chromium, Firefox, WebKit, smartphone et tablette. À lancer avant chaque mise en
  production : *Actions → Recette navigateur → Run workflow* (`ref` = commit à déployer), ou un push sur une branche `recette/**`.
  Elle tourne aussi seule chaque dimanche à 02:17 UTC sur `main`.

Le rapport (`rapport-de-recette`) et les preuves de chaque lot (`resultats-N`) sont dans les artefacts de l'exécution, 90 jours.
Le rapport de chaque campagne exhaustive est en plus archivé sans limite sous une étiquette `recette-rapport/<date>-<commit>-<n>`.

| Statut | Sens | Effet sur la CI |
|---|---|---|
| PASS | conforme | vert |
| FAIL | régression à analyser | rouge |
| CONNU | échoue exactement comme le défaut inscrit dans `CONNUS`, avec son ticket | vert, listé dans le rapport |
| NOT RUN | non joué ; seuls ceux de `NON_JOUES` sont admis, avec leur suivi | vert si admis, sinon rouge |

Un scénario de `CONNUS` qui échoue autrement, ou qui n'échoue plus, est un FAIL. Un scénario attendu sans résultat rend la CI rouge.
**Reprendre une campagne interrompue** : *Re-run failed jobs*. Seuls les lots non terminés sont rejoués, les autres sont conservés.

## Sur un poste

Prérequis : PHP 8.2+, Node 22, Docker (Mailpit), MySQL 8 sur `E2E_DB_PORT` (3342), `pdftotext` (poppler), `backend/vendor` et clés JWT.

```bash
cd e2e && npm install && npx playwright install chromium firefox webkit
npm run build:front          # bundle de production du commit courant
npm run stack                # laisser tourner
npm test -- --project=chromium            # toute la recette
npm test -- --project=chromium tests/b-   # un module ; -g "B-07" pour un scénario
npm run report               # results/ → rapport/
```

- **Reprendre une campagne interrompue** : chaque scénario terminé a son fichier `results/<navigateur>/<id>.json`. Redémarrer les piles
  avec `E2E_REUSE=1 npm run stack` (bases conservées), puis relancer les modules manquants ; les résultats s'ajoutent aux précédents.
- Après un changement du code : `npm run build:front`, puis redémarrer les piles (le cache PHP est celui de la production).
  Sous Windows, arrêter les piles d'abord : un bundle en cours d'utilisation ne se remplace pas.
- `E2E_OFFSET` et `E2E_WORKERS` répartissent les piles entre plusieurs exécutions ; `E2E_BASE` décale ports et bases, pour comparer deux versions.
- Un PC en veille arrête la campagne.

Les scénarios de construction utilisent mars et avril 2027 : avant mars 2027, décaler ces dates (constantes des tests et `stack/seed.php`).

## Écrire un scénario

- Avant chaque scénario, la base revient au seed.
- `scenario({ id, role, pre, expected, tags })` : une ligne du rapport. Les étapes viennent de `step()`.
- Le geste testé passe par l'écran ; `app.api()` et `app.sql()` préparent les données et vérifient la base.
- Un scénario échoue aussi sur une erreur JavaScript, une réponse 4xx/5xx inattendue (`app.allowed`) ou un appel API répété.
- Toute écriture faite par l'écran se relit ensuite avec `app.sql()` ou `app.api("…", "GET")` : le rapport liste celles qui ne le sont pas.
- `cross` : aussi joué sous Firefox et WebKit. `mobile` : aussi en smartphone et tablette.
- Défaut connu et accepté : l'inscrire dans `CONNUS` (`lib/rapide.mjs`) avec sa référence BL et la signature de
  l'échec attendu. Sa vérification vient en dernier dans le scénario. Une fois le défaut corrigé, la CI demande de retirer la ligne.
- Dépôt public : jamais de nom réel, de donnée de production ni de secret dans un scénario, une capture ou une trace.
