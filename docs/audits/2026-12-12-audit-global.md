# Audit global SurgicalHub — 2026-12-12

> Audit en lecture seule. Il n'a produit aucun correctif applicatif, aucune migration, aucun
> déploiement et aucune modification de données. Les chantiers qui en sont issus sont tenus
> dans **`docs/BACKLOG.md`** (identifiants `BL-NNN`) ; ce rapport en donne les preuves et le
> contexte.

## Périmètre et méthode

- **Code de référence :** `origin/main` = `5822ab6e`. L'audit a été mené dans un worktree propre
  créé depuis `origin/main`. Le dossier principal a été mis de côté parce que son `main` local
  avait 426 commits de retard et 233 fichiers modifiés (BL-058).
- **Production :** release `b075c029` (`v2026.12.08-prod`), lue en SSH en lecture seule
  (`readlink current`, `doctrine:migrations:status` : 101 exécutées, aucune nouvelle, `crontab -l`).
  Un chantier n'est dit `DEPLOYED` que si son commit est un ancêtre de `b075c029`.
- **GitHub :**
  - 109 PR, dont 7 ouvertes ;
  - 10 issues, dont 9 ouvertes ;
  - aucune release GitHub ; 95 tags `*-prod` ;
  - GitHub Projects non consulté (`gh` absent, API REST seulement).
- **Branches :** 115 branches distantes, dont 103 fusionnées, et 73 worktrees locaux.
- **Documentation :** `docs/` en entier, en particulier `planning-v2-roadmap.md`,
  `planning-v2-architecture-freeze.md`, `decisions.md` (D-112 à D-196), `api.md`, `spec.md`,
  `production.md` et `work-registry.json`.
  - Il n'existe ni `AGENTS.md` ni `README.md` à la racine : le document de gouvernance est
    `CLAUDE.md`.
  - Aucun fichier TODO, BACKLOG ou ROADMAP général n'existait avant cet audit.
- **Code :**
  - Recherche de TODO, FIXME, XXX, HACK, `@deprecated`, `markTestSkipped`, `it.skip` et
    `test.todo`. Résultat : 0 TODO ou FIXME réel ; 3 tests sautés, tous pour une donnée
    historique (#529) ; 3 éléments `@deprecated`.
  - Vérification ciblée, preuve à l'appui, de chaque chantier listé dans la demande d'audit.

## 1. Résumé exécutif

- **Aucun P0 ouvert.**
  - L'ancien P0 du Planning V2 (reprendre une mission remise dans le pool) est corrigé et en
    production (D-117, `e71fe2b9`).
  - L'ancien P1 (notifications du pool envoyées à des non-éligibles) est corrigé (D-129). Il
    reste un cas résiduel probable, à confirmer par un test (BL-002).
- **Trois livraisons fusionnées ne sont pas déployées :**
  - D-196, Batch 01 des postes libres (BL-060) ;
  - D-193, présence du délégué (BL-062) ;
  - D-164, sauvegardes chiffrées hors serveur, fusionnées depuis le 23/10 mais jamais installées
    (BL-061).

  Le déploiement de D-196 dépend de l'affiliation des instrumentistes au site Basilique, dont la
  seule mission future est le 18/12 (BL-003).
- **Risques principaux :**
  - aucune supervision externe : l'incident DNS est resté invisible pendant 37 h (BL-001) ;
  - aucune limitation de débit sur l'authentification dans l'application (BL-005) ;
  - les sauvegardes D-164 ne sont pas installées (BL-061).
- **La documentation a décroché du code sur plusieurs points :**
  - `production.md` n'a pas les déploiements du 10/11 au 05/12 (5 PR docs jamais fusionnées) ;
  - `api.md` documente encore Planning V1, supprimé depuis août ;
  - la feuille de route Planning V2 annonce comme « non commencés » des chantiers livrés ;
  - le registre D-169 est incomplet.
- **Du travail n'existe que sur ce poste :** D-170 (désactivation d'une intervention) n'a jamais
  été poussé (BL-075).

