# SurgicalHub — Backlog central

> **Registre central de tous les travaux restants de SurgicalHub** (tous modules, pas seulement le
> Planning V2). Créé par l'audit global du 2026-12-12 (`docs/audits/2026-12-12-audit-global.md`).
> Règles de tenue : `CLAUDE.md` § « Gouvernance du backlog ».
>
> - **Référence de l'audit** : `origin/main` = `5822ab6e` ; production = `b075c029`
>   (`v2026.12.08-prod`). La production a été lue en SSH, en lecture seule, le 2026-12-12 :
>   `current → releases/b075c029…`, 101 migrations, dernière migration `Version20261207100000`.
> - **Relations avec les autres documents.** Ce fichier recense les chantiers et renvoie aux
>   documents spécialisés sans les recopier :
>   - `docs/planning-v2-roadmap.md` : détail technique des batches Planning V2 ;
>   - `docs/decisions.md` : les ADR ;
>   - `docs/work-registry.json` (D-169) : registre machine des livraisons, lu par l'inventaire
>     de release ;
>   - les issues GitHub ;
>   - `docs/production.md` : l'historique des déploiements.
>
>   Les entrées du registre D-169 apparaissent ici sous leur identifiant d'origine (colonne
>   « Réf. »).

## Conventions

**Identifiant.** `BL-NNN` est stable : il n'est jamais réutilisé ni renuméroté. Un chantier qui
change de section garde son identifiant.

**Statuts :**

| Statut | Sens |
|---|---|
| `DONE` | Implémenté et testé |
| `DEPLOYED` | Présence en production vérifiée (commit ancêtre de la release active) |
| `IMPLEMENTED_NOT_DEPLOYED` | Fusionné sur `main`, absent de la release active |
| `PARTIAL` | Implémentation incomplète |
| `IN_PROGRESS` | Développement effectivement commencé |
| `TODO` | Validé, non commencé |
| `BLOCKED` | Dépendance ou décision manquante |
| `PROPOSED` | Évolution envisagée, **non validée** |
| `OBSOLETE` | Chantier devenu inutile ou remplacé |
| `UNKNOWN` | Preuves insuffisantes |

**Priorités :**

| Priorité | Sens |
|---|---|
| P0 | Production cassée, perte ou corruption de données, faille exploitée |
| P1 | Risque métier ou sécurité important, ou échéance proche |
| P2 | Défaut ou dette gênants |
| P3 | Confort, documentation, nettoyage |

**Preuve « déployé ».** `git merge-base --is-ancestor <commit> <SHA de current>` est vrai, et le
SHA de `current` a été lu sur le serveur. Un tag ou un document ne suffit pas.

---

## 1. Chantiers critiques P0

**Aucun P0 ouvert au 2026-12-12.** Candidats examinés et écartés, avec leurs preuves :

| Candidat | Verdict | Preuve |
|---|---|---|
| Planning V2 : reprise impossible d'une mission remise dans le pool (bug P0 historique) | Corrigé et déployé : voir BL-090 | `e71fe2b9` (D-117), ancêtre de `b075c029` ; tests `MissionLifecycleControllerTest::test_claim_after_release_*` |
| Incident du 10–12/12 : CDN Hostinger sur `surgicalhub.be` | Résolu le 2026-12-12 à 08:31 UTC (zone DNS corrigée dans hPanel) | PR docs #119 (ouverte) ; la suite est suivie par BL-001 |

---

## 2. Chantiers prioritaires P1

### BL-001 — Supervision externe indépendante du VPS (#118)
- **Module** : infrastructure. **Statut** : `BLOCKED` (choix d'option attendu). **Priorité** : P1.
- **Constat.** Rien n'a détecté l'incident DNS/CDN pendant environ 37 h. Aucune surveillance
  externe du frontend, du DNS ni du SSL n'existe.
  - `/healthz` renvoie `{ok:true}` sans tester ni la base ni le worker
    (`backend/src/Controller/HealthController.php:10-12`).
  - Aucune alerte n'existe sur la file Messenger `failed` (`config/packages/messenger.yaml`).
  - Sentry est câblé (`config/packages/sentry.yaml`, `frontend/src/main.tsx`), mais la présence
    de son DSN en production n'a pas été vérifiée.
- **Risque.** Une nouvelle indisponibilité totale passerait inaperçue.
- **Prochaine action.** L'utilisateur choisit entre une sonde SaaS et un `dns-watch` dans GitHub
  Actions (voir l'issue #118). Ajouter ensuite un contrôle de la file `failed` et un `/healthz`
  qui teste vraiment les dépendances (BL-071).

### BL-002 — Notifications de pool envoyées alors qu'une demande nominative réserve la mission
- **Module** : Planning V2 / notifications. **Statut** : `UNKNOWN`. L'écart se lit dans le code
  mais aucun test ne le reproduit encore. **Priorité** : P1. C'est la même classe de défaut que
  l'ancien P1 « non éligibles », qui est corrigé : voir BL-091.
- **Constat.**
  - `OpenMissionPoolNotifier` appelle `MissionEligibilityService::findEligibleByMission()`
    (`backend/src/Notification/OpenMissionPoolNotifier.php:88`), qui ne lit pas
    `MissionPublication`.
  - Or `MissionVoter::isEligibleInstrumentistForOpenMission()`
    (`backend/src/Security/Voter/MissionVoter.php:483-517`) réserve une mission qui porte une
    publication `TARGETED` active à sa seule cible. Le test
    `OrdinaryMissionDispatchNonRegressionTest` (l.107-136) montre que, après une demande
    acceptée puis libérée par le manager, les autres reçoivent 403.
  - `handleReleased()` (`backend/src/MessageHandler/MissionLifecycleChangedMessageHandler.php:411`)
    déclenche pourtant le pool. Hypothèse : des instrumentistes sont notifiés d'une mission
    qu'ils ne peuvent pas prendre, et la vraie cible ne l'est pas.
- **Risque.** Fausses alertes, et une mission qui peut rester non couverte.
- **Tests.** Manque : un test fonctionnel « demande acceptée → libérée → destinataires du pool ».
- **Prochaine action.** Écrire le test de reproduction. S'il échoue, aligner le notifier sur les
  règles de publication du voter (ADR à rédiger, D-197 ou suivant).

### BL-003 — Affiliation des instrumentistes au site Basilique (prérequis de BL-060)
- **Module** : sites / affectations. **Statut** : `TODO` (opération manager dans l'interface, pas
  de développement). **Priorité** : P1, à cause de l'échéance.
- **Constat.** Le site 3 n'a aucune instrumentiste affiliée. Il a une seule mission future, #1195
  du **18/12/2026**, le poste #23 et la salle #31 (`docs/decisions.md` ≈ l.17775-17843, D-196).
  Une fois D-196 déployé, l'affiliation devient obligatoire pour tout le monde.
- **Prochaine action.** Les managers configurent les affiliations, **avant** tout déploiement de
  BL-060.

### BL-004 — Génération du planning de janvier 2027
- **Module** : Planning V2. **Statut** : `TODO` (action manager, jamais automatique).
  **Priorité** : P1, à cause de l'échéance.
- **Réf.** Registre `D-195`, opération en attente.
- **Constat.** Les 11 postes historiques ont été classés en production le 08/12 (8 `ISO_ODD`,
  3 `ISO_EVEN`). Leur effet n'apparaît qu'à la génération de janvier.
- **Prochaine action.** Le manager génère le planning, puis le relit.

### BL-005 — Aucune limitation de débit sur l'authentification
- **Module** : authentification et sécurité. **Statut** : `TODO`. Une limitation au niveau de
  Traefik n'est pas exclue : sa configuration est hors dépôt et n'a pas été vérifiée.
  **Priorité** : P1.
- **Constat.** Aucune limitation n'existe dans l'application :
  - `backend/config/packages/security.yaml` ne déclare pas de `login_throttling` ;
  - `rate_limiter.yaml` ne couvre que MedVue et le push.

  Sont donc exposés `json_login`, `/api/auth/google`, le refresh et les invitations, sur une API
  publique.
- **Risque.** Force brute sur les mots de passe.
- **Prochaine action.** Vérifier la configuration Traefik en lecture seule. Si rien n'y est
  limité, faire un lot sécurité dédié (`login_throttling`, limiteurs), avec son ADR.

---

## 3. Améliorations P2

### BL-020 — Encodage : formulaires enregistrables avant la fin du chargement du catalogue (#97)
- **Module** : encodage. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.** `frontend/src/app/features/encoding/components/AddInterventionDialog.tsx:147-151,207-225`.
  Pendant le chargement de `offeringsQuery`, les questions conditionnelles sont masquées et
  `canSubmitIntervention` vaut `true`. Le serveur refuse ensuite en 4xx, sans corrompre de
  données.
- **Tests.** Il en manque un sur l'état « chargement » et « erreur ».
- **Prochaine action.** Désactiver l'enregistrement tant que le chargement n'est pas fini. Aucune
  règle métier côté client (CLAUDE.md).

### BL-021 — Encodage : double envoi par double-clic (#111)
- **Module** : encodage. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.**
  - `InterventionsSection.tsx:369` : `createInterventionMutation`, sans garde « en cours » ni
    `scope`.
  - Le bouton n'est désactivé que par `isPending`, qui ne prend effet qu'au rendu suivant.
  - Le serveur protège déjà la suppression (404 sur le second `DELETE`, D-192).
- **Prochaine action.** Inventorier les actions d'encodage, puis ajouter une garde « en cours ».
  Une clé d'idempotence serveur relève d'un ADR.

### BL-022 — Réponses 502 transitoires à l'activation d'une release (#109)
- **Module** : déploiement. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.**
  - `deploy/remote.sh:190-191,236-237` redémarre php, puis nginx.
  - `deploy/production/docker-compose.yml` ne déclare **aucun** healthcheck, alors que le
    `docker-compose.yml` de développement en a.
  - Trois réponses 502 ont été observées le 2026-12-08.
- **Prochaine action.** Ajouter des healthchecks, faire dépendre nginx de la santé de php
  (`depends_on: service_healthy`), et recharger nginx au lieu de le redémarrer (pistes de #109).

### BL-023 — Tests frontend « Se termine le lendemain » dépendants de l'heure (#108)
- **Module** : tests. **Statut** : `TODO`. **Priorité** : P2, car ils peuvent faire échouer le
  contrôle requis `frontend`.
- **Réf.** Registre `TEST-OVERNIGHT-LABEL`.
- **Preuve.** `DeclareMissionPage.test.tsx:123` et `SurgeonMissionRequestFormPage.test.tsx:123` :
  `useFakeTimers` sans `setSystemTime`.
- **Prochaine action.** Figer l'horloge avec `vi.setSystemTime`.

### BL-024 — Contrôles d'accès écrits hors des Voters
- **Module** : sécurité. **Statut** : `PARTIAL`. Le dépôt compte 20 Voters et 324 appels
  `denyAccessUnlessGranted` / `IsGranted`, mais quelques exceptions subsistent. **Priorité** : P2.
- **Preuve.**
  - **Accès décidé par un test de rôle :**
    - `backend/src/Controller/Api/AvailableRoomsController.php:121,164,183`
      (`in_array('ROLE_SURGEON', getRoles())`) ;
    - `EncodingAnomalyReportController.php:39` ;
    - `MeController.php:98`.
  - **Rôle qui détermine les données renvoyées :** `ServiceController.php:126-129`,
    `MissionController.php:631`, `PrestationController.php:71`.
- **Risque.** Écart à la règle « autorisation uniquement par Voters » (CLAUDE.md) : une logique
  d'autorisation dispersée diverge avec le temps.
- **Prochaine action.** Lot de refactorisation dédié : Voters existants ou nouveaux, plus un test
  d'architecture qui interdit `getRoles()` dans les contrôleurs.

### BL-025 — Historique des versions de planning : backend sans écran (Batch 15H)
- **Module** : Planning V2. **Statut** : `PARTIAL`. **Priorité** : P2.
- **Preuve.**
  - Le backend est déployé : `62d82571`, `PlanningVersionHistoryService`,
    `GET /api/planning/versions/{id}/history` (`PlanningVersionController.php:288`), testé par
    `PlanningVersionHistoryServiceTest`.
  - Aucun écran ne l'appelle : `PlanningVersionTimeline` n'existe pas. Seul l'historique par
    mission existe (`MissionHistoryDrawer.tsx`).
- **Prochaine action.** Décider : construire l'écran (15H, `docs/planning-v2-roadmap.md`) ou
  déclarer 15H `OBSOLETE`.

### BL-026 — Historique des déploiements incomplet dans `docs/production.md`
- **Module** : documentation et production. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.** Les PR docs #90, #92, #94, #99 et #102 (déploiements v2026.11.10 → v2026.12.05)
  sont **ouvertes et jamais fusionnées**. `production.md` sur `main` n'a donc pas ces entrées,
  alors que les tags existent.
- **Prochaine action.** Mettre à jour puis fusionner ces PR une par une, en résolvant les conflits
  probables sur `production.md`. Fusionner aussi #119 (incident DNS).

### BL-027 — Scripts serveur de production non versionnés
- **Module** : infrastructure. **Statut** : `TODO`. **Priorité** : P2.
- **Réf.** Registre `OPS-SERVER-SCRIPTS` et `OPS-ROTATE-2026-10-23`.
- **Preuve.** La crontab de production lue le 2026-12-12 lance 9 scripts SurgicalHub situés dans
  `/home/deploy/scripts` :
  - sauvegardes : `backup_mysql`, `backup_uploads`, `sync_gdrive`, `rotate_backups`,
    `archive_mysql_weekly` ;
  - tâches métier : `missions_start_due`, `check_uncovered_escalations`,
    `send_encoding_reminders`, `room_takeover_expire_priorities`.

  Le dépôt n'en garde que les empreintes (`deploy/production/server-reference/manifest.json`).
- **Prochaine action.** Les versionner tels quels dans `deploy/server/`, sans rien installer.
  Croiser avec BL-061 (D-164).

### BL-028 — Documentation API et specs en écart avec le code
- **Module** : documentation. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.**
  - `docs/api.md` documente encore les endpoints Planning V1 supprimés par `570a5518` :
    `/api/planning/templates*` (l.3343+), `/preview`, `/generate`, `/deploy` (l.4220-4506),
    `/api/missions/{id}/suggested-instrumentists` (l.4941).
  - Six routes existent sans documentation (BL-085).
  - Les routes `financial-statistics/*` ne sont pas détaillées.
  - `docs/spec.md` §2.2 décrit une relance à 19 h et une escalade à J+1 08 h ; le code fait
    J+1/J+2/J+4 (D-143, `SendEncodingRemindersCommand.php:16`).
- **Prochaine action.** Lot documentaire : marquer les routes V1 comme retirées, documenter les
  routes existantes, aligner spec.md.

### BL-029 — Feuille de route Planning V2 et ADR périmés
- **Module** : documentation / Planning V2. **Statut** : `TODO`. **Priorité** : P2.
- **Preuve.** Voir le rapport d'audit, section « Incohérences » (11 points). Principaux :
  - `planning-v2-roadmap.md` l.2388 dit « P1 not started », alors que le correctif est fait
    (D-129) ;
  - la section « Planning V1 retirement » dit « nothing removed », alors que `570a5518` l'a
    retiré ;
  - les cases du DoD 15A ne sont pas cochées ;
  - la numérotation 15H–15K diffère de `planning-v2-architecture-freeze.md` ;
  - `decisions.md` D-117 indique « non commité, non déployé », alors que `e71fe2b9` est en
    production ;
  - la docblock de `CheckUncoveredEscalationsCommand.php:36` dit « Not scheduled », alors qu'un
    cron tourne en production ;
  - D-116 est cité dans le code (`PlanningDraftService.php:320,707`) sans ADR dans
    `decisions.md`.
- **Prochaine action.** Ajouter des avenants datés, sans réécrire l'historique des ADR.

### BL-030 — Registre D-169 (`docs/work-registry.json`) incomplet
- **Module** : gouvernance. **Statut** : `PARTIAL`. Cet audit a ajouté D-190 à D-193 et D-196 et
  corrigé D-189 et UX-NOTIF-MOBILE. **Priorité** : P2.
- **Reste.**
  - Les ADR déployés antérieurs (D-158, D-160 à D-163, D-165, D-166, D-182, D-184) n'ont pas
    d'entrée.
  - D-169 est encore « fusionne » alors que ce n'est que de l'outillage.
  - Plusieurs entrées n'ont pas été relues depuis plus de 14 jours.
- **Prochaine action.** Décision humaine (BL-110) sur le rôle respectif de `BACKLOG.md` et du
  registre, puis complétion.

---

## 4. Évolutions et dette P3

| ID | Module | Chantier | Statut | Preuve | Prochaine action |
|---|---|---|---|---|---|
| BL-040 | Notifications | Fenêtre fixe de 2 000 notifications actionnables (registre `NOTIF-ACTION-WINDOW`) | TODO | `NotificationController.php:37,140` | Concevoir la migration ou la reprise avant d'y toucher |
| BL-041 | Encodage | Message brut « Request failed with status code 403 » (registre `UX-ENCODING-403`) | TODO | `MissionEncodingPage.tsx:31-38,149,177` | Message métier pour 403 / 404 |
| BL-042 | Frontend | Tooltip MUI sur un bouton désactivé (registre `DEBT-MUI-TOOLTIP`) | TODO | `InterventionTypesManager.tsx:255-262`, `FirmsPage.tsx:307-308` | Envelopper dans un `<span>` |
| BL-043 | Tests | `PlanningV2DraftControllerTest` fixe `memory_limit` à 256M (registre `TEST-MEMLIMIT`) | PARTIAL (contourné : un processus par fichier en CI) | `PlanningV2DraftControllerTest.php:1468` | Retirer le `ini_set` |
| BL-044 | Tests | `set_time_limit(120)` dans l'exporteur PDF (registre `TEST-TIMELIMIT`) | PARTIAL (contourné en CI) | `FinancialStatisticsPdfExporter.php:82` | Ne pas l'appliquer en test |
| BL-045 | Tests | `MissionBusinessTimezoneIntegrationTest` (registre `TEST-TIMEZONE`) et `SurgeonAssignmentRefusalFunctionalTest` lié à l'heure d'été (registre `TEST-DST`) | UNKNOWN (la CI force UTC depuis #112 ; aucun échec relevé depuis) | `.github/workflows/backend-checks.yml`, `phpunit.dist.xml` | Confirmer sur l'historique CI, puis clore ou corriger |
| BL-046 | Tests | Délais Vitest dépassés sous charge (registre `TEST-VITEST-TIMEOUTS`) | PARTIAL | `vitest.config.ts` (25 % des cœurs), CI `--maxWorkers=2` | Observer en CI |
| BL-047 | Tests | Issue #98 (`FirmBillingWorklistControllerTest` à minuit) | OBSOLETE (non reproduit : 17 exécutions sous horloge simulée, 27/27) | commit `c7e808af` | Clore l'issue #98 (décision humaine) |
| BL-048 | Documentation | `/api/health` cité au lieu de `/healthz` (registre `DOC-HEALTHZ`) | TODO | `docs/production.md:33` ; `HealthController.php:10` | Corriger la ligne active, pas l'historique |
| BL-049 | Absences | Anomalie D-114 / ShiftPeriodConfig relevée pendant H1–H8 (registre `H-D114-SHIFTPERIOD`) | UNKNOWN (aucune description de l'anomalie) | registre | Faire décrire l'anomalie ou la clore |
| BL-050 | Frontend | Restes Vue dans l'application React : `App.vue`, `HelloWorld.vue`, dépendances `vue`, `@vitejs/plugin-vue`, `vue-tsc` | TODO | `frontend/src/App.vue`, `frontend/package.json` | Retirer |
| BL-051 | Déploiement | `deploy-hostinger.sh` obsolète (ancien hébergement mutualisé ; expose hôte, port et utilisateur SSH) | OBSOLETE | `deploy-hostinger.sh:7` | Retirer (décision humaine) |
| BL-052 | Planning V2 | Restes de V1 : type mort `EligibleInstrumentistV2` (`@deprecated`, 0 usage), docblock V1 périmée, tables SQL `planning_template` et `planning_slot` conservées | TODO (code) / BLOCKED (tables : migration à décider) | `planningV2.types.ts:379`, `PlanningV2GenerationController.php:41-43` | Nettoyer le code ; supprimer les tables sur décision |
| BL-053 | Planning V2 | Aucun test d'architecture n'interdit de lire `MissionClaim` pour décider d'une prise (D-059) | TODO | absent de `backend/tests/Architecture/` | Ajouter le test |
| BL-054 | Décomptes | Pas de test fonctionnel dédié à `InstrumentistStatementController` (envoyer, renvoyer, marquer payé, émettre) | TODO | `InstrumentistStatementController.php:128-242` | Ajouter les tests |
| BL-055 | Déploiement | Tests `deploy/tests/*` (cache nginx, scripts) lancés par aucun workflow | TODO | `.github/workflows/` | Les ajouter à la CI |
| BL-056 | CI | `frontend-checks.yml` ne tourne que sur les PR, pas après la fusion sur `main` | TODO | `.github/workflows/frontend-checks.yml:7-10` ; `docs/deployment-versioning.md:98` | Ajouter `push: main` ou corriger la doc |
| BL-057 | Sécurité | `backend/.env` versionné avec une `JWT_PASSPHRASE` non vide. C'est une valeur de développement, différente de la production selon l'audit D-163 du 2026-10-22, non revérifié | TODO | `backend/.env` | Vider la valeur et ajouter un test de garde comme `NoRealVapidKeyCommittedTest` |
| BL-058 | Poste de travail | Dossier principal `SurgicalHub` : `main` local 426 commits en retard sur `origin/main`, 233 fichiers modifiés (ancienne copie H1–H8, registre `WT-MAIN-H1H8`) ; 73 worktrees, dont des détachés (registre `WT-DETACHED`) ; branches remplacées (registre `BR-OBSOLETE`) | TODO | `git status`, `git worktree list` | Décision humaine avant tout nettoyage. Aucune suppression sans accord |

---

## 5. Chantiers bloqués

| ID | Module | Chantier | Prio | Bloqué par | Preuve / réf. | Prochaine action |
|---|---|---|---|---|---|---|
| BL-070 | Absences / communications | **Envois programmés « gestion du bloc » (D-114 Lot B) jamais activés** : code et migration en production depuis v2026.09.06-prod, aucune entrée crontab | P2 | Autorisation explicite d'activation | `docs/production.md` § « Tâche planifiée… PAS ENCORE ACTIVÉE » ; crontab lue le 2026-12-12 : `app:absences:send-scheduled-communications` absente | Compter en lecture seule les communications en attente, puis décider |
| BL-071 | Infrastructure | `/healthz` qui teste les dépendances, et alerte sur la file `failed` | P2 | Option de supervision (BL-001) | `HealthController.php:12` | À traiter avec BL-001 |
| BL-072 | Encodage | Suppression d'une intervention liée à des demandes ou signalements (#101) : 409 `ENCODING_DELETION_LINKED_REQUESTS` provisoire | P2 | Décision métier, non tranchée (`decisions.md` ≈ l.17363) | `EncodingDeletionService.php:149-170` | Proposer le workflow (annulation tracée, historique conservé) |
| BL-073 | Base de données | Audit des index Doctrine (#115) : 4 contraintes d'unicité et 1 index réellement absents (dont `uniq_site_user`, affiliations) ; `doctrine:schema` inutilisable (introspection de `SlotPeriod`) | P2 (`uniq_site_user` : P1 selon l'issue) | Migrations interdites sans validation | issue #115 | Décider des migrations une à une |
| BL-074 | Planning V2 | Postes libres et préaffectation, Batches 02 à 05 : aucun code | P2 | Spec non fusionnée (PR #104) ; décisions D-2 à D-15 à valider avant chaque batch ; BL-060 déployé d'abord | branche `docs/planning-v2-free-posts-spec` | Fusionner la spec après validation, puis rédiger l'ADR D-197 |
| BL-075 | Catalogue | **D-170, désactivation d'une intervention** : 2 commits **locaux, jamais poussés** (`aec17625`, `6e0d984c`, branche `feat/intervention-type-deactivation`), 47 jours de retard sur `main`, aucun ADR sur `main` | P2 | Décision : reprendre (rebase et PR) ou abandonner | `git log feat/intervention-type-deactivation` (absente du remote) | Décision humaine ; tant qu'elle manque, le travail n'existe que sur ce poste |
| BL-076 | Données absences | Salles libérées des absences #66/#67, postes #3–#7 (registre `D-159-ABSENCES-66-67`) | P2 | Validation métier | registre | Dry-run `--absence=66,67`, puis exécution réelle sur accord |
| BL-077 | Données catalogue | Environ 40 éléments `UNSPECIFIED` sans décision de facturation (registre `D-142-DATA`, chiffre du 2026-10-11) | P2 | Décisions de facturation | registre | Recompter en lecture seule |
| BL-078 | Données encodage | Missions 434, 435, 451, 1224 et 1225 sans horaires réels (registre `D-143-DATA`) | P2 | Régularisation par l'interface non autorisée | registre | Le manager renvoie ou rouvre les missions |
| BL-079 | Données comptes | Compte générique #62 et missions OPEN passées 396, 490, 491, 492 et 1052 (registre `D-149-DATA`) | P2 | Question à l'utilisateur | registre | Décision |
| BL-080 | Données planning | `app:mission:link-schedule-posts --apply` : 221 liens simulés CLEAR le 2026-11-03 (registre `D-156`) | P2 | Accord distinct | registre | Nouvelle simulation, puis exécution sur accord |
| BL-081 | Données planning | 26 alertes de conflit OPEN obsolètes (registre `D-167`) | P3 | Décision de réconciliation | registre (recompté le 2026-10-24) | Recompter, puis décider |
| BL-082 | Données catalogue | « Aucune firme » à autoriser pour CLE (54) et SUT-PLAS-TEND-QUAD (58) ; contrôle de 8 interventions historiques sans firme (registre `D-178`) | P3 | Action utilisateur dans l'interface | registre | Action utilisateur |
| BL-083 | Push | D-175 : test réel sur un appareil dédié, puis décision d'activer `PUSH_AUTO_RENEW_*` (à `0` aujourd'hui) | P3 | Décision sur mesures | `config/services.yaml:18-19` | Ne pas activer sans mesure |
| BL-084 | Recettes | Réserves de recette utilisateur non closes : D-157 (suivi des refresh), D-156 (prestation 426/427), D-171 (#1079 « Terminer et valider »), D-179, D-180, STATS-RECETTES-DEPENSES, NOTIFICATION-CENTER, UX-MANAGER-MOBILE | P3 | Retours de l'utilisateur | registre, `pendingOps` | Faire confirmer ou clore chaque réserve |
| BL-085 | API | Routes sans documentation ni appel frontend : `POST /api/missions/{id}/instrumentist-rating` et `/surgeon-rating` (`RatingController.php:28,41`), `GET /api/instrumentists/with-rates` (`InstrumentistController.php:415`), `POST /api/exports/surgeon-activity` (`ExportController.php:25`), `POST /api/sites/{id}/photo` (`SiteController.php:165`), `POST /api/missions/{id}/encoding/start` | P3 | Décision : documenter ou retirer | contrôleurs cités | Décision |

---

## 6. Chantiers implémentés mais non déployés

`origin/main` (`5822ab6e`) est en avance sur la production (`b075c029`) : 135 fichiers du
périmètre applicatif diffèrent. **Tout déploiement de `main` livre BL-060 et BL-062 ensemble.**

| ID | Chantier | Fusion | Prio | Tests | Dépendances | Prochaine action |
|---|---|---|---|---|---|---|
| BL-060 | **D-196 : éligibilité et sécurisation des affectations (postes libres, Batch 01)**. Affiliation obligatoire, conflits futurs bloquants, verrous par instrumentiste, multi-salles D-156 encadré (Révision 3) | PR #106 `7b37b799` (2026-12-10) ; PR #113 `900b88e1` (portée des verrous, 2026-12-11) | P1 | `InstrumentistAssignmentSafetyD196Test`, `InstrumentistLockScopeD196Test`, `InstrumentistScheduleConcurrencyTest` ; suite backend en CI (#112) | **BL-003** (Basilique) ; accord de déploiement ; résiduels sur les verrous à arbitrer (index composite `(instrumentist_id, start_at)`, verrou d'intervalle) | Après BL-003 : plan de déploiement et accord |
| BL-061 | **D-164 : sauvegardes chiffrées, copie hors serveur, rotation, restauration distante** | PR #36 `d02d6ec7`, PR #38 `7cc1e828` | P1 | `deploy/server/backup/tests/*`, workflow `backup-d164.yml` | La passphrase est créée par l'utilisateur dans son propre terminal ; décision sur `archive_mysql_weekly.sh` ; installation (`install.sh --apply-scripts`, puis `--apply-crontab`) | **Aucun script D-164 installé** : la crontab de production lance encore les anciens scripts (lue le 2026-12-12). Constats du 2026-10-22, non revérifiés : rotation mal parenthésée, volume `surgicalhub_var` (clés JWT, registre) jamais sauvegardé |
| BL-062 | D-193 : présence du délégué dans l'en-tête des cartes d'intervention | PR #103 `1ecfdb1f` (2026-12-10) | P2 | tests backend et frontend de la PR, recette navigateur 4 rôles | Part avec BL-060 | Déploiement groupé sur accord |

Hors périmètre de déploiement : la CI backend (#112, #114, #117, voir BL-092) agit sur GitHub
seulement.

---

## 7. Chantiers récemment clôturés (avec preuve)

| ID | Chantier | Statut | Preuve |
|---|---|---|---|
| BL-090 | Planning V2, P0 : reprise d'une mission après sa remise dans le pool (D-117) | DEPLOYED | `e71fe2b9` ancêtre de `b075c029` ; contrainte unique `mission_claim.mission_id` supprimée (`Version20260212093000`) ; `MissionPostDeployService::claim()` ne lit plus `MissionClaim` ; tests `MissionLifecycleControllerTest::test_claim_after_release_*`, `OrdinaryMissionDispatchNonRegressionTest::test_pool_claim_release_and_new_claim` |
| BL-091 | Planning V2, P1 : notifications du pool limitées aux éligibles (D-129, porte d'entrée unique) | DEPLOYED (cas résiduel : BL-002) | `OpenMissionPoolNotifier` → `findEligibleByMission()` ; tests `OpenMissionPoolNotifierIntegrationTest`, `OpenMissionPoolSingleEntryTest` |
| BL-092 | CI backend : PHPUnit complet, MySQL 8.0, un processus par fichier (#110) | DONE (fusionné le 2026-12-11) | PR #112 `a7a30f9e`, #114 `af1a6d64`, #117 `5822ab6e` ; contrôles requis `backend`, `inventory` et `frontend` sur `main` protégée. **L'issue #110 reste ouverte** : à clore (décision humaine) |
| BL-093 | D-195 : semaines ISO paires et impaires (postes libres, Batch 00) | DEPLOYED | `v2026.12.08-prod` = `b075c029` (release active) ; migration 101/101 |
| BL-094 | D-192 : suppression d'une intervention avec son matériel | DEPLOYED | `0e5f22f7` = `v2026.12.05-prod`, ancêtre de `b075c029` |
| BL-095 | D-191 : `If-Match` autorisé par CORS | DEPLOYED | `fb82cd47` = `v2026.12.04-prod` |
| BL-096 | D-190 : annulation d'une mission terminée, sans notification | DEPLOYED | `1ce2f01b` = `v2026.11.24-prod` |
| BL-097 | D-189 : heures instrumentistes, PDF et décompte | DEPLOYED (le registre disait « teste », corrigé) | `691231d0` dans `v2026.11.15-prod` |
| BL-098 | UX-NOTIF-MOBILE : centre de notifications sur téléphone | DEPLOYED (le registre disait « teste », corrigé) | `f8c7f339` dans `v2026.11.10-prod` |
| BL-099 | Planning V1 retiré | DEPLOYED | `570a5518` (code), `26d66efb` (routes) ; tests `PlanningLegacyDeployUnreachableTest`, `PlanningDeployAlwaysVersionedArchitectureTest` ; restes : BL-052 |
| BL-100 | Incident P0 du 10–12/12 : DNS / CDN Hostinger | Résolu (le code n'était pas en cause) | Zone corrigée le 2026-12-12 à 08:31 UTC ; documentation en PR #119 (ouverte, BL-026) ; suite BL-001 |

État vérifié des autres chantiers Planning V2 demandés par l'audit : tous `DEPLOYED`. Détail
dans le rapport d'audit.
- Batch 14 (préférences de notifications, D-086).
- Batch 14.5 / 15J (éditeur de preview, réimplémenté dans `GeneratePlanningTab.tsx`).
- Batches 15A–15G, 15K et 15L.
- Conflits intersites.
- Récurrences mensuelles, avec 22 cas de test dans `PlanningGeneratorServiceV2MonthlyTest`.
- Modification d'horaires après déploiement (D-165/D-166).
- Ajout de missions après déploiement (via `apply-modifications`).
- Relances J-14 des missions non couvertes (D-110, cron à 07:00).
- Web Push (D-175).

---

## 8. Propositions en attente de validation

Ce sont des idées, **pas des développements approuvés** : aucune implémentation sans validation
explicite ni ADR.

| ID | Module | Proposition | Origine | Décision attendue |
|---|---|---|---|---|
| BL-110 | Gouvernance | Rôle de `docs/BACKLOG.md` (registre humain de tous les chantiers) face à `docs/work-registry.json` (registre machine des livraisons, D-169) : les garder synchronisés, ou générer l'un depuis l'autre | Audit 2026-12-12 | Choix du modèle |
| BL-111 | Planning V2 | Batch 15I : indicateurs (délai de prise, charge, taux de couverture dans le temps) | `planning-v2-roadmap.md` (« Future ») | Valider ou abandonner |
| BL-112 | Planning V2 | Suivi quotidien des missions non couvertes, regroupé par chirurgien à J-7, et nouvelle notification du pool à T+24 h | `planning-v2-roadmap.md` | Valider ou abandonner |
| BL-113 | Planning V2 | Annuler / rétablir dans l'éditeur de preview | roadmap 14.5 (« nice-to-have ») | Valider ou abandonner |
| BL-114 | Sécurité | Jetons en cookie `HttpOnly` au lieu de `localStorage` | `decisions.md` ≈ l.14340 (D-157) ; `frontend/src/auth/authStore.ts:9,15` | Planifier ou non |
| BL-115 | Authentification | Parcours « mot de passe oublié » et « changer de mot de passe » (absents aujourd'hui) | `decisions.md` ≈ l.11599, 14346 | Décision produit |
| BL-116 | Qualité | Analyse statique en CI : PHPStan, ESLint, `doctrine:schema:validate`, `composer audit`, tous absents aujourd'hui | Audit 2026-12-12 | Valider le niveau d'exigence |
| BL-117 | Sécurité | En-têtes de sécurité (HSTS, CSP, X-Frame-Options) : portés par le middleware Traefik `secure-headers@file`, hors dépôt | `docker/nginx/prod.conf` (aucun en-tête) | Versionner ou documenter la configuration Traefik |
| BL-118 | PWA | Mode hors ligne : le service worker ne met en cache que les icônes et le manifeste | `frontend/public/sw.js:137` ; spec « Planning Instrumentiste v1.0 » §8 | Décision produit |
| BL-119 | Administration | Écrans d'administration absents : révocation de sessions (ligne de commande seulement), file `failed` et relances, informations de release, anonymisation, renvoi des notifications sortantes | `AdminUserController.php`, `AdminOutboundNotificationController.php` (lecture seule) | Décision produit |
| BL-120 | Tests | Tests de bout en bout (Playwright ou équivalent) : aucun n'existe | Audit 2026-12-12 | Valider le périmètre |

---

## Correspondance avec le registre D-169

| Registre (`docs/work-registry.json`) | Backlog |
|---|---|
| D-164 | BL-061 |
| D-196, D-193 | BL-060, BL-062 |
| D-195 | BL-093 ; BL-004 (opération) |
| D-159-ABSENCES-66-67, D-142-DATA, D-143-DATA, D-149-DATA | BL-076, BL-077, BL-078, BL-079 |
| D-156, D-167, D-178, D-175 (opérations) | BL-080, BL-081, BL-082, BL-083 |
| D-157, D-171, D-179, D-180, STATS-RECETTES-DEPENSES, NOTIFICATION-CENTER, UX-MANAGER-MOBILE (réserves) | BL-084 |
| OPS-SERVER-SCRIPTS, OPS-ROTATE-2026-10-23 | BL-027 |
| WT-MAIN-H1H8, WT-DETACHED, BR-OBSOLETE | BL-058 |
| NOTIF-ACTION-WINDOW, UX-ENCODING-403, DEBT-MUI-TOOLTIP | BL-040, BL-041, BL-042 |
| TEST-MEMLIMIT, TEST-TIMELIMIT, TEST-TIMEZONE, TEST-DST, TEST-VITEST-TIMEOUTS, TEST-OVERNIGHT-LABEL | BL-043, BL-044, BL-045, BL-046, BL-023 |
| DOC-HEALTHZ, H-D114-SHIFTPERIOD | BL-048, BL-049 |
| D-189, UX-NOTIF-MOBILE, D-190, D-191, D-192 | BL-097, BL-098, BL-096, BL-095, BL-094 |

## Correspondance avec les issues GitHub ouvertes

| Issue | Backlog |
|---|---|
| #118 | BL-001 |
| #115 | BL-073 |
| #111 | BL-021 |
| #110 | BL-092 (à clore) |
| #109 | BL-022 |
| #108 | BL-023 |
| #101 | BL-072 |
| #98 | BL-047 (à clore) |
| #97 | BL-020 |

PR ouvertes : #90, #92, #94, #99, #102 et #119 → BL-026 ; #104 → BL-074.