## 2. État réel des modules

| Module | État vérifié | Ouvert (backlog) |
|---|---|---|
| Planning V2 | Déployé : V2 complet, V1 retiré (`570a5518`), récurrences et parité ISO (D-195), modification post-déploiement (D-165/D-166, 15K), conflits intersites, relances J-14, push. D-196 fusionné, non déployé | BL-002, BL-003, BL-004, BL-025, BL-029, BL-052, BL-053, BL-060, BL-074, BL-111 à BL-113 |
| Missions | Déployé (D-168, D-171/D-172, D-181/D-182, D-190) | BL-078, BL-079 |
| Instrumentistes | Déployé ; les sélecteurs par affiliation D-196 ne sont pas déployés | BL-060, BL-085 |
| Chirurgiens | Déployé (refus et incompatibilités D-151/D-152, reprise de salle D-177) | BL-024 (`AvailableRoomsController`) |
| Sites | Déployé ; Basilique non configuré | BL-003, BL-073 (`uniq_site_user`) |
| Absences et congés | Déployé (D-140 côté SurgicalHub, D-157 à D-160) ; communications programmées de D-114 Lot B jamais activées | BL-070, BL-076, BL-049 |
| Catalogue matériel | Déployé (D-178, D-183) ; D-170 local non poussé | BL-075, BL-077, BL-082 |
| Demandes de matériel | Déployé (D-139, D-146 bis) | BL-072 |
| Encodage opératoire | Déployé jusqu'à D-192 ; D-193 non déployé | BL-020, BL-021, BL-041, BL-062, BL-072 |
| Facturation des firmes | Déployé (worklist D-133 à D-137, qui remplace le cockpit D-123) | BL-047 |
| Décomptes et heures | Déployé (D-179, D-180, D-189) | BL-054 |
| Statistiques | Déployé (D-186) | BL-028 |
| Administration | Déployé (utilisateurs, sites, invitations, audit, notifications sortantes en lecture) | BL-119 |
| Authentification et sécurité | Déployé (sessions D-157, CORS D-191) | BL-005, BL-024, BL-057, BL-114, BL-115, BL-117 |
| Notifications et e-mails | Déployé (D-061 mode sûr, dispatcher unique, centre D-188) | BL-002, BL-040, BL-071 |
| PWA et mobile | Déployé (manifeste, service worker, push D-175, responsive D-185) ; pas de mode hors ligne | BL-083, BL-118 |
| Infrastructure, sauvegardes, déploiement | `deploy.sh` et les releases sont en service (D-163) ; D-164 non installé ; scripts cron hors dépôt ; aucun healthcheck en production | BL-001, BL-022, BL-027, BL-061, BL-071 |
| Tests | Backend : 332 fichiers (141 fonctionnels, 102 unitaires, 70 intégration, 14 architecture, 5 sécurité). Frontend : 198 fichiers Vitest. Aucun test de bout en bout. Ni ESLint ni PHPStan. CI backend complète depuis #112 | BL-023, BL-043 à BL-047, BL-055, BL-056, BL-116, BL-120 |

## 3. Vérification ciblée des anciens chantiers Planning V2

| Chantier demandé | Statut réel | Preuve |
|---|---|---|
| P0 : reprise d'une mission remise dans le pool | DEPLOYED | `e71fe2b9` ; migration `Version20260212093000` (contrainte unique supprimée) ; `MissionLifecycleControllerTest::test_claim_after_release_*` |
| P1 : notifications à des non-éligibles | DEPLOYED, avec un résidu probable (BL-002) | D-129 `OpenMissionPoolNotifier` ; `OpenMissionPoolNotifierIntegrationTest` |
| D-059 (`MissionClaim` / `MissionEligibilityService`) | Conforme | `Mission::getClaims()` n'a aucun appelant ; seul usage restant : la garde de suppression de brouillon `PlanningDraftService::PROTECTED_IF_MISSION_TOUCHED`. Aucun test d'architecture ne l'impose (BL-053) |
| Batch 14 : préférences de notifications | DEPLOYED | D-086 ; `GET/PATCH /api/me/notification-preferences` |
| Batch 14.5 : éditeur de preview | DEPLOYED (réimplémenté en V2) | `GeneratePlanningTab.tsx`, `GeneratePlanningTab.test.tsx` ; annuler / rétablir jamais fait (BL-113) |
| 15A, 15B, 15B.1, 15C à 15G, 15K, 15L | DEPLOYED | voir `planning-v2-roadmap.md` et les classes citées par lot |
| 15D (éligibilité du pool) | DEPLOYED, réécrit | `findEligible()` remplacé par `findEligibleByMission()` (D-129) |
| 15H : historique (écran) | PARTIAL | backend déployé, aucun écran (BL-025) |
| 15I : indicateurs | PROPOSED | absent (BL-111) |
| 15J / 15J.1 | DEPLOYED (le document est périmé) | fichiers V1 cités par la roadmap supprimés |
| Historique du planning | PARTIAL | BL-025 |
| Conflits intersites | DEPLOYED | `PlanningCrossSiteConflictTest` ; D-196 renforce (non déployé) |
| Récurrences mensuelles et tests | DEPLOYED | `PlanningGeneratorServiceV2MonthlyTest` (22 cas), `RecurrenceExpanderTest`, `RecurrenceWeekPatternFunctionalTest` |
| Horaires modifiés après déploiement | DEPLOYED | D-165/D-166 (`2a32d0bc`) ; `PlanningModificationControllerTest`, `PlanningModificationTimezoneTest` |
| Ajout de missions après déploiement | DEPLOYED | `apply-modifications` (15K). L'endpoint dédié prévu par la roadmap est `OBSOLETE` |
| Suppression de Planning V1 | DEPLOYED | `570a5518`, `26d66efb` ; restes : BL-052 |
| Statistiques de couverture | PARTIAL | `PlanningCoverageService` et `CoverageBanner` déployés ; analytique 15I absente |
| Relances des missions non couvertes | DEPLOYED (J-14) | `app:planning:check-uncovered-escalations`, cron à 07:00 lu en production ; J-7 et T+24 h restent PROPOSED (BL-112) |
| Notifications push | DEPLOYED | D-175 `d32dbe78` ; renouvellement automatique désactivé (BL-083) |
| Postes libres | Batch 00 DEPLOYED ; Batch 01 IMPLEMENTED_NOT_DEPLOYED ; Batches 02 à 05 sans code | BL-093, BL-060, BL-074 |

## 4. Anomalies critiques et risques

1. **BL-001 (P1).** Aucune supervision externe. Un nouvel incident DNS, TLS ou frontend serait
   invisible.
2. **BL-061 (P1).** Les sauvegardes chiffrées hors serveur D-164 ne sont pas installées ; les
   anciens scripts tournent encore.
3. **BL-005 (P1).** Aucune limitation de débit sur la connexion dans l'application.
4. **BL-002 (P1, à confirmer).** Notifications du pool pour une mission réservée par une demande
   nominative.
5. **BL-003 (P1, échéance au 18/12).** Basilique non affilié, ce qui bloque le déploiement de
   D-196.
6. **BL-075.** Du travail validé (D-170) n'existe que dans des commits locaux.
7. **BL-070.** Les communications programmées de D-114 Lot B ne partent jamais automatiquement.

## 5. Travaux terminés mais non déployés

Voir BL-060 (D-196, PR #106 et #113), BL-062 (D-193, PR #103) et BL-061 (D-164, PR #36 et #38).
La CI (#112, #114, #117) est fusionnée et ne nécessite aucun déploiement.

## 6. Travaux documentés mais jamais commencés

- **Planning V2 :**
  - 15H, écran de l'historique : backend seul (BL-025) ;
  - 15I, indicateurs (BL-111) ;
  - suivi J-7 et nouvelle notification du pool à T+24 h (BL-112) ;
  - annuler / rétablir dans la preview (BL-113) ;
  - postes libres, Batches 02 à 05 (BL-074).
- **Authentification :** jetons en cookie `HttpOnly` (BL-114) ; réinitialisation du mot de
  passe (BL-115).
- **PWA :** mode hors ligne de la spec « Planning Instrumentiste v1.0 » §8 (BL-118).
- **Communications :** l'activation du cron de D-114 Lot B est documentée mais n'a pas été faite
  (BL-070).

## 7. Incohérences entre documentation et code

| # | Document | Écrit | Code ou réalité | Backlog |
|---|---|---|---|---|
| 1 | `planning-v2-roadmap.md` l.2388 | « P1 (`findEligible()` per-mission scoping) remains not started » | Fait : D-129, `findEligibleByMission()` | BL-029 |
| 2 | `planning-v2-roadmap.md` § V1 retirement (l.1978) | « nothing removed yet » | V1 supprimé (`570a5518`) | BL-029 |
| 3 | `planning-v2-roadmap.md` 14.5 / 15J | cite `PlanningGeneratePage.tsx` | fichier supprimé ; le code est dans `GeneratePlanningTab.tsx` | BL-029 |
| 4 | `planning-v2-roadmap.md` 15A | cases du DoD non cochées | tout est présent | BL-029 |
| 5 | roadmap et `planning-v2-architecture-freeze.md` §M | numérotations 15H à 15K différentes | — | BL-029 |
| 6 | `decisions.md` D-117 (l.10016) | « DONE, non commité, non déployé » | `e71fe2b9` en production | BL-029 |
| 7 | `decisions.md` | aucun ADR D-116 | D-116 cité dans `PlanningDraftService.php:320,707` et `PlanningVersionNotActiveException.php:8` | BL-029 |
| 8 | `CheckUncoveredEscalationsCommand.php:36`, `MissionStartDueCommand.php:31` | « Not scheduled automatically yet » | cron actif en production (lu le 2026-12-12) | BL-029 |
| 9 | `PlanningV2GenerationController.php:41-43` | « parallel to V1's /api/planning/preview… » | routes V1 supprimées | BL-052 |
| 10 | `api.md` §26 et l.4941 | endpoints Planning V1 et `suggested-instrumentists` | supprimés | BL-028 |
| 11 | `api.md` | rien sur 6 routes existantes | `RatingController`, `with-rates`, `exports/surgeon-activity`, `sites/{id}/photo`, `encoding/start` | BL-085 |
| 12 | `spec.md` §2.2 | relance à 19 h et escalade à J+1 08 h | J+1/J+2/J+4 à 09 h (D-143) | BL-028 |
| 13 | `production.md` | dernier déploiement détaillé avant v2026.12.08 : v2026.11.08 | v2026.11.10 à v2026.12.05 déployés, PR docs non fusionnées | BL-026 |
| 14 | `production.md:33` | `/api/health` | `/healthz` | BL-048 |
| 15 | `deployment-versioning.md:98` | contrôle `frontend` présenté comme une garantie sur `main` | ne tourne que sur les PR | BL-056 |
| 16 | `work-registry.json` | D-189 et UX-NOTIF-MOBILE « teste » ; D-190 à D-193 et D-196 absents | déployés ou fusionnés | BL-030 (corrigé en partie par cet audit) |
| 17 | `CLAUDE.md` | « autorisation uniquement par Voters » | 5 contrôles d'accès écrits en ligne | BL-024 |
| 18 | `deploy-hostinger.sh` | déploiement sur hébergement mutualisé | production sur VPS Docker et Traefik | BL-051 |
| 19 | issues #98 et #110 | ouvertes | #98 non reproduit (`c7e808af`) ; #110 livré (#112) | BL-047, BL-092 |

## 8. Backlog central

**`docs/BACKLOG.md`.** Un registre existait déjà, `docs/work-registry.json` (D-169). Il est
utilisé par la CI `inventory` mais il est **incomplet** : 47 entrées, et ni proposition, ni
anomalie de code, ni issue GitHub.

Le backlog central a donc été créé, et le registre corrigé sur les points factuels suivants :
- D-189 et UX-NOTIF-MOBILE passent à « deploye » ;
- D-190, D-191 et D-192 (déployés) et D-193 et D-196 (fusionnés) sont ajoutés.

Le rôle respectif des deux fichiers reste à trancher (BL-110).

## 9. Ordre recommandé de reprise

1. **Échéances.**
   - BL-003 : affiliations Basilique, avant le 18/12.
   - BL-004 : génération du planning de janvier 2027.
2. **Sécurité d'exploitation.**
   - BL-001 : choisir l'option de supervision, puis BL-071.
   - BL-061 : installer D-164 après la création de la passphrase.
   - BL-005 : vérifier Traefik, puis faire un lot de limitation de débit.
3. **Livraison en attente.** Plan de déploiement de `main` (BL-060 et BL-062), sur accord, après
   BL-003.
4. **Anomalie Planning.** BL-002 : d'abord un test de reproduction, ensuite le correctif.
5. **Fiabilité.** BL-022 (502 à l'activation), BL-023 (tests dépendants de l'heure), BL-020 et
   BL-021 (encodage).
6. **Documentation et gouvernance.** BL-026 (fusionner les PR docs), BL-028, BL-029, BL-030 et
   BL-110.
7. **Décisions de données bloquées.** BL-070, BL-072, BL-073, BL-075 à BL-082.
8. **Dette P3 et propositions**, au fil de l'eau, après validation.

## 10. Décisions nécessitant une validation humaine

- **Affiliations et livraison :** affiliations Basilique (BL-003) ; accord de déploiement de
  `main` (BL-060, BL-062).
- **Supervision :** option de supervision (BL-001).
- **Sauvegardes :** passphrase et installation de D-164 ; sort de `archive_mysql_weekly.sh`
  (BL-061).
- **Activations et décisions métier :**
  - activation du cron de D-114 Lot B (BL-070) ;
  - workflow de suppression de #101 (BL-072) ;
  - migrations de #115 (BL-073) ;
  - reprise ou abandon de D-170 (BL-075).
- **Opérations sur les données :** BL-076 à BL-082.
- **Tickets et dépôt :**
  - clôture des issues #98 et #110 (BL-047, BL-092) ;
  - fusion des PR docs #90, #92, #94, #99, #102, #104 et #119 (BL-026, BL-074) ;
  - nettoyage des worktrees et branches (BL-058) ;
  - suppression de `deploy-hostinger.sh` (BL-051) et des tables V1 (BL-052).
- **Toutes les propositions BL-110 à BL-120.**

## 11. Limites de l'audit

- Aucun test n'a été exécuté. Les constats sur les tests sont statiques : présence des fichiers,
  configuration de la CI, commits.
- La base de production n'a pas été interrogée. Les comptages de données (BL-076 à BL-082) sont
  repris du registre D-169 et datés : ils sont à recompter.
- La configuration Traefik (limitation de débit, en-têtes) et les scripts serveur sont hors
  dépôt, donc non audités (BL-005, BL-027, BL-117).
- GitHub Projects n'a pas été consulté.
- Côté MedVue, seul le contrat d'API SurgicalHub a été vérifié.
- Les deux specs fonctionnelles longues (`manager_instrumentists_ux_spec.md`,
  « Planning Instrumentiste v1.0 ») n'ont été comparées au code que par sondage.
- BL-002 est une lecture statique du code : il n'est pas confirmé par l'exécution.
