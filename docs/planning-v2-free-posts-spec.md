# Planning V2 — Postes libres récurrents et préaffectation conditionnelle des instrumentistes

> **Statut : CONCEPTION — architecture B validée sur le principe (2026-12-07) ; arbitrages partiels.**
> Phase 1 (audit, conception, architecture). Aucun code applicatif, aucune migration, aucune donnée
> modifiés. Décisions validées : voir §15.0 ; décisions ouvertes : §15.2. Toute implémentation
> attend la validation explicite **du lot concerné** (§14).
>
> **État des lots prioritaires (2026-12-08)** : Batch 00 **implémenté et en production**
> (ADR **D-195**, PR #105, `v2026.12.08-prod`, 11 postes classés) ; Batch 01 **en cours de
> correction et de recette** (ADR **D-196**, PR #106, ni fusionné ni déployé). Les ADR D-195 / D-196
> font foi pour ces deux lots ; les documents de préparation ci-dessous restent l'historique de
> l'audit.
>
> Documents de préparation des deux lots prioritaires :
> - `docs/planning-week-parity-iso.md` (Batch 00 — semaines ISO / alternance) ;
> - `docs/instrumentist-assignment-safety-audit.md` (Batch 01 — affiliations, disponibilité
>   globale, verrou par instrumentiste).
>
> Base auditée : `origin/main` @ `0e5f22f7` (production v2026.12.05-prod). Rédigé le 2026-12-07.
>
> **Actualisation du 2026-12-23 (reprise de D-194, §17).** Font foi, dans cet ordre : D-197
> (alternance continue, **la parité ISO D-0 / B00-1 / B00-2 est annulée**), D-196 (affiliation obligatoire,
> conflits futurs bloquants sous toutes les politiques, verrou par instrumentiste, multi-salles D-156
> encadré), puis ce document. Les deux sont déployées (`v2026.12.20-prod`). Les passages marqués « ⚠️ D-197 »
> ou « ⚠️ D-196 » ne s'appliquent plus tels quels : voir §17. Plan de reprise et état réel :
> `docs/audits/2026-12-23-reprise-d194-postes-libres.md`.
> Références `B/` = `backend/src/`, `F/` = `frontend/src/app/`, `DEC` = `docs/decisions.md`.

---

## Sommaire

0. Résumé exécutif
1. Audit de l'existant
2. Écarts entre l'existant et le besoin
3. Comparaison des architectures
4. Recommandation architecturale
5. Modèle de données proposé
6. Machines d'états
7. Workflows métier
8. Contrats API envisagés
9. Impacts backend et frontend
10. Impacts notifications
11. Risques et mitigations
12. Spécification UX
13. Matrice de tests
14. Découpage en batches
15. Arbitrages (validés / ouverts)
16. Proposition d'ADR (D-194)
17. Actualisation du 2026-12-23 (D-196, D-197)
Annexe A. Incohérences préexistantes relevées pendant l'audit

---

## 0. Résumé exécutif

**Recommandation : option B « hybride »**, c'est-à-dire :

1. une **entité dédiée `FreeSchedulePost`** (poste libre) qui **réutilise l'embeddable
   `RecurrenceRule`** et un **expanseur de récurrence extrait** (pur, partagé avec le générateur) —
   aucun second moteur de récurrence, aucun chirurgien fantôme, aucun risque pour les ~25 points du
   code qui supposent `SurgeonSchedulePost.surgeon` non nul ;
2. des **occurrences matérialisées sur un horizon glissant dans la table existante
   `released_operating_room_slot`** (« Salles disponibles »), avec une colonne `source`
   (`ABSENCE_RELEASE` | `FREE_POST`) — un seul module Salles disponibles, un seul workflow de
   réservation transactionnel (verrou pessimiste + relecture, prouvé par D-124) ;
3. deux nouvelles entités pour la préaffectation : **`FreePostPreassignmentOffer`** (proposition
   groupée) et **`FreePostPreassignment`** (une ligne par occurrence, statut individuel) — **jamais
   une Mission, jamais un `MissionStatus`** ;
4. un **lecteur unique des engagements d'un instrumentiste** (missions + préaffectations
   acceptées), consommé par `MissionEligibilityService` et `PlanningConflictDetectionService`, plus un
   **verrou par instrumentiste** — la préaffectation acceptée bloque la disponibilité partout ;
5. la **conversion en Mission** passe par un service applicatif contrôlé qui respecte le cycle de
   publication : Mission publiée immédiatement si le mois est déployé, Mission `DRAFT` sinon
   (publiée au déploiement).

**Trois constats bloquants ou urgents de l'audit** (détail en Annexe A) :

- 🔴 **Parité des semaines fausse à partir du 4 janvier 2027** (préexistant, indépendant des postes
  libres) : 2026 a une semaine ISO 53 ; les presets « Semaines paires/impaires » alternent
  strictement toutes les deux semaines depuis une ancre de 2024. Vérifié : à partir de 2027-W01,
  `EVEN_WEEKS` tombe sur les semaines ISO **impaires** et `ODD_WEEKS` sur les **paires**. Tous les
  postes nominatifs existants « pair/impair » sont concernés dès le premier planning de janvier.
  **Décidé le 2026-12-07 (D-0) : parité ISO 8601 stricte, trois modes distincts** — lot
  indépendant Batch 00, `docs/planning-week-parity-iso.md` (8 postes actifs concernés, aucune
  donnée publiée fausse ; échéance : avant la génération de janvier 2027). **Corrigé : D-195,
  déployé le 2026-12-08 (`v2026.12.08-prod`) avant toute génération de janvier.**
- 🟠 **Aucun verrou par instrumentiste** : deux affectations concurrentes de la même personne sur
  deux missions qui se chevauchent peuvent toutes deux réussir aujourd'hui. **Décidé : lot
  indépendant Batch 01**, applicable aux missions existantes, couvrant tous les parcours
  (`docs/instrumentist-assignment-safety-audit.md` §7).
- 🟠 **Affiliation appliquée de quatre façons** (exemption freelance partielle). **Décidé (D-8) :
  affiliation obligatoire pour tous**, règle centralisée au Batch 01 ; en production, l'exemption
  n'a jamais servi (aucun instrumentiste freelance, aucune mission hors affiliation).
- 🟠 **La règle « occupé à telle heure » existe en ~6 copies divergentes** (statuts bloquants
  différents, périmètre de sites différent). Brancher la préaffectation dans chaque copie
  élargirait la dérive : d'où le lecteur unique d'engagements (§4.4).

**Calendrier** : découpage validé en Batches 00 à 05 (§14). Le Batch 00 (parité) est le seul
strictement lié à une date : il doit précéder la génération du planning de janvier 2027.

---

## 1. Audit de l'existant

### 1.1 Postes nominatifs — `SurgeonSchedulePost`

| Élément | Constat | Référence |
|---|---|---|
| Chirurgien | `JoinColumn(nullable: false)`, `surgeon_id INT NOT NULL`, setter non nullable | `B/Entity/SurgeonSchedulePost.php:21-24,79` ; `migrations/Version20260621100000.php:59,77` |
| Autres champs | site (NOT NULL), `type` BLOCK/CONSULTATION, `period` MATIN/APRES_MIDI/JOURNEE, `recurrence` (embeddable), `instrumentist` (binôme par défaut, nullable), `startDate`/`endDate?`, `active`, `createdBy/At` | idem :26-68 |
| Horaires | **pas d'horaires sur le poste** : dérivés de `ShiftPeriodConfig` unique `(site, period)` ; exception si absente | `B/Entity/ShiftPeriodConfig.php:10` ; `PlanningGeneratorServiceV2.php:224-238` |
| Salle | aucune notion de salle physique (seul `Mission.roomLabel`, texte libre) | `Mission.php:161-170` |
| API | `GET/POST /api/planning/surgeon-posts`, `GET/PATCH/DELETE /{id}` (DELETE = désactivation), sans pagination | `SurgeonSchedulePostController.php:30-96` |
| Droits | `PlanningVoter::PLANNING_MANAGE` (manager/admin, sans scoping site) partout | `PlanningVoter.php:11,26` |
| Validation | période configurée sur le site ; binôme actif, rôle instrumentiste, **affilié au site** (pas d'exception freelance ici) ; compatibilité D-152 | `SurgeonSchedulePostService.php:148-249` |
| Split « cette occurrence et les suivantes » | **non implémenté** (freeze §E recommandé, `previousPostId` jamais créé) | `planning-v2-architecture-freeze.md:343-378` |

### 1.2 Récurrence — `RecurrenceRule`

- Embeddable (`B/Entity/RecurrenceRule.php:9`) : `frequency` WEEKLY|MONTHLY, `interval ≥ 1`,
  `weekdays` (ISO 1-7), `anchorDate`, `monthWeeks` (MONTHLY).
- Pair/impair = presets **frontend** : WEEKLY, interval 2, ancre fixe `2024-01-08` (« paires ») ou
  `2024-01-01` (« impaires ») (`F/features/planning-v2/api/recurrencePresets.ts:33-34,63-66`).
- Expansion : `PlanningGeneratorServiceV2::isOccurrenceActive()` (privée, :813),
  `weekPhaseMatches()` (:855), `theoreticalOccurrenceDates(SurgeonSchedulePost, from, to)` (publique,
  :797). **Pure, sans accès base, ne lit jamais le chirurgien** — mais typée sur
  `SurgeonSchedulePost` et logée dans le générateur. Déjà réutilisée par
  `SurgeonAbsenceBlockOccurrenceResolver`, `AbsenceImpactResolver`,
  `AbsenceImpactReconciliationService`.
- Lot D impose « jamais un second moteur de récurrence » (DEC:9367-9370) et confine
  `postOccursOn()`/`theoreticalOccurrenceDates()` à des fichiers autorisés (DEC:14575).
- 🔴 Dérive de parité 2027 : voir Annexe A-1.

### 1.3 Exceptions — `PlanningOccurrenceException`

- Unique `(post_id, occurrence_date)`, `post` NOT NULL `ON DELETE CASCADE` vers
  `surgeon_schedule_post` ; types mutuellement exclusifs CANCELLED / MOVED / TIME_OVERRIDE /
  INSTRUMENTIST_OVERRIDE ; source MANAGER | SURGEON_ABSENCE (`B/Entity/PlanningOccurrenceException.php`).
- Le regroupement des types (freeze §F) n'a jamais été fait.
- **Non réutilisable tel quel pour un poste libre** (FK obligatoire vers un poste nominatif).

### 1.4 Générateur — `PlanningGeneratorServiceV2`

- `preview(month, site|group, ...)` : budget de requêtes constant (posts, absences, missions
  existantes, shift configs, exceptions, paires incompatibles) ; boucle jour × poste.
- `generate()` crée une `PlanningVersion` DRAFT et des Missions DRAFT liées à l'occurrence
  (`Mission.schedulePost` + `scheduleOccurrenceDate`, clé `"postId_Y-m-d"`). **Aucune contrainte
  unique** sur ce couple : l'unicité est un COUNT applicatif (:762-773).
- R-01 appliqué (toute mission non DRAFT ignorée).
- Correspondance des missions existantes par `surgeonId_siteId_date` (:1119-1158) ; `claimMission()`
  renvoie null sans chirurgien (:1182-1184) ; adoption exige chirurgien du poste = chirurgien de la
  mission (:758).
- Le pool des missions existantes est **filtré par les sites de la génération** (:1129) — la preview
  ne voit pas les conflits inter-sites (écart connu, freeze §G) ; `generate()` rattrape via
  `guardInstrumentist()` → `evaluateForReassignment()` (:649-669).
- Hash de preview (R-10) : n'inclut ni type, ni période, ni instrumentiste, ni `active`, ni
  exceptions (:416-458).

### 1.5 Cycle de version et vie du planning

- `PlanningVersionStatus` : DRAFT / ACTIVE / ARCHIVED (pas de statut PREVIEW). Une version = un
  mois calendaire × (un site | un groupe de sites figé `scopeSiteIds`).
- Déploiement (`PlanningDeploymentService::deploy()`) : revalidation (409 `DRAFT_CONFLICTS`),
  archivage de l'ACTIVE précédente, puis **en masse** DRAFT+instrumentiste → ASSIGNED, DRAFT sans
  instrumentiste → OPEN, insertion en masse des `MissionAssignment` (`PLANNING_DEPLOYMENT`), PDF
  async.
- Après déploiement : `MissionPostDeployService::createPostDeploy(?version, actor, site, surgeon,
  ?instrumentist, ...)` → ASSIGNED ou OPEN, audit `MISSION_ADDED_POST_DEPLOY`. Version nullable
  depuis D-124. **Ne lie jamais la mission à une occurrence** de poste.
- Périmètre opérationnel (D-125) : `PlanningVersionOperationalScope` inclut toute mission
  opérationnelle (non DRAFT/DECLARED/REJECTED) du site × période, quelle que soit sa provenance —
  une mission créée hors génération apparaît dans le calendrier, la couverture, le mode
  Modification.
- Invariants (`docs/planning-v2-roadmap.md:97-176`) :
  - **R-01** — « `generate()` only creates or updates DRAFT missions. Statuses OPEN, ASSIGNED,
    SUBMITTED, VALIDATED, CLOSED, IN_PROGRESS, CANCELLED are terminal for the generator — silently
    skipped. »
  - **R-02** — « A manager who needs to remove a slot from a published planning cancels the
    Mission. The Post is untouched. »
  - R-03 couverture calculée ; R-04 toute mutation Mission par le service applicatif ; R-05 audit
    flushé avant dispatch ; R-06 résolveur de préférences toujours consulté ; R-07/R-08 message de
    cycle de vie async ; R-09 contrôleurs orchestrateurs ; R-10 preview sans état ; R-11 aucune
    donnée patient/financière dans les payloads ; R-12 noms snapshotés.
- `MissionStatus` : DRAFT, OPEN, DECLARED, ASSIGNED, REJECTED, SUBMITTED, VALIDATED, CLOSED,
  IN_PROGRESS, CANCELLED, ENCODING_IN_PROGRESS.

### 1.6 Salles disponibles — `ReleasedOperatingRoomSlot` (Lot D, D-124, D-158–D-161, D-177)

| Élément | Constat | Référence |
|---|---|---|
| Identité | une ligne par `(site_id, post_id, occurrence_date)` (UNIQUE) ; `post_id INT NOT NULL` **sans FK** ; `schedule_post_id` FK vers `surgeon_schedule_post` | `B/Entity/ReleasedOperatingRoomSlot.php:68-106` |
| Contenu | période, `startTime/endTime` (snapshot), `surgeon` (libérateur, nullable), `sourceAbsence` (nullable), `status` AVAILABLE/CLAIMED, `claimedBy/At`, `takeoverMission`, `originalMission` | idem :110-170 |
| Création | **uniquement** depuis une absence chirurgien (`ReleasedOperatingRoomSlotService::react()`), insertion DBAL, audit `ROOM_SLOT_MADE_AVAILABLE` (acteur système) | `ReleasedOperatingRoomSlotService.php:74-250` |
| Non-rétractation | aucune suppression ni retrait n'existe (règle Lot D) | DEC:9382-9386 |
| Réservation | `POST /api/available-rooms/{id}/take-over` ; Voter `TAKE_OVER` (chirurgien actif, affilié au site, date future, pas le libérateur — **sans condition de statut**, D-124) ; service : transaction, `lock PESSIMISTIC_WRITE` + `refresh`, garde AVAILABLE sinon 409 `ROOM_SLOT_ALREADY_TAKEN` + `takenBy` | `AvailableRoomsController.php:49-69` ; `ReleasedRoomSlotVoter.php:38-108` ; `ReleasedRoomSlotTakeoverService.php:108-256` |
| Gardes | gardes « libérateur toujours absent » **conditionnées à `slot.surgeon` non nul** ; repreneur non absent, sans conflit (`findConflict` + dérogation double salle D-119) ; horaires connus sinon 409 | idem :155-208 |
| Mission créée | `createPostDeploy(version de la mission d'origine \| null, instrumentist: null)` → OPEN, puis dans la même transaction publication **TARGETED 48 h** à l'instrumentiste habituelle si éligible, sinon POOL (D-177) — **publication immédiate quel que soit l'état du planning** | idem :216-280 ; `RoomTakeoverPriorityService.php` |
| Libération | `POST /{id}/release` (repreneur ou manager) : annule la mission puis CLAIMED → AVAILABLE ; réouverture automatique si le repreneur déclare une absence (`TAKER_ABSENT`) | idem :289-413 |
| Lecture | manager `GET /api/planning/available-rooms` (tous sites) ; chirurgien `GET /api/me/available-rooms[/{id}\|/count]` limité à ses `SiteMembership`, AVAILABLE + celles qu'il a reprises ; historique `/{id}/history` | `AvailableRoomsController.php:71-205` |
| Annonce | `ROOM_SLOT_AVAILABLE` (in-app + push par défaut, e-mail opt-in), BATCH, clé `room_slot:{id}`, **conditionnée à `notifyColleaguesEnabled`** (réglage des absences), texte « Une salle vient de se libérer » | `ReleasedRoomAvailabilityNotifier.php:61-161` |
| Concurrence prouvée | deux chirurgiens sur la même salle, verrou réellement bloquant, deux instrumentistes sur la mission créée, priorité vs expiration | `tests/Integration/RoomTakeoverConcurrencyTest.php`, `RoomTakeoverPriorityConcurrencyTest.php`, `ReleasedRoomPostReplacementConcurrencyTest.php` |
| Frontend | onglet manager `AvailableRoomsTab.tsx` (colonne « Libérée par ») ; page chirurgien `SurgeonAvailableRoomsPage.tsx` (filtres plage/site/période, `?slot=`) ; `ReleasedRoomCard.tsx` (CTA pilotés par `allowedActions`, textes « {chirurgien} absent », « Salle libérée suite à l'absence… ») | `F/features/planning-v2/tabs/AvailableRoomsTab.tsx` ; `F/pages/surgeon/SurgeonAvailableRoomsPage.tsx` ; `F/features/mobile-planning/ReleasedRoomCard.tsx:125,176` |

**Verdict** : la mécanique de réservation (Voter, verrou, création de Mission, libération,
historique, `allowedActions`) tolère déjà une ligne sans chirurgien et sans absence. Ce qui est lié
aux absences : l'identité (`post_id` = id de poste nominatif), la création, la non-rétractation,
l'annonce et les libellés.

### 1.7 Éligibilité — `MissionEligibilityService` et assimilés

- Source unique déclarée (D-057) ; méthodes : `evaluate()` (claim pool), `evaluateForReassignment()`
  (manager, **sans** contrôle d'affiliation, D-101), `evaluateForOffer()` (+ affiliation),
  `findEligibleByMission()` (sollicitation pool, lot), `evaluateAllCandidates()` (sélecteur manager),
  **`evaluateRoster(?site, start, end, ?excludeId, ?surgeon, proposals[], ?type)`** (créneau sans
  mission — déjà adapté à une occurrence de poste libre), `exclusionReasons()` / `isIncompatible*`
  (D-151/D-152).
- `EligibilityReason` (9) : INACTIVE, NO_SITE_MEMBERSHIP, ABSENT, SCHEDULE_CONFLICT,
  ALREADY_ASSIGNED, INCOMPATIBLE_STATUS, REFUSED_FOR_MISSION, MISSION_ALREADY_STARTED,
  SURGEON_INCOMPATIBILITY. Politiques `STRICT_ASSIGNMENT` / `PLANNING_MODIFICATION`
  (`SCHEDULE_CONFLICT` non bloquant en modification de planning).
- Conflit horaire : `m.instrumentist = :u AND chevauchement AND status NOT IN (CANCELLED, REJECTED)`
  — **tous sites, toutes versions**. Dérogation multi-salles D-156 (inopérante sans chirurgien) ;
  *état au 2026-12-07 — depuis D-196 Révision 3, exception encadrée et confirmée : voir §8.5*.
- Absences : `Absence` = **jours entiers** (`dateStart`/`dateEnd`, pas de demi-journée, pas de
  statut d'approbation).
- Freelances : contournent l'exigence d'affiliation dans `evaluate()`, `findEligibleByMission()`,
  `evaluateRoster()` — **mais pas** dans `evaluateAllCandidates()` (INNER JOIN) ni dans
  `PlanningAlertActionService::assertEligible()` (moteur parallèle). Voir Annexe A-2.
- **Aucune réaction** à la suppression d'une affiliation, à la suspension d'un compte
  (`InstrumentistServiceManager`, `UserAdministrationService`).
- Concurrence : `claim()` verrouille la mission + `refresh` ; les mutations manager passent par
  `MissionAssignmentService::inLockedChange()` ; unicité « une affectation ouverte par mission »
  garantie par colonne générée + UNIQUE (D-150). **Aucun verrou par instrumentiste.**

### 1.8 Détection de conflits et alertes

- `PlanningConflictDetectionService` : liste blanche `ACTIVE_STATUSES` (DRAFT, OPEN, DECLARED,
  ASSIGNED, SUBMITTED, VALIDATED, IN_PROGRESS, ENCODING_IN_PROGRESS — **CLOSED exclu**, à l'inverse
  de l'éligibilité) ; alertes persistantes par paire (D-167).
- `PlanningAlert.mission` est **NOT NULL** (`B/Entity/PlanningAlert.php:36-38`) : une alerte ne peut
  pas porter sur une préaffectation sans mission.
- `PlanningAlertService` / `AbsenceImpactService` : alertes, jamais de mutation de mission.

### 1.9 Absences

- Orchestrateur unique `AbsenceImpactCoordinator::process()/delete()` (manager et self-service) :
  résolution des impacts (N3 publiée / N2 brouillon / N1 occurrence sans mission) → réaction sur les
  missions (D-062) → alertes → priorités de reprise → neutralisation des occurrences chirurgien →
  notifications → salles libérées.
- Point d'extension naturel pour la préaffectation : une nouvelle étape dans `process()` et
  `delete()` + un nouveau type d'impact dans `AbsenceImpactResolver`.

### 1.10 Notifications

- `NotificationDispatcher` (D-128/D-131) : seule porte ; résolution des préférences (R-06) ;
  idempotence `sha256(type|destinataire|sujet|épisode)` ; **le sujet peut être une entité non
  Mission** (`subjectType`/`subjectId`) ; `dispatchBatch()` regroupe e-mail et push par
  (destinataire, type, corrélation) — déjà utilisé par le pool, les salles, les absences.
- `NotificationType` : VARCHAR, **≤ 32 caractères** ; `audienceRoles()` est un `match` exhaustif
  (tout nouveau cas doit y être mappé) ; défauts par type dans
  `DefaultNotificationPreferenceResolver` (`EMAIL_ON_BY_DEFAULT`, `PUSH_ON_BY_DEFAULT`).
- Centre de notifications (D-188) : titre, corps, `businessState` (INFO / ACTION_REQUIRED / DONE) et
  `targetUrl` calculés serveur (`NotificationPresenter`, `NotificationTargetResolver`) ; un type
  actionnable exige une entrée `ACTIONABLE_TYPES` + un résolveur d'état.
- Aucune action dans l'e-mail/push : toute action se fait sur la page cible.
- Patrons acceptation/refus réutilisables : demande nominative D-125 (`MissionPublication`
  TARGETED, `claim` / `decline-offer`) et priorité 48 h D-177 — **tous mission par mission, aucun
  par occurrence de récurrence**.
- `MAIL_SAFE_MODE` (D-061) : inchangé.
- Gardes d'architecture : `EmailThroughDispatcherTest`, `NotificationChannelsThroughDispatcherTest`,
  `OpenMissionPoolSingleEntryTest`, `ActivityCoverageTest` (toute nouvelle entité doit être classée
  GOVERNED / JOURNALED / EXCLUDED), `MissionInstrumentistWriteArchitectureTest`.

### 1.11 RBAC et traçabilité

- Rôles ADMIN / MANAGER / SURGEON / INSTRUMENTIST (+ MEDVUE_INTEGRATION) ; **pas de
  `role_hierarchy`** ; « freelance » = `User.employmentType`, pas un rôle.
- Ce qu'un chirurgien peut faire aujourd'hui : demander une mission (`SurgeonMissionRequest`,
  jamais une Mission sans manager, D-099), **reprendre une salle disponible (crée une Mission OPEN
  via service contrôlé, D-124/D-177)**, refuser une affectation (D-151), bloquer un instrumentiste
  (D-152), encoder (D-154/D-155).
- `docs/spec.md` §1/§3 : « Surgeons can NEVER create missions » — la reprise de salle (D-124) y
  déroge déjà de fait sans que la spec ait été amendée (Annexe A-12). La réservation d'un poste
  libre relève du même mécanisme : l'ADR proposée clarifie la règle.
- `allowedActions` : deux formes coexistent (liste de chaînes pour les missions, carte de booléens
  pour les salles).
- Audit : `AuditService::record()` / `recordGlobal()` miroités dans `activity_event` ; registre de
  domaines par préfixe ; describers H5b pour les entités gouvernées (`SurgeonSchedulePostDescriber`
  existe).

### 1.12 Finances, heures, statistiques, exports

| Consommateur | Sélection | Effet d'une entité non-Mission |
|---|---|---|
| `FinancialCalculationService`, `FirmInvoiceService`, `InstrumentistStatementService` | Missions `VALIDATED` + lignes de calcul | exclue par construction |
| `MyHoursService` (D-179), `InstrumentistHoursService` (D-180/D-189 PDF) | Missions `SUBMITTED/VALIDATED/CLOSED` de l'instrumentiste | exclue |
| `SurgeonActivityService` | `VALIDATED/CLOSED` | exclue |
| `FinancialStatisticsQueryService` (D-186) | activité : **toute mission `status <> 'CANCELLED'`** | exclue — **mais une Mission DRAFT de réservation y serait comptée** (voir §11 R-9) |
| PDF planning, diff, déploiement | Missions uniquement (freeze §D) | exclue |

Conclusion : une préaffectation modélisée hors `Mission` est **structurellement exclue** de la
facturation, des heures, des statistiques et des exports. Un nouveau `MissionStatus` serait au
contraire risqué (compté par les stats, bloquant en éligibilité, 11 `match` à revoir, unions
frontend).

### 1.13 Frontend

- Planning V2 manager : `F/pages/manager/planning/PlanningV2Page.tsx`, onglets en état local
  (`posts`, `generate`, `alerts`, `rooms`, `settings`), React Query v5, API
  `F/features/planning-v2/api/planningV2.api.ts`.
- Onglet Postes (`tabs/SurgeonPostsTab.tsx`, 437 lignes, **aucun test**) : trois dispositions
  (split / cartes / lignes) ; colonne gauche = boutons inline groupés **par `post.surgeon.id`**
  (:91-100) — un poste sans chirurgien ferait planter le groupement ; sélection en état local ;
  panneau droit = `PostCard` ; formulaire `PostFormDialog.tsx` (chirurgien obligatoire, éditeur de
  récurrence inline **réutilisable** car fondé sur `recurrencePresets.ts`, pur) ;
  `ExceptionsSheet.tsx` (en-tête = chirurgien).
- Design system : MUI 7.3.6, jetons dédiés `features/planning-v2/theme/tokens.ts`, `PersonAvatar`,
  **`EmptyAvatar`** (cercle pointillé « personne »), `SideList.tsx` (généralisation de la colonne,
  inutilisée), styles pointillés existants (tuile « Ajouter », puce « À assigner »). **Aucun
  `Accordion` MUI utilisé dans l'application.**
- Sélecteurs d'éligibilité : `useRosterEligibility` / `fetchRosterEligibility` (`surgeonId`
  optionnel), libellés `api/eligibilityReasons.ts` (`candidateGhostLabel`, jamais recalculés
  côté client).
- Planning instrumentiste : `F/pages/instrumentist/PlanningPage.tsx` (primitives
  `features/mobile-planning/planningPrimitives.tsx` : `WeekStrip`, `MonthGrid`, `MissionListRow`) ;
  pastille calculée localement (`missionRowStatus`) ; **aucun élément non-mission** affiché (pas même
  les absences). Précédent de mélange : le planning chirurgien intègre les salles disponibles
  (`SurgeonPlanningPage.tsx:209-254`).
- Offres instrumentiste : `OffersPage.tsx` (« Pour vous » / « Proposée », accepter = claim,
  refuser).

---

## 2. Écarts entre l'existant et le besoin

| # | Besoin | Existant | Écart |
|---|---|---|---|
| E1 | Poste récurrent sans chirurgien | Poste = chirurgien obligatoire (BDD, entité, API, ~25 usages) | Nouveau concept nécessaire |
| E2 | Récurrence réutilisée | Expansion pure mais typée `SurgeonSchedulePost`, privée au générateur | Extraction d'un expanseur partagé (sans changement de comportement) |
| E3 | Exceptions ponctuelles d'un poste libre | `PlanningOccurrenceException` liée par FK obligatoire au poste nominatif | Porter l'exception sur l'occurrence matérialisée (§5.3) |
| E4 | Horaires propres au poste | Horaires dérivés de `ShiftPeriodConfig` | Snapshot d'horaires sur le poste libre (défaut = configuration du site) |
| E5 | Alimenter « Salles disponibles » | Table liée aux absences, création uniquement par absence | Colonne `source`, FK `free_post_id`, nouvelle voie d'écriture, nouvelle clé d'unicité |
| E6 | Retirer une occurrence (désactivation, modification) | Non-rétractation absolue (Lot D) | Statut `WITHDRAWN` réservé à la source `FREE_POST` (ADR) |
| E7 | Réservation transactionnelle, au plus une Mission | Verrou + relecture prouvés ; **pas d'UNIQUE sur `takeover_mission_id`** | Ajouter l'unicité en base |
| E8 | Respect du cycle de publication | Reprise de salle = publication immédiate | Règle de publication selon l'état du mois (§7.5) |
| E9 | Préaffectation conditionnelle, réponse par occurrence, proposition groupée | Offres nominatives mission par mission | Nouveau domaine (offre groupée + ligne par occurrence) |
| E10 | Préaffectation acceptée bloquante partout | Conflits = Missions uniquement, 6 copies divergentes | Lecteur unique d'engagements + nouveau motif bloquant |
| E11 | Sérialisation des engagements d'une personne | Aucun verrou par instrumentiste | Verrou par instrumentiste dans toutes les voies d'engagement |
| E12 | Réaction absences / affiliations / suspension | Absences : oui (missions) ; affiliations, suspension : aucune réaction | Nouvelles étapes de réaction |
| E13 | Affichage planning instrumentiste | Missions seulement | Source supplémentaire « préaffectations acceptées », style distinct |
| E14 | Notifications groupées pour une récurrence | `dispatchBatch` existe | Nouveaux types, regroupement par offre |
| E15 | Accordéons Chirurgiens / Postes libres | Colonne inline groupée par chirurgien, pas d'Accordion | Refonte contenue de la colonne |
| E16 | Conversion nominatif → libre à une date | Split jamais implémenté | Opération dédiée, non destructive |
| E17 | Alertes manager sur préaffectations | `PlanningAlert.mission` NOT NULL | Pas d'alerte persistante sans mission : notification + compteur « à traiter » (§10) |

---

## 3. Comparaison des architectures

### Option A — étendre `SurgeonSchedulePost` (`kind` NOMINATIVE | FREE, chirurgien nullable)

- `surgeon_id` devient nullable + `kind` + `title` + horaires optionnels.
- Avantages : un seul CRUD, une seule liste, exceptions et split réutilisables, expansion déjà typée.
- Inconvénients décisifs :
  - **~25 points de code** lisent `post->getSurgeon()->getId()` ou cherchent des postes par
    `p.surgeon` (générateur :101, :240-242, :427, :1387, :1401 ; contrôleur ; résolveurs
    d'absence ; `ReleasedRoomCapacityMatcher` ; `AbsenceImpactResolver` ; adoption :758 ;
    `PreviewLineResponse.surgeonId int`). Chacun devrait filtrer `kind = NOMINATIVE` — un oubli =
    **génération de Missions sans chirurgien** (invariant n°1 violé) ou crash.
  - Le générateur devrait exclure explicitement les postes libres de toute requête : régression
    silencieuse si une nouvelle requête l'oublie demain.
  - Mélange de deux sémantiques (intention d'un chirurgien vs capacité offerte) dans un objet que
    R-02 déclare « intention future d'un chirurgien ».
  - Migration modifiant une colonne NOT NULL d'une table centrale ; rollback plus délicat (D-187).

### Option B — entité dédiée `FreeSchedulePost` + mutualisation

- Nouvelle table ; **réutilise l'embeddable `RecurrenceRule`** et un **expanseur extrait**
  (`RecurrenceExpander::occurrences(RecurrenceRule, start, ?end, from, to)`), dont le générateur
  devient lui aussi client (refactoring à comportement identique, tests de caractérisation).
- Avantages : zéro impact sur les chemins nominatifs (le générateur ne voit jamais un poste libre) ;
  modèle métier explicite ; migrations purement additives ; rollback = ignorer les tables.
- Inconvénients : un second CRUD (contrôleur, voter, formulaire) ; exceptions à porter autrement
  (résolu par la matérialisation, §5.3) ; la conversion nominatif → libre devient une opération
  inter-entités (c'est aussi plus honnête : on change de nature).

### Option C — occurrences virtuelles (calculées à la volée, rien de matérialisé avant réservation)

- Avantage : aucune ligne pour les postes sans fin.
- Rédhibitoire : la préaffectation **par occurrence** et le verrou de réservation exigent une ligne ;
  la liste « Salles disponibles », ses filtres, sa pagination et son historique supposent des
  lignes. On rematérialiserait de toute façon au premier usage, avec des courses à la création.

### Grille

| Critère | A — extension | B — dédiée (+ matérialisation dans les salles) | C — virtuelle |
|---|---|---|---|
| Risque de régression | **Élevé** (~25 usages du chirurgien) | **Faible** (additif) | Moyen |
| Complexité de migration | NOT NULL → NULL sur table centrale | Tables + colonnes nullables | Faible |
| Duplication | Faible | Faible si l'expanseur est extrait | Faible |
| Cohérence du modèle | Faible (deux sens dans un objet) | **Forte** | Moyenne |
| Maintenabilité | Filtre `kind` à ne jamais oublier | Frontières nettes | Logique éparse |
| Transactions | Idem | **Verrou de ligne prouvé (D-124)** | Course à la matérialisation |
| Intégration Planning V2 | Directe mais dangereuse | Par l'onglet Salles + adoption explicite au générateur | Difficile |
| Performances | Inchangées | +1 requête bornée par horizon | Calcul à chaque lecture |
| PDF / exports / stats / facturation | Risque si un poste libre produit une Mission sans chirurgien | **Aucun impact** (rien n'est une Mission avant réservation) | Aucun impact |

---

## 4. Recommandation architecturale

### 4.1 Retenir l'option B, avec matérialisation dans les Salles disponibles

1. **`FreeSchedulePost`** porte la capacité récurrente (titre, site, période, horaires, dates,
   récurrence, statut, instrumentiste préaffecté souhaité).
2. **`RecurrenceExpander`** (service pur) : extrait de `PlanningGeneratorServiceV2`
   (`isOccurrenceActive`, `weekPhaseMatches`, branche mensuelle), consommé par le générateur, les
   résolveurs d'absence et les postes libres. `theoreticalOccurrenceDates(SurgeonSchedulePost, …)`
   devient une façade. **Aucun changement de comportement** (la question de parité, Annexe A-1, est
   tranchée séparément).
3. **Occurrences = lignes `released_operating_room_slot` de source `FREE_POST`**, matérialisées sur
   un horizon glissant (§4.3). Un seul onglet, un seul endpoint de réservation, un seul Voter, une
   seule logique de verrou.
4. **Réservation** : l'endpoint existant `POST /api/available-rooms/{id}/take-over` ;
   `ReleasedRoomSlotTakeoverService` délègue la branche `FREE_POST` à un
   **`FreePostReservationService`** (création de la Mission selon le cycle de publication, conversion
   de la préaffectation). La branche `ABSENCE_RELEASE` reste **strictement inchangée** (D-124/D-177).
5. **Préaffectation** : `FreePostPreassignmentOffer` + `FreePostPreassignment`, écrites par un seul
   service `FreePostPreassignmentService` (patron D-150 « un seul écrivain »).
6. **Engagements** : `InstrumentistCommitmentReader` (§4.4) + `InstrumentistScheduleLock` (§4.5).

### 4.2 Pourquoi ne pas créer de chirurgien fantôme ni de Mission DRAFT par occurrence libre

- Un chirurgien fantôme fausserait affiliations, notifications, statistiques, PDF et incompatibilités
  (interdit par le besoin).
- Une Mission DRAFT par occurrence libre violerait l'invariant « aucune mission avant réservation »,
  serait comptée par les statistiques (`<> 'CANCELLED'`) et bloquerait l'éligibilité.

### 4.3 Horizon de matérialisation

- Constante configurable `FREE_POST_HORIZON_WEEKS` (recommandation : **13 semaines**, ≈ un trimestre,
  couvre toujours le mois courant + les deux suivants, cohérent avec la génération mensuelle).
- Matérialisation idempotente (`INSERT … ON DUPLICATE KEY` / collision ignorée, patron D-159) :
  à la création/modification/réactivation du poste (synchrone, dans la transaction) et par une
  commande quotidienne `app:free-posts:materialize` (cron).
- Les occurrences au-delà de l'horizon n'existent pas encore : elles ne sont ni réservables ni
  préaffectables (affiché à l'écran : « Dates proposées jusqu'au … »).
- Un poste sans date de fin ne produit donc jamais plus de ~13 lignes actives par jour de semaine
  récurrent.

### 4.4 Lecteur unique des engagements d'un instrumentiste

`InstrumentistCommitmentReader` (lecture seule) renvoie, pour une ou plusieurs personnes et une
fenêtre, la liste des **engagements bloquants** :

- Missions dont l'instrumentiste est la personne, statut bloquant (ensemble **actuel** de
  `MissionEligibilityService`, inchangé dans ce chantier — la divergence avec
  `ACTIVE_STATUSES` est documentée, Annexe A-3, pas corrigée en silence) ;
- Préaffectations `ACCEPTED` (date + horaires snapshotés de l'occurrence), **hors** occurrence déjà
  convertie (pas de double blocage : `CONVERTED` ne bloque plus, la Mission prend le relais).

Consommateurs :

| Consommateur | Usage |
|---|---|
| `MissionEligibilityService` (`hasScheduleConflict`, requêtes de lot de `findEligibleByMission`, `evaluateAllCandidates`, `evaluateRoster`) | Nouveau motif **`PREASSIGNMENT_CONFLICT`**, bloquant **sous toutes les politiques** (y compris `PLANNING_MODIFICATION`) : le manager doit libérer explicitement la préaffectation avant d'affecter une mission concurrente |
| `PlanningConflictDetectionService` (`findConflict`) | Même source — réservation chirurgien, demande chirurgien acceptée |
| `PlanningGeneratorServiceV2` (preview) | Une requête de plus (préaffectations acceptées des instrumentistes du périmètre, **tous sites**) → ligne `CONFLICT` avec `blockedReason = PREASSIGNMENT_CONFLICT` ; `generate()` rattrapé par `guardInstrumentist()` |
| Évaluation d'une préaffectation (sélection, envoi, acceptation) | `evaluateRoster(site, start, end, …)` enrichi de la même source |

> ⚠️ D-196 (2026-12-08, déployée le 2026-12-20) : un conflit horaire sur un engagement futur est
> désormais **bloquant sous toutes les politiques**, `PLANNING_MODIFICATION` comprise (D-091 révisé).
> L'argument ci-dessous ne justifie donc plus un motif distinct : voir §17.3.

Pourquoi un nouveau motif plutôt que `SCHEDULE_CONFLICT` : `SCHEDULE_CONFLICT` n'est **pas
bloquant** sous `PLANNING_MODIFICATION` ; or le besoin exige qu'une préaffectation acceptée ne soit
« jamais ignorée silencieusement lors de la génération d'un autre planning ». Le détail du conflit
(`conflict.kind = PREASSIGNMENT`, site, horaires, titre du poste) est sérialisé par
`serializeCandidate()` comme les autres conflits.

**Les copies parallèles** (`PlanningAlertActionService::assertEligible`, `hasConflictFast` de la
preview, `MissionListAnnotator`) : la preview est branchée (ci-dessus) ; `assertEligible` doit
déléguer à `MissionEligibilityService` (batch 2) — sinon une réaffectation depuis une alerte
contournerait la préaffectation. `MissionListAnnotator` (affichage) est aligné en lecture.

### 4.5 Verrou par instrumentiste

`InstrumentistScheduleLock::acquire(int ...$instrumentistIds)` : `SELECT id FROM user WHERE id IN
(…) ORDER BY id FOR UPDATE`, dans la transaction de l'appelant, **après** le verrou de la ligne
métier (mission ou occurrence) — ordre global : ligne métier → instrumentistes par id croissant →
évite les interblocages. Puis relecture des engagements sous verrou.

Voies concernées : acceptation de préaffectation, conversion en mission, `claim()`, `assign()`,
`reassign()`, `relay()`, `assignDirectly()`, `createPostDeploy()` avec instrumentiste, restauration
après absence, affectation de brouillon (`assignInstrumentistDraft`), déploiement (verrou en lot sur
les instrumentistes de la version, au moment de la revalidation).

> ⚠️ **Changement de comportement de l'existant** : ce verrou ferme aussi la course actuelle « deux
> missions qui se chevauchent affectées en même temps à la même personne ». Il doit faire l'objet
> d'un test de concurrence sur deux connexions réelles. **Validé (D-12) : lot indépendant Batch 01**,
> inventaire des parcours dans `docs/instrumentist-assignment-safety-audit.md` §7.

### 4.6 Conversion et cycle de publication

La réservation crée **toujours exactement une Mission**, par `FreePostReservationService`, dans la
transaction de la réservation, liée à l'occurrence par `takeover_mission_id` (UNIQUE). Son statut
dépend de l'état du planning du site pour le mois de l'occurrence :

| État du planning (site × mois de l'occurrence) | Mission créée | Publication |
|---|---|---|
| Une version **ACTIVE** couvre la date | via `createPostDeploy(version ACTIVE, …)` → **ASSIGNED** (cas A) ou **OPEN** (cas B/C/D) | immédiate (voie post-déploiement existante, D-052) |
| Seule une version **DRAFT** couvre la date | Mission **DRAFT** rattachée à cette version brouillon, instrumentiste = préaffecté éligible (cas A) ou vide | au déploiement de la version (DRAFT → ASSIGNED / OPEN en masse, inchangé) |
| Aucune version | Mission **DRAFT**, `planningVersion = null`, origine `FREE_POST_RESERVATION` | `generate()` l'**adopte** dans la nouvelle version (adoption explicite par l'occurrence, pas par le chirurgien du poste), puis déploiement |

- R-01 respecté : le générateur ne fait qu'adopter une Mission DRAFT ; il ne la régénère ni ne la
  modifie au-delà du rattachement.
- R-02 respecté : la réservation ne modifie jamais le `FreeSchedulePost`.
- La préaffectation acceptée et éligible est **convertie** dans la même transaction (`CONVERTED`,
  `convertedMission`) : la Mission (DRAFT ou ASSIGNED) porte désormais l'engagement — un seul
  blocage.
- Une Mission DRAFT de réservation n'a pas de `MissionAssignment` (invariant D-150) ; l'affectation
  naît au déploiement (`PLANNING_DEPLOYMENT`). Variante à arbitrer : nouvelle source
  `PREASSIGNMENT_CONVERTED` pour tracer l'origine volontaire (§15.2, D-11).
- Le chirurgien est informé de l'état : « Réservation confirmée — mission publiée » ou « Réservation
  confirmée — la mission sera publiée avec le planning de février ».
- Alternative plus simple (publication toujours immédiate, comme D-177) : présentée en §15.2, D-4 option (b),
  **non recommandée** car contraire à l'exigence « ne pas publier prématurément ».

---

## 5. Modèle de données proposé

> Noms indicatifs. Tous les ajouts sont **additifs** (nouvelles tables, colonnes nullables, valeurs
> d'enum VARCHAR sans migration). Rollback code seul compatible (D-187) : l'ancien code ignore les
> nouvelles colonnes ; les lignes de source `FREE_POST` doivent alors être masquées — voir §11 R-10.

### 5.1 `free_schedule_post` — `FreeSchedulePost`

| Colonne | Type | Null | Notes |
|---|---|---|---|
| `id` | INT PK | non | |
| `title` | VARCHAR(120) | non | personnalisable ; suggestion serveur (§12.3) |
| `site_id` | FK `hospital` | non | |
| `type` | `MissionType` | non | BLOCK par défaut |
| `period` | `ShiftPeriod` | non | |
| `start_time`, `end_time` | TIME | non | défaut = `ShiftPeriodConfig` du site, modifiable ; snapshot copié sur chaque occurrence |
| `recurrence_*` | embeddable `RecurrenceRule` | non | identique aux postes nominatifs |
| `start_date` | DATE | non | |
| `end_date` | DATE | oui | |
| `status` | VARCHAR(16) `FreePostStatus` | non | `ACTIVE` / `INACTIVE` (transitions par endpoints dédiés) |
| `preassigned_instrumentist_id` | FK `user` | oui | instrumentiste **souhaité** ; n'est jamais une affectation |
| `standing_acceptance` | BOOL | non | défaut false — option « accepter automatiquement les futures dates » — recommandation : ne pas construire tant que non demandée (§15.2, D-9) |
| `converted_from_post_id` | FK `surgeon_schedule_post` | oui | traçabilité de la conversion nominatif → libre |
| `created_by_id`, `created_at`, `updated_at` | | | |

Index : `(site_id, status)`. Entité **GOVERNED** (describer H5b, diff de champs dans le journal).

### 5.2 `released_operating_room_slot` — ajouts (occurrences)

| Colonne | Changement | Notes |
|---|---|---|
| `source` | **nouvelle** VARCHAR(24) NOT NULL DEFAULT `'ABSENCE_RELEASE'` | `ABSENCE_RELEASE` \| `FREE_POST` ; toutes les lignes existantes = `ABSENCE_RELEASE` |
| `free_post_id` | **nouvelle** FK `free_schedule_post` nullable, `ON DELETE RESTRICT` | jamais de suppression silencieuse |
| `post_id` | NOT NULL → **nullable** | NULL pour `FREE_POST` ; l'UNIQUE existant `(site_id, post_id, occurrence_date)` tolère plusieurs NULL (MySQL) |
| UNIQUE `uniq_slot_free_post_date (free_post_id, occurrence_date)` | **nouveau** | identité d'une occurrence libre |
| UNIQUE `uniq_slot_takeover_mission (takeover_mission_id)` | **nouveau** | une Mission ne sert qu'une réservation ; double clic / retry / concurrence → au plus une Mission |
| `status` | + `WITHDRAWN` (VARCHAR) | **réservé à `FREE_POST`** (garde dans l'entité) ; exception, désactivation, modification |
| `withdrawn_at`, `withdrawn_reason` | **nouvelles**, nullables | `MANAGER_EXCEPTION`, `POST_DEACTIVATED`, `POST_CHANGED`, `POST_ENDED`, `CONVERSION_KEEPS_MISSION` |
| `start_time`, `end_time` | inchangées | pour `FREE_POST`, toujours renseignées (snapshot du poste, modifiable par occurrence = exception horaire) |
| `surgeon_id`, `source_absence_id`, `original_mission_id`, `schedule_post_id` | inchangées | toujours NULL pour `FREE_POST` |

Contraintes applicatives (entité + test) : `source = FREE_POST ⇔ free_post_id IS NOT NULL ⇔
post_id IS NULL` ; `WITHDRAWN ⇒ source = FREE_POST`.

> **Note** — vérifier avant migration (copie assainie de production) qu'aucune ligne existante n'a
> `post_id` ambigu ; la migration ne modifie aucune ligne existante hormis la valeur par défaut de
> `source`.

### 5.3 Exceptions d'un poste libre

Pas de nouvelle table : **l'exception est portée par l'occurrence matérialisée**.

- Annulation ponctuelle → occurrence `WITHDRAWN` (`MANAGER_EXCEPTION`) ; restauration → `AVAILABLE`.
- Horaire différent → `start_time`/`end_time` de l'occurrence.
- Exception au-delà de l'horizon → l'occurrence est matérialisée par anticipation (dans la limite de
  la date de fin du poste ou d'un an).
- Le « déplacement » (MOVED) n'est pas proposé pour un poste libre : retirer une date et, si besoin,
  créer un poste libre ponctuel (`start_date = end_date`). Recommandation, §15 (non bloquant).

### 5.4 `free_post_preassignment_offer` — `FreePostPreassignmentOffer`

Proposition groupée envoyée à **un** instrumentiste pour **un** poste libre et un lot de dates.

| Colonne | Type | Notes |
|---|---|---|
| `id` | PK | |
| `free_post_id` | FK NOT NULL | |
| `instrumentist_id` | FK `user` NOT NULL | |
| `created_by_id`, `created_at` | | manager auteur (destinataire des réponses) |
| `kind` | VARCHAR(16) | `INITIAL` \| `EXTENSION` (nouvelles dates de l'horizon glissant) \| `CHANGE` (re-confirmation) |
| `response_deadline` | DATETIME nullable | §15.2, D-3 |
| `closed_at` | DATETIME nullable | toutes les lignes ont reçu une réponse ou ont expiré |

### 5.5 `free_post_preassignment` — `FreePostPreassignment`

Une ligne par (occurrence, instrumentiste, proposition) ; **jamais supprimée**.

| Colonne | Type | Notes |
|---|---|---|
| `id` | PK | |
| `offer_id` | FK NOT NULL | |
| `occurrence_id` | FK `released_operating_room_slot` NOT NULL | source `FREE_POST` uniquement |
| `instrumentist_id` | FK NOT NULL | dénormalisé pour les requêtes d'engagement |
| `status` | VARCHAR(16) `PreassignmentStatus` | §6.3 |
| `responded_at` | DATETIME nullable | |
| `ended_at`, `end_reason`, `ended_by_id` | nullables | `end_reason` (`PreassignmentEndReason`) : `MANAGER_RELEASED`, `INSTRUMENTIST_WITHDREW`, `ABSENCE`, `MEMBERSHIP_REMOVED`, `ACCOUNT_SUSPENDED`, `CONFLICT_AT_RESERVATION`, `SURGEON_INCOMPATIBILITY`, `POST_CHANGED`, `OCCURRENCE_WITHDRAWN`, `RESPONSE_DEADLINE`, `RELEASE_DEADLINE`, `OCCURRENCE_PASSED`, `SUPERSEDED` |
| `converted_mission_id` | FK `mission` nullable, UNIQUE | |
| `active_occurrence_key` | **colonne générée stockée** = `occurrence_id` si `status IN ('PENDING','ACCEPTED')`, sinon NULL ; **UNIQUE** | au plus une préaffectation vivante par occurrence, garanti par la base (patron D-150/D-152) |
| `created_at` | | |

Index : `(instrumentist_id, status)`, `(occurrence_id, status)`.

**Pourquoi l'horaire n'est pas copié sur la ligne** : il vit sur l'occurrence (source unique) ; une
modification d'horaire de l'occurrence déclenche la règle de re-confirmation (§7.3).

### 5.6 Liens avec les Missions et historique

- Occurrence → Mission : `released_operating_room_slot.takeover_mission_id` (existant, + UNIQUE).
- Préaffectation → Mission : `converted_mission_id`.
- Mission → occurrence : pas de nouvelle colonne sur `mission` (la relation inverse suffit ;
  `Mission.schedulePost` reste réservé aux postes nominatifs).
- Mission DRAFT orpheline de réservation retrouvée par le générateur via
  `slot.takeover_mission_id` (source `FREE_POST`, statut CLAIMED, mission DRAFT sans version).
- Historique : `AuditEvent` (`recordGlobal` pour les événements sans mission, `record` sur la
  Mission après conversion) miroité dans `activity_event` ; nouveau domaine `FREE_POST_*` dans
  `ActivityEventTypeRegistry`. Nouveaux types d'audit :
  `FREE_POST_CREATED/UPDATED/DEACTIVATED/REACTIVATED/CONVERTED_FROM_POST` (journal gouverné),
  `FREE_POST_OCCURRENCE_WITHDRAWN/RESTORED/RESCHEDULED`, `ROOM_SLOT_MADE_AVAILABLE` (réutilisé,
  `source: FREE_POST`), `ROOM_SLOT_TAKEN_OVER` (réutilisé, + `freePostId`, `preassignmentOutcome`),
  `FREE_POST_PREASSIGNMENT_OFFERED/ACCEPTED/REFUSED/RELEASED/EXPIRED/CONVERTED`.
  Noms snapshotés (R-12), aucune donnée patient (R-11).

### 5.7 Schéma relationnel

```
FreeSchedulePost (1) ──< (N) ReleasedOperatingRoomSlot [source = FREE_POST]
        │                         │ takeover_mission_id (UNIQUE) ──> Mission (0..1)
        │                         │
        └──< (N) FreePostPreassignmentOffer ──< (N) FreePostPreassignment >── (1) occurrence
                                                         │ converted_mission_id (UNIQUE) ──> Mission
SurgeonSchedulePost (0..1) <── converted_from_post_id ── FreeSchedulePost
```

---

## 6. Machines d'états

### 6.1 Poste libre (`FreePostStatus`)

```
            create (manager)
                 │
                 ▼
   ┌────────── ACTIVE ◀──────────┐
   │ deactivate        reactivate│
   ▼                             │
INACTIVE ────────────────────────┘
```

- `deactivate` : occurrences futures `AVAILABLE` → `WITHDRAWN (POST_DEACTIVATED)` ; préaffectations
  vivantes de ces occurrences → `RELEASED (OCCURRENCE_WITHDRAWN)` ; occurrences `CLAIMED`
  **inchangées** (la réservation est une réalité, analogue R-02).
- `reactivate` : rematérialisation de l'horizon ; les occurrences retirées par désactivation
  redeviennent `AVAILABLE` ; **aucune préaffectation n'est recréée automatiquement** (nouvelle
  proposition explicite).
- Fin de validité (`end_date` passée) : état dérivé « terminé », pas un statut.

### 6.2 Occurrence de source `FREE_POST` (`ReleasedRoomSlotStatus`)

```
            matérialisation
                  │
                  ▼
   withdraw  ┌─AVAILABLE─┐  take-over (chirurgien, verrou)
 ┌───────────┤           ├──────────────────────────────┐
 ▼           └─────▲─────┘                              ▼
WITHDRAWN ─restore─┘   ▲                             CLAIMED
                       └──── release (chirurgien/manager, mission annulée) ┘
                       └──── absence du chirurgien réservataire (TAKER_ABSENT)
```

- `WITHDRAWN` n'est jamais réservable ; une occurrence passée n'est plus modifiable.
- `release` : `FreePostReservationService` annule la Mission par `MissionPostDeployService::cancel()`
  si publiée, ou l'annule en brouillon (DRAFT → CANCELLED) si non publiée ; `CLAIMED → AVAILABLE`.
- Après `release`, la préaffectation éventuellement convertie **n'est pas ressuscitée** ; voir §15,
  D-2 (option : re-proposer automatiquement à la même personne en `PENDING`).

### 6.3 Préaffectation (`PreassignmentStatus`)

```
                 envoi (manager)
                      │
                      ▼
   withdraw ┌──── PENDING ────┐ refuse (instrumentiste)
  (manager) │        │        └────────────────▶ REFUSED  (terminal)
            │        │ accept (instrumentiste, verrou, éligible)
            │        ▼
            │     ACCEPTED ──── réservation (éligible) ────▶ CONVERTED (terminal)
            │        │
            │        ├── release (manager | instrumentiste si autorisé | réaction système)
            │        ▼
            └──▶ RELEASED (terminal, end_reason)
   PENDING ── échéance de réponse / occurrence passée ──▶ EXPIRED (terminal)
   ACCEPTED ── délai de libération sans réservation / occurrence passée ──▶ EXPIRED (terminal)
```

| Statut | Bloque la disponibilité | Visible planning instrumentiste | Notes |
|---|---|---|---|
| `PENDING` | Non | Non (écran « Propositions ») | |
| `ACCEPTED` | **Oui** (tous sites) | Oui, style pointillé | |
| `REFUSED` | Non | Non | n'empêche pas une nouvelle proposition ultérieure (`SUPERSEDED` n'existe que pour l'offre) |
| `RELEASED` | Non | Non | `end_reason` obligatoire |
| `EXPIRED` | Non | Non | |
| `CONVERTED` | Non (la Mission bloque) | Remplacée par la Mission | `converted_mission_id` obligatoire |

Statuts confrontés à l'existant : alignés sur `MissionAssignment` (fin unique, jamais rouverte,
nouvelle ligne pour une nouvelle proposition) ; `WITHDRAWN` d'une proposition en attente est
modélisé comme `RELEASED (MANAGER_RELEASED)` pour garder la liste du besoin (6 statuts).
**Aucun ajout à `MissionStatus`.**

### 6.4 Proposition groupée

`open` tant qu'une ligne est `PENDING` ; `closed_at` posé quand plus aucune ligne n'est `PENDING`.

---

## 7. Workflows métier

### 7.1 Création d'un poste libre (manager)

1. Formulaire (titre suggéré, site, période → horaires par défaut, dates, récurrence, instrumentiste
   préaffecté facultatif).
2. `FreeSchedulePostService::create()` (transaction) : validations (période configurée sur le site,
   dates, récurrence) → persistance → matérialisation de l'horizon → audit.
3. Si un instrumentiste est choisi : création de la proposition groupée (§7.2) **après** commit.
4. Annonce aux chirurgiens (§10) : **une** notification par chirurgien affilié au site
   (« Nouveau poste libre : Mercredi impair – Delta, à partir du 6 janvier ») — jamais une par
   occurrence. Indépendante du réglage `notifyColleaguesEnabled` des absences (§15.2, D-13).

### 7.2 Proposition de préaffectation (manager → instrumentiste)

1. Sélection : `GET …/preassignment-candidates?from&to` → éligibilité **par date** (§12.4).
2. Envoi : `POST …/preassignment-offers {instrumentistId, dates[]|from/to}` →
   `FreePostPreassignmentService::offer()` : pour chaque date, `evaluateRoster()` + engagements
   (§4.4) ; seules les dates **sélectionnables** deviennent `PENDING` ; les autres sont renvoyées en
   `skipped[]` avec motif (jamais créées silencieusement) ; une occurrence ayant déjà une
   préaffectation vivante → 409 pour cette date (contrainte `active_occurrence_key`).
3. Notification groupée unique (§10).
4. Horizon glissant : la matérialisation quotidienne crée les nouvelles occurrences ; si le poste a
   un instrumentiste préaffecté, une proposition `EXTENSION` regroupe **toutes les nouvelles dates
   d'un mois** en une notification (au plus une par mois et par poste). Avec
   `standing_acceptance` (si retenu, D-9), les dates éligibles naissent `ACCEPTED`, les autres
   `PENDING` avec motif.

### 7.3 Réponse de l'instrumentiste

- Écran unique « Propositions » : accepter tout / refuser tout / choisir date par date.
- `POST /api/me/free-post-preassignments/accept {ids[]}` : par id, dans **une** transaction :
  verrou de l'occurrence → verrou instrumentiste → relecture → éligibilité (actif, affiliation ou
  affiliation au site obligatoire pour tous — D-8 —, absence, engagements tous sites, statut `PENDING`, occurrence `AVAILABLE` et
  future) → `ACCEPTED`. Réponse **partielle** : `accepted[]`, `rejected[] {id, code, message}` ;
  un échec sur une date n'annule pas les autres (chaque date est indépendante) — un échec technique
  annule tout.
- `POST /api/me/free-post-preassignments/refuse {ids[], reason?}` → `REFUSED` ; l'occurrence reste
  `AVAILABLE` et réservable.
- Modification d'horaire d'une occurrence `ACCEPTED` : réduction strictement incluse → reste
  `ACCEPTED` + information ; tout autre changement → ligne `RELEASED (POST_CHANGED)` + nouvelle ligne
  `PENDING` (offre `CHANGE`) — une acceptation n'est jamais étendue sans consentement.

### 7.4 Réservation par un chirurgien

`POST /api/available-rooms/{id}/take-over` (Voter `TAKE_OVER` inchangé : chirurgien actif, affilié au
site, date future) → `ReleasedRoomSlotTakeoverService::takeOver()` → branche `FREE_POST` :

1. Transaction ; `lock(occurrence, PESSIMISTIC_WRITE)` + `refresh` ; garde `AVAILABLE` (sinon 409
   `ROOM_SLOT_ALREADY_TAKEN` + `takenBy`, ou 409 `ROOM_SLOT_NOT_AVAILABLE` si `WITHDRAWN`).
2. Gardes chirurgien (existantes) : pas absent, pas de conflit (`findConflict` + D-119).
3. Lecture de la préaffectation vivante de l'occurrence (au plus une).
4. Si `ACCEPTED` : verrou instrumentiste → éligibilité **complète** pour cette Mission précise
   (dont incompatibilité D-152 avec **ce** chirurgien, absence, engagements hors elle-même,
   affiliation, compte actif).
5. Création de la Mission selon §4.6 ; cas A–D (§7.5).
6. `CLAIMED`, `takeover_mission_id`, audit `ROOM_SLOT_TAKEN_OVER` ; flush ; commit.
7. Après commit : `MissionLifecycleChangedMessage` (si publiée) / messages de notification.

Idempotence : le second appel (double clic, retry HTTP) relit `CLAIMED` → 409 avec
`takenBy = moi` ; le frontend l'interprète comme succès déjà acquis (`takenByMe: true` dans la
réponse 409, champ additif). L'UNIQUE `takeover_mission_id` et la relecture sous verrou garantissent
au plus une Mission.

### 7.5 Cas de conversion

| Cas | Situation | Mission | Préaffectation | Notifications |
|---|---|---|---|---|
| **A** | `ACCEPTED` et toujours éligible | instrumentiste = préaffecté ; ASSIGNED (mois publié) ou DRAFT avec instrumentiste (publiée ASSIGNED au déploiement) | `CONVERTED` | chirurgien : réservation confirmée + instrumentiste ; instrumentiste : « Le Dr X a réservé la plage — votre mission est confirmée » ; managers : information |
| **B** | aucune préaffectation | sans instrumentiste ; OPEN (mois publié → pool via `OpenMissionPoolNotifier`, D-129) ou DRAFT (OPEN au déploiement) | — | chirurgien : réservation confirmée, mission à pourvoir ; pool : `OPEN_MISSION_AVAILABLE` (si publiée) |
| **C** | `PENDING`, `REFUSED`, `EXPIRED`, `RELEASED` | comme B | `PENDING` → `RELEASED (SUPERSEDED…)` ; les autres inchangées | comme B ; l'instrumentiste en `PENDING` est informé que la date n'est plus proposée |
| **D** | `ACCEPTED` mais devenu inéligible (absence, conflit, affiliation, suspension, incompatibilité avec ce chirurgien) | comme B | `RELEASED` avec motif réel en base | manager : alerte « préaffectation non maintenue » (motif réel) ; instrumentiste : message **neutre** (« Cette plage a été réservée ; votre préaffectation n'a pas pu être maintenue ») — jamais le motif d'incompatibilité (confidentialité D-152) ; chirurgien : réservation confirmée, mission à pourvoir |

- **Aucune priorité 48 h D-177** pour la source `FREE_POST` : la préaffectation acceptée est la forme
  explicite et consentie de cette priorité. (§15.2, D-6b.)
- Jamais d'annulation d'une mission confirmée pour satisfaire une préaffectation : c'est la
  préaffectation qui cède (cas D).

### 7.6 Réactions système sur les préaffectations `ACCEPTED` / `PENDING`

| Déclencheur | Point d'extension | Effet |
|---|---|---|
| Absence instrumentiste créée/modifiée couvrant la date | nouvelle étape `AbsenceImpactCoordinator::process()` + type d'impact dans `AbsenceImpactResolver` | `RELEASED (ABSENCE)` ; notification groupée instrumentiste + manager auteur |
| Absence supprimée | `delete()` | **aucune** réactivation automatique (cohérent D-062) ; le manager peut re-proposer |
| Affiliation retirée | nouveau hook dans `InstrumentistServiceManager::deleteSiteMembership` / `UserAdministrationService::removeSiteMembership` (service applicatif, pas de listener Doctrine) | `RELEASED (MEMBERSHIP_REMOVED)` pour les occurrences de ce site, quel que soit le statut professionnel (D-8) |
| Compte suspendu / désactivé | hook `suspendInstrumentist` | `RELEASED (ACCOUNT_SUSPENDED)` toutes occurrences |
| Incompatibilité créée | aucune (le poste libre n'a pas de chirurgien) | vérifiée à la réservation (cas D) |
| Mission concurrente | impossible : bloquée en amont par `PREASSIGNMENT_CONFLICT` | le manager libère d'abord explicitement |
| Occurrence retirée / poste désactivé / horaire changé | `FreeSchedulePostService` | `RELEASED (OCCURRENCE_WITHDRAWN / POST_CHANGED)` |
| Échéance de réponse dépassée | cron `app:free-posts:expire-preassignments` (ou `DelayStamp`, patron D-177) | `PENDING → EXPIRED` |
| Délai de libération sans réservation | même cron | `ACCEPTED → EXPIRED (RELEASE_DEADLINE)`, instrumentiste informé qu'il est libéré (D-3) |
| Occurrence passée | même cron | `EXPIRED (OCCURRENCE_PASSED)` |

Chaque réaction : sous verrou de l'occurrence puis de l'instrumentiste, audit, notification après
commit, idempotente (une seconde exécution ne trouve plus rien de vivant).

### 7.7 Génération d'un autre planning

- Preview : préaffectations acceptées lues avec les engagements → ligne `CONFLICT`
  (`PREASSIGNMENT_CONFLICT`) au lieu de `COVERED`, libellé « Préaffecté(e) — Mercredi impair – Delta
  08:00–18:00 » ; jamais d'affectation silencieuse.
- `generate()` : `guardInstrumentist()` refuse (mission créée sans instrumentiste, refus listé dans
  `rejectedAssignments`).
- Déploiement : `PlanningDraftRevalidationService` voit l'engagement (conflit bloquant, comme
  `INCOMPATIBILITY`) — un brouillon préparé avant l'acceptation n'est jamais publié tel quel.
- Adoption des Missions DRAFT de réservation sans version (§4.6) : `preview()` les montre comme
  lignes `existingMission` (source `FREE_POST_RESERVATION`, verrouillées, « Réservation — conservée ») ;
  `generate()` les rattache à la version ; **ajout d'une requête** au budget de la preview (test
  `PlanningPreviewPerformanceTest` à mettre à jour explicitement).

### 7.8 Conversion d'un poste nominatif en poste libre à partir d'une date D

`POST /api/planning/surgeon-posts/{id}/convert-to-free-post` (manager), précédé d'un **aperçu
obligatoire** (`GET …/convert-to-free-post/preview?effectiveDate=D`) :

1. Aperçu (aucune écriture) : missions du poste à partir de D groupées par statut (publiées,
   brouillons), exceptions futures, salles libérées futures (absences), instrumentiste binôme.
2. Refus (409) si une version **DRAFT** couvre une date ≥ D pour ce poste (le manager termine ou
   supprime d'abord le brouillon) — évite de laisser des DRAFT orphelines.
3. Application (une transaction) :
   - poste nominatif : `endDate = D − 1` (modification d'intention future, pas opérationnelle —
     compatible R-02 ; journal gouverné) ;
   - nouveau `FreeSchedulePost` : mêmes site, type, période, horaires effectifs, récurrence,
     `start_date = D`, `end_date` = ancienne fin, `converted_from_post_id` ;
   - **missions publiées ≥ D conservées telles quelles** (jamais annulées, jamais régénérées) ; leurs
     occurrences libres sont matérialisées `WITHDRAWN (CONVERSION_KEEPS_MISSION)` pour ne jamais
     offrir une salle déjà occupée ; le manager peut ensuite annuler une mission par la voie
     existante et restaurer l'occurrence ;
   - exceptions `CANCELLED` ≥ D → occurrences `WITHDRAWN (MANAGER_EXCEPTION)` ; les autres types sont
     listés dans l'aperçu pour décision manuelle ;
   - salles déjà libérées par absence ≥ D (source `ABSENCE_RELEASE`) : inchangées (pas de double
     offre : l'occurrence libre correspondante est `WITHDRAWN`) ;
   - binôme → proposé comme préaffectation **`PENDING`** si l'option est cochée (jamais
     `ACCEPTED` d'office).
4. Aucune régénération, aucune suppression ; audit `FREE_POST_CONVERTED_FROM_POST`.

---

## 8. Contrats API envisagés

Conventions Planning V2 : dates `YYYY-MM-DD`, heures `HH:MM`, références imbriquées
`{id, name, email}`, actions calculées serveur (`allowedActions`, carte de booléens comme les
salles). Toute transition d'état a son endpoint dédié.

### 8.1 Manager — postes libres (`PlanningVoter::PLANNING_MANAGE` ; nouveau voter `FreePostVoter` pour les sujets)

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/api/planning/free-posts?siteId&siteGroupId&status&page&limit` | liste paginée (corrige d'emblée le défaut des postes nominatifs) |
| POST | `/api/planning/free-posts` | création |
| GET | `/api/planning/free-posts/{id}` | fiche + compteurs |
| PATCH | `/api/planning/free-posts/{id}` | titre, horaires, dates, récurrence, instrumentiste souhaité (jamais `status`) |
| POST | `/api/planning/free-posts/{id}/deactivate` · `/reactivate` | transitions |
| GET | `/api/planning/free-posts/title-suggestion?siteId&period&recurrence…` | suggestion de titre serveur |
| GET | `/api/planning/free-posts/{id}/occurrences?from&to` | occurrences matérialisées + préaffectation + réservation |
| POST | `/api/planning/free-post-occurrences/{slotId}/withdraw` · `/restore` | exception ponctuelle |
| PATCH | `/api/planning/free-post-occurrences/{slotId}/schedule` | horaire ponctuel |
| GET | `/api/planning/free-posts/{id}/preassignment-candidates?from&to&q&page` | éligibilité par date (§8.4) |
| POST | `/api/planning/free-posts/{id}/preassignment-offers` | envoi groupé |
| POST | `/api/planning/free-post-preassignments/{id}/release` `{reason?}` | libération explicite (ACCEPTED ou PENDING) |
| GET | `/api/planning/surgeon-posts/{id}/convert-to-free-post/preview?effectiveDate` | aperçu |
| POST | `/api/planning/surgeon-posts/{id}/convert-to-free-post` | conversion |

`FreePostResponse` :

```jsonc
{
  "id": 12,
  "title": "Mercredi impair – Delta",
  "site": { "id": 3, "name": "CHIREC – Delta" },
  "type": "BLOCK",
  "period": "JOURNEE",
  "startTime": "08:00", "endTime": "18:00",
  "startDate": "2027-01-06", "endDate": null,
  "status": "ACTIVE",
  "recurrence": { "frequency": "WEEKLY", "interval": 2, "weekdays": [3], "anchorDate": "…", "monthWeeks": [] },
  "recurrenceLabel": "Mercredi, semaines impaires",          // calculé serveur
  "preassignedInstrumentist": { "id": 4, "name": "…", "email": "…" } | null,
  "horizonEnd": "2027-04-07",
  "counters": { "upcoming": 7, "reserved": 2, "available": 4, "withdrawn": 1,
                "preassignmentAccepted": 3, "preassignmentPending": 1, "needsAttention": 1 },
  "convertedFromPost": { "id": 88, "surgeon": { "id": 2, "name": "…" } } | null,
  "createdAt": "…", "createdBy": { "id": 1, "name": "…" },
  "allowedActions": { "edit": true, "deactivate": true, "reactivate": false, "offerPreassignment": true }
}
```

### 8.2 Salles disponibles (existant, champs additifs)

`GET /api/planning/available-rooms` et `GET /api/me/available-rooms[/{id}]` gagnent :

```jsonc
{
  "source": "FREE_POST" | "ABSENCE_RELEASE",
  "freePost": { "id": 12, "title": "Mercredi impair – Delta" } | null,
  "hasPreassignedInstrumentist": true,   // ACCEPTED uniquement ; booléen côté chirurgien (§15.2, D-14)
  "reservationState": "AVAILABLE" | "RESERVED_BY_ME" | "RESERVED",
  "publicationState": "PUBLISHED" | "PENDING_PLANNING_DEPLOYMENT" | null
}
```

Filtres additifs : `source`, `period`, `siteId`, `availability` (`AVAILABLE|RESERVED|ALL`),
`freePostId` (manager). Les lignes `WITHDRAWN` ne sont jamais servies aux chirurgiens.

`POST /api/available-rooms/{id}/take-over` : même contrat ; réponse enrichie
`{ missionId, missionStatus, publicationState, preassignmentOutcome: "CONVERTED"|"NONE"|"NOT_MAINTAINED" }`
(`NOT_MAINTAINED` n'est jamais détaillé au chirurgien). 409 : `ROOM_SLOT_ALREADY_TAKEN` (+ `takenByMe`),
`ROOM_SLOT_NOT_AVAILABLE`, `SURGEON_SCHEDULE_CONFLICT`, `SURGEON_ABSENT`.

### 8.3 Instrumentiste (`FreePostPreassignmentVoter` : `RESPOND` = la cible, `VIEW_OWN`)

| Méthode | Route | Rôle |
|---|---|---|
| GET | `/api/me/free-post-preassignment-offers?status=PENDING` | propositions groupées (par poste, dates, horaires, site, échéance) |
| POST | `/api/me/free-post-preassignments/accept` `{ids[]}` | réponse (partielle possible) |
| POST | `/api/me/free-post-preassignments/refuse` `{ids[], reason?}` | réponse |
| POST | `/api/me/free-post-preassignments/{id}/withdraw` | désistement d'une acceptation (si D-2/D-3 l'autorisent) |
| GET | `/api/me/free-post-preassignments?status=ACCEPTED&from&to` | alimentation du planning personnel |
| GET | `/api/me/free-post-preassignment-offers/count` | badge |

Réponse `accept` :

```jsonc
{ "accepted": [101, 102], "rejected": [ { "id": 103, "code": "SCHEDULE_CONFLICT", "message": "Vous avez déjà une mission ce jour-là de 14:00 à 18:00 (Edith Cavell)." } ] }
```

Les messages renvoyés à l'instrumentiste n'exposent jamais une incompatibilité ni un refus de
chirurgien (codes neutres D-151/D-152).

### 8.4 Éligibilité par date (sélection manager)

```jsonc
GET /api/planning/free-posts/12/preassignment-candidates?from=2027-01-06&to=2027-03-31
{
  "dates": ["2027-01-06", "2027-01-20", "…"],
  "candidates": [{
    "instrumentist": { "id": 4, "name": "…", "email": "…" },
    "eligibleCount": 5, "total": 7,
    "summary": "PARTIAL",                 // FULL | PARTIAL | NONE | NOT_ELIGIBLE
    "summaryLabel": "Disponible partiellement : 5/7 dates — deux conflits à Edith Cavell",
    "blockingReason": null,               // ex. NO_SITE_MEMBERSHIP, INACTIVE (motif global)
    "perDate": [
      { "date": "2027-01-06", "selectable": true, "reasons": [] },
      { "date": "2027-01-20", "selectable": false, "reasons": ["SCHEDULE_CONFLICT"],
        "conflict": { "kind": "MISSION", "siteName": "Edith Cavell", "start": "14:00", "end": "18:00" } },
      { "date": "2027-02-03", "selectable": false, "reasons": ["ABSENT"],
        "unavailability": { "type": "ABSENCE", "dateStart": "…", "dateEnd": "…" } }
    ]
  }],
  "page": 1, "limit": 20, "total": 37
}
```

Budget de requêtes : constant par page (roster, absences, missions et préaffectations acceptées de la
page sur la fenêtre, exclusions) — jamais une requête par date × candidat. `summaryLabel` est
rédigé par le serveur.

### 8.5 Exception métier encadrée — prestation multi-salles (D-156, D-196 Révision 3)

Une instrumentiste peut couvrir plusieurs salles simultanées **uniquement** dans le cadre de la
prestation multi-salles D-156, exception métier distincte de D-091 (dont la dérogation manuelle
est supprimée). Elle n'est admise que si toutes les conditions sont réunies : même
instrumentiste, même chirurgien, même site, même journée ; prestation multi-salles explicitement
identifiée ; confirmation explicite du manager (`planning_multi_room_confirmation`). La seule
réunion des critères n'autorise jamais un chevauchement. Pour les postes libres : une
préaffectation ou sa conversion en mission n'entre dans un groupe multi-salles que par ce même
flux de confirmation ; une préaffectation acceptée (`InstrumentistCommitmentSource`) n'est jamais
couverte par un groupe multi-salles et reste un engagement bloquant ; l'affiliation, les absences
et les conflits avec un autre chirurgien ou un autre site restent bloquants.

---

## 9. Impacts backend et frontend

### 9.1 Backend

| Zone | Impact | Nature |
|---|---|---|
| `PlanningGeneratorServiceV2` | extraction de `RecurrenceExpander` ; +1 requête préaffectations acceptées ; +1 requête Missions DRAFT de réservation (adoption) ; motif `PREASSIGNMENT_CONFLICT` | refactor à comportement constant + additif |
| `MissionEligibilityService` | source d'engagements ; nouveau motif ; politique bloquante partout | additif, budget de requêtes +1 (documenter, amende D-036/D-057) |
| `PlanningConflictDetectionService` | source d'engagements dans `findConflict` | additif |
| `PlanningAlertActionService::assertEligible` | délégation à `MissionEligibilityService` | **correctif** (Annexe A-2) — à valider |
| `MissionPostDeployService` et voies d'affectation | `InstrumentistScheduleLock` | changement transverse (§4.5) |
| `ReleasedOperatingRoomSlot` + repository | `source`, `free_post_id`, `WITHDRAWN`, filtres | additif ; tous les repositories existants filtrent par défaut **sans** changement de résultat pour `ABSENCE_RELEASE` |
| `ReleasedRoomSlotTakeoverService` | délégation de la branche `FREE_POST` | additif |
| `ReleasedOperatingRoomSlotService` (absences) | aucune ; la reconcilation D-104 et `isOccurrenceTakenOver` ignorent `FREE_POST` | garde de non-régression |
| `AbsenceImpactCoordinator` / `AbsenceImpactResolver` | nouvelle étape préaffectations | additif |
| Affiliations / suspension | hooks applicatifs | nouveau |
| Nouvelles classes | `FreeSchedulePost(+Repository, Service, Controller, Voter, Describer)`, `FreePostOccurrenceMaterializer`, `FreePostReservationService`, `FreePostPreassignment(Offer)(+Service, Voter, Controller)`, `InstrumentistCommitmentReader`, `InstrumentistScheduleLock`, commandes `app:free-posts:materialize` et `app:free-posts:expire-preassignments`, messages + handlers (routés `async`, test YAML D-043) | nouveau |
| Gardes d'architecture | `ActivityCoverageTest` (classer les 3 entités), `MissionInstrumentistWriteArchitectureTest` (écriture du préaffecté sur une Mission DRAFT de réservation = nouvel écrivain nommé), `OpenMissionPoolSingleEntryTest` (inchangé : pool par `OpenMissionPoolNotifier`) | mise à jour explicite |
| Statistiques D-186 | exclure les Missions DRAFT des comptages d'activité **ou** constater qu'elles y sont déjà (les DRAFT de génération y sont aussi comptées aujourd'hui) — à vérifier, Annexe A-11 | vérification |
| Docs | `api.md` (§26 Planning V2, Salles disponibles), `architecture.md` (flux), `decisions.md` (D-194), `spec.md` §3 (droits chirurgien), `planning-v2-roadmap.md` (R-13 proposé : « une préaffectation n'est jamais une Mission ») | |

### 9.2 Frontend

| Zone | Impact |
|---|---|
| `SurgeonPostsTab.tsx` | colonne gauche → deux accordéons exclusifs (§12.1) ; extraction d'un composant `PostsNavList` (s'inspirer de `ui/SideList.tsx`) ; sélection synchronisée dans l'URL (`?nav=surgeons&id=…` / `?nav=free&id=…`) — correctif d'ergonomie bienvenu |
| Nouveaux composants | `FreePostSheet` (fiche), `FreePostFormDialog` (réutilise l'éditeur de récurrence extrait de `PostFormDialog` en `RecurrenceFields`), `FreePostOccurrencesTable`, `PreassignmentCandidatePicker`, `PreassignmentOfferDialog`, `ConvertToFreePostDialog` |
| `PostFormDialog.tsx` | extraction de `RecurrenceFields` (sans changement visible) ; action « Convertir en poste libre » depuis la fiche chirurgien |
| `AvailableRoomsTab.tsx`, `ReleasedRoomCard.tsx`, `SurgeonAvailableRoomsPage.tsx`, `planningPrimitives.tsx:511` | libellés selon `source` servi par le serveur (« Poste libre — Mercredi impair – Delta » au lieu de « {chirurgien} absent ») ; filtres période/disponibilité ; état de publication |
| Instrumentiste | `OffersPage.tsx` : section « Propositions de préaffectation » ; `PlanningPage.tsx` : seconde requête `free-post-preassignments?status=ACCEPTED` rendue par une variante `PreassignmentListRow` (pointillés) ; aucun accès encodage/heures |
| Types | `planningV2.types.ts` : `ReleasedRoomSlotV2` + `source`, `freePost`… ; nouveaux types `FreePostV2`, `PreassignmentV2` ; aucun changement de `MissionStatus` |
| Tests | ajouter les tests absents (`SurgeonPostsTab`, `ExceptionsSheet`) avant de modifier l'onglet |

---

## 10. Impacts notifications

Tous via `NotificationDispatcher`, préférences résolues (R-06), clés d'épisode idempotentes,
`dispatchBatch` pour regrouper, textes et état métier rédigés par le serveur (D-188),
`MAIL_SAFE_MODE` inchangé. Noms ≤ 32 caractères ; chaque type mappé dans `audienceRoles()`,
`NotificationTargetResolver`, `NotificationPresenter` (et `ACTIONABLE_TYPES` si actionnable).

| Type proposé | Destinataire | Déclencheur | Regroupement / épisode | Défauts (in-app / push / e-mail) | Lien |
|---|---|---|---|---|---|
| `FREE_POST_PUBLISHED` | chirurgiens affiliés au site | création / réactivation d'un poste libre | une par poste : `free_post:{id}:published:{n}` | ✓ / ✓ / option | `/app/s/planning/salles-disponibles?freePost={id}` |
| `FREE_POST_PREASSIGN_OFFERED` | instrumentiste | proposition `INITIAL` / `EXTENSION` / `CHANGE` | **une par proposition groupée** : `preassign_offer:{offerId}` (liste des dates dans le corps) | ✓ / ✓ / ✓ (action requise, comme `MISSION_OFFERED`) | `/app/i/offers#preassignments` — **actionnable** |
| `FREE_POST_PREASSIGN_ANSWERED` | manager auteur (repli : managers opérationnels D-149) | réponse(s) | une par appel `accept`/`refuse` (corrélation) : « 5 acceptées, 2 refusées » | ✓ / ✗ / option | fiche du poste libre |
| `FREE_POST_PREASSIGN_RELEASED` | instrumentiste | libération manager, réaction système, expiration du délai de libération, non-maintien à la réservation (cas D) | par corrélation (une absence qui libère 4 dates = 1 notification) ; texte **neutre** | ✓ / ✓ / ✓ (changement d'engagement) | planning |
| `FREE_POST_PREASSIGN_EXPIRED` | manager auteur | `PENDING` expirées faute de réponse | une par proposition | ✓ / ✗ / ✗ | fiche |
| `FREE_POST_RESERVED` | instrumentiste préaffecté en `PENDING` (date retirée), managers (information, opt-in) | réservation | par réservation `room_slot:{id}:reserved` | ✓ / option / ✗ | — |
| `FREE_POST_PREASSIGN_CONVERTED` | instrumentiste converti | cas A | par réservation | ✓ / ✓ / ✓ (confirmation, « aucune action requise ») | mission |
| `FREE_POST_PREASSIGN_NOT_KEPT` | managers opérationnels | cas D, perte d'éligibilité d'une `ACCEPTED`, conflit détecté | par corrélation ; motif réel (managers seulement) | ✓ / ✓ / option | fiche (compteur `needsAttention`) |

Réutilisés sans changement : `SURGEON_POST_COVERED` (chirurgien, cas A une fois publié ou au
déploiement), `OPEN_MISSION_AVAILABLE` (pool, cas B/C/D publiés — `OpenMissionPoolNotifier` reste la
seule porte), `PLANNING_DEPLOYED_*` (au déploiement, les missions de réservation y figurent comme
toutes les missions de la version).

**Pas de `PlanningAlert`** pour une préaffectation (`PlanningAlert.mission` NOT NULL) : le besoin de
triage est couvert par `FREE_POST_PREASSIGN_NOT_KEPT` + compteur `needsAttention` sur la fiche et
dans l'accordéon. Un conflit entre une Mission et une préaffectation acceptée ne peut pas naître
(bloqué en amont) ; s'il apparaissait par une voie non couverte, la vérification « Vérifier les
conflits » (D-106/D-167) le signalerait — ajout d'une passe de contrôle d'invariant (§13).

**Anti-spam** : jamais une notification par occurrence ; l'extension d'horizon produit au plus une
proposition par mois et par poste ; l'annonce aux chirurgiens est une par poste, pas par date ; la
matérialisation quotidienne n'annonce rien.

---

## 11. Risques et mitigations

| # | Risque | Gravité | Mitigation |
|---|---|---|---|
| R-1 | Parité 2027 (Annexe A-1) : postes pair/impair décalés d'une semaine dès janvier, y compris les postes libres | ~~Critique~~ **Traité** | D-0 décidée (ISO) ; **D-195 en production le 2026-12-08** (11 postes classés, aucune génération de janvier avant) ; les postes libres utiliseront le même `RecurrenceExpander` |
| R-2 | Refactor de l'expansion change le comportement | Élevé | tests de caractérisation (toutes récurrences, années à 53 semaines, mensuel) **avant** l'extraction ; diff de preview sur copie de production : 0 ligne différente |
| R-3 | Verrou par instrumentiste : interblocages | Élevé | ordre global documenté (ligne métier → instrumentistes par id croissant) ; tests deux connexions ; timeout de verrou → 409 explicite |
| R-4 | Une voie d'affectation oublie le lecteur d'engagements | Élevé | test d'architecture : toute requête de conflit horaire passe par `InstrumentistCommitmentReader` (liste nominative des fichiers autorisés, patron D-150) |
| R-5 | Régression des salles libérées par absence (D-124/D-158/D-177) | Élevé | branche `ABSENCE_RELEASE` inchangée ; suite `RoomTakeover*`, `ReleasedOperatingRoomSlot*`, `AbsenceRoomRelease*` verte ; filtre `source` explicite dans toutes les requêtes de l'absence |
| R-6 | Double Mission par réservation | Élevé | verrou + relecture + UNIQUE `takeover_mission_id` ; test de course |
| R-7 | Mission DRAFT de réservation jamais publiée (aucune génération du mois) | Moyen | adoption par `generate()` ; compteur « Réservations en attente de planning » dans l'onglet Générer ; contrôle avant clôture du mois |
| R-8 | Préaffectations acceptées non vues par la preview → brouillon en conflit | Moyen | ligne `CONFLICT` + revalidation au déploiement bloquante |
| R-9 | Missions DRAFT de réservation comptées par les statistiques d'activité | Moyen | vérifier le filtre (Annexe A-11) ; aligner sur le traitement des DRAFT de génération |
| R-10 | Rollback du code seul : l'ancien code servirait les lignes `FREE_POST` comme des salles libérées par absence (libellé « — absent ») et accepterait leur reprise sans la logique de conversion | Élevé | release « compatible » D-187 : l'ancien code doit filtrer `source = 'ABSENCE_RELEASE'` **avant** l'activation ; sinon rollback = passer les occurrences `FREE_POST` futures non réservées en `WITHDRAWN` par commande dédiée |
| R-11 | Volume de lignes (postes sans fin) | Faible | horizon 13 semaines ; purge non nécessaire (historique) |
| R-12 | Confidentialité : l'instrumentiste déduit un blocage chirurgien | Moyen | messages neutres, codes `MISSION_UNAVAILABLE`-like, tests de confidentialité (patron D-152) |
| R-13 | Une préaffectation acceptée immobilise un instrumentiste pour rien | Moyen | délai de libération (D-3) ; vue manager « engagements sans réservation à J-x » |
| R-14 | Concurrence acceptation ↔ réservation ↔ claim | Élevé | ordre de verrous unique ; tests deux connexions (§13) |
| R-15 | Affiliation : règle incohérente reproduite, ou site sans aucun instrumentiste affilié (Cavell, Basilique, Braine en production) | Moyen | D-8 décidée (affiliation obligatoire pour tous) ; règle centralisée au Batch 01 ; affiliations créées par les managers avant activation (`docs/instrumentist-assignment-safety-audit.md` §3, §5) |
| R-16 | Calendrier (janvier 2027) | Élevé | lot de janvier minimal (§14) ; préaffectation après |

---

## 12. Spécification UX

### 12.1 Onglet Postes — colonne gauche en deux accordéons

```
┌──────────────────────────────┐ ┌─────────────────────────────────────────────┐
│ ▾ Chirurgiens · 14           │ │ (fiche de l'élément sélectionné)             │
│   🔍 Rechercher               │ │                                             │
│   (A) Dr Dupont   3 postes ● │ │                                             │
│   (B) Dr Martin   1 poste    │ │                                             │
│   …                          │ │                                             │
│ ▸ Postes libres · 4  ⚠ 1     │ │                                             │
└──────────────────────────────┘ └─────────────────────────────────────────────┘

┌──────────────────────────────┐
│ ▸ Chirurgiens · 14           │
│ ▾ Postes libres · 4          │
│   🔍 Rechercher               │
│   (◌) Mercredi impair – Delta │   ◌ = EmptyAvatar pointillé + pastille de site
│       7 dates · 2 réservées   │
│   (◌) Jeudi pair – Delta  ⚠1  │   ⚠ = needsAttention (préaffectation non maintenue…)
│   (◌) Vendredi matin – Cavell │
│   [+ Ajouter un poste libre]  │
└──────────────────────────────┘
```

- Deux sections repliables **mutuellement exclusives** (ouvrir l'une ferme l'autre) ; l'en-tête
  replié garde son compteur. Implémentation recommandée : `Accordion` MUI avec `expanded` contrôlé
  (un seul état `nav: "surgeons" | "free"`), jetons Planning V2 ; ou extension de `SideList`.
- Accordéon Chirurgiens : **strictement** le comportement actuel (avatars, compteurs, point
  « fin proche », recherche, sélection, fiche).
- Accordéon Postes libres : un élément par poste ; avatar = `EmptyAvatar` (pointillé, « personne »)
  avec initiales du site en pastille ; titre ; sous-titre calculé serveur (« 7 dates · 2 réservées »,
  « Inactif ») ; badge ⚠ si `needsAttention > 0` ; postes inactifs en fin de liste, grisés.
- Sélection dans l'URL ; l'accordéon ouvert suit la sélection.
- Les dispositions « Cartes » et « Lignes » gagnent une section « Postes libres » séparée (même
  logique), jamais mélangée aux chirurgiens.

### 12.2 Fiche d'un poste libre (panneau droit)

- En-tête : avatar pointillé, titre (éditable), site, période et horaires, récurrence en clair,
  dates, statut, « Converti du poste de Dr X le … » le cas échéant.
- Bloc « Instrumentiste préaffecté » : nom + statut agrégé (« 5 acceptées · 1 en attente · 1 refusée »)
  ou « Aucun — les réservations seront proposées au pool » ; actions « Proposer à un instrumentiste »,
  « Libérer ».
- Tableau des occurrences (horizon) : date, horaires, état (Disponible / Réservée par Dr Y —
  publiée | en attente du planning de février / Retirée), préaffectation (En attente / Acceptée /
  Refusée / Expirée / Non maintenue), actions par ligne (Retirer, Restaurer, Horaire, Libérer la
  préaffectation) — toutes issues d'`allowedActions`.
- Pied : « Dates proposées jusqu'au 7 avril 2027 ».
- Actions : Modifier, Désactiver / Réactiver (confirmation listant l'impact calculé par le serveur).

### 12.3 Formulaire « Ajouter un poste libre »

- Champs : Site → Période (filtrée par les périodes actives du site) → Horaires (pré-remplis, modifiables)
  → Récurrence (composant extrait `RecurrenceFields`, mêmes presets) → Début / Fin facultative →
  Titre (pré-rempli par `title-suggestion`, ex. « Mercredi impair – Delta » ; l'utilisateur le
  modifie librement ; la suggestion ne se réécrit plus après une saisie manuelle) → Instrumentiste
  préaffecté (facultatif, ouvre le sélecteur §12.4).
- ⚠️ D-197 : presets limités à « Toutes les semaines » et « Une semaine sur deux à partir du <date de
  référence> » (`ALTERNATING`, `interval` 2, `anchorDate`) ; plus aucun preset pair / impair (§17.2).
- Résumé live : « Mercredi, semaines impaires, 08:00–18:00, à partir du 6 janvier 2027 — 7 dates dans
  les 13 prochaines semaines. »
- Sous-titre : « Une plage opératoire récurrente, sans chirurgien attribué. »

### 12.4 Sélecteur d'instrumentiste (préaffectation)

```
Proposer « Mercredi impair – Delta » (6 janv. → 31 mars, 7 dates)
🔍 Rechercher
● Anne Lemaire        Disponible : 7/7 dates                       [Choisir]
● Paul Durand         Disponible partiellement : 5/7 — deux conflits à Edith Cavell  [Choisir ▾]
                       ✗ 20/01 Mission 14:00–18:00 · Edith Cavell
                       ✗ 03/03 Mission 13:00–17:00 · Edith Cavell
● Lina Haddad         Disponible partiellement : 6/7 — une absence  [Choisir]
○ Marc Petit          Non éligible : aucune affiliation au site     (grisé)
○ Sara Ben            Indisponible : conflits sur toutes les dates  (grisé)
```

- Tous les libellés et motifs viennent du serveur ; dépliage des dates incompatibles.
- « Choisir » ouvre le récapitulatif : dates proposées (cochées = sélectionnables), dates exclues
  avec motif, message envoyé (aperçu), échéance de réponse.

### 12.5 Instrumentiste — proposition et planning

- **Offres** : section « Propositions de préaffectation » au-dessus des offres de missions :
  carte par proposition : « Plage opératoire sans chirurgien désigné — CHIREC Delta », période,
  horaires, liste des dates (cases), texte conditionnel du besoin, boutons « Tout accepter »,
  « Tout refuser », « Valider ma sélection ». Résultat partiel affiché date par date.
- **Planning** : préaffectation acceptée = ligne/case au **contour pointillé**, fond neutre (gris
  clair), icône horloge, « Préaffectation acceptée · En attente d'un chirurgien », site et horaires ;
  jamais de pastille de statut de mission, jamais d'action d'encodage ni d'heures ; détail en tiroir
  (dates, site, horaires, « Me désister » si autorisé). Remplacée par la mission dès la conversion.
- Non comptée dans « Mes heures », les compteurs du jour, ni les relevés.

### 12.6 Chirurgien — Salles disponibles

- La carte affiche selon `source` : « Poste libre · Mercredi impair – Delta » (au lieu de
  « Dr X absent ») ; date, période, horaires, site ; « Instrumentiste pressenti » si
  `hasPreassignedInstrumentist` ; bouton « Réserver cette plage » (`allowedActions.takeOver`).
- Confirmation : rappelle que la réservation crée une mission ; si le mois n'est pas publié :
  « La mission sera publiée avec le planning de février. »
- Après réservation : « Réservée par vous » ; « Libérer » selon `allowedActions.release`.
- Filtres : site, période, disponibilité, source (Toutes / Postes libres / Salles libérées).

### 12.7 Manager — onglet Salles disponibles

- Colonne « Origine » : « Poste libre — titre » ou « Libérée par Dr X (absence) » ; colonne
  « Préaffectation » ; colonne « Publication » ; filtres source / période / disponibilité.

---

## 13. Matrice de tests

Niveaux : **U** unitaire, **F** fonctionnel HTTP + MySQL réel, **C** concurrence (deux connexions
réelles), **FE** frontend (Vitest), **R** recette navigateur sur copie assainie de production.

| # | Domaine | Scénario | Niveau |
|---|---|---|---|
| T1 | Création | poste libre récurrent hebdo, bi-hebdo, pair, impair, mensuel n-ième jour ; validations (période non configurée, dates inversées) | U, F |
| T2 | Récurrence | caractérisation de l'expanseur extrait = ancien comportement (y compris semaines 52/53, changements d'heure, années bissextiles) | U |
| T3 | Parité | modes ISO pair / ISO impair / alternance sur les transitions d'années de 52 et 53 semaines (D-0, `docs/planning-week-parity-iso.md` §6) | U |
| T4 | Matérialisation | horizon exact ; idempotence (double exécution du cron, création concurrente) ; poste sans fin borné | U, C |
| T5 | Exceptions | retrait/restauration ; horaire ponctuel ; exception au-delà de l'horizon ; occurrence passée non modifiable | F |
| T6 | Aucune mission | création / proposition / acceptation ne créent **aucune** Mission (comptage avant/après) | F |
| T7 | Acceptation | complète, partielle, refus complet, partiel ; refus d'une date n'affecte pas les autres ni la disponibilité de la salle | F |
| T8 | Éligibilité | non affilié (salarié **et** freelance, D-8), freelance affilié = salarié affilié, suspendu, absent (jour entier), conflit même site, conflit autre site, conflit autre version, conflit avec une autre préaffectation acceptée, conflit avec mission DRAFT | U, F |
| T9 | Engagements | préaffectation acceptée bloque `claim`, `assign`, `reassign`, `assignDirectly`, `createPostDeploy`, demande nominative, demande chirurgien acceptée, preview (`CONFLICT`), `generate` (refus), déploiement (revalidation) ; libérée/refusée/expirée/en attente ne bloquent pas | F |
| T10 | Concurrence | deux acceptations de la même occurrence ; acceptation ↔ claim d'une mission qui chevauche ; acceptation ↔ réservation ; deux réservations ; réservation ↔ libération manager ; double clic/retry | C |
| T11 | Conversion | cas A (mois publié → ASSIGNED, affectation tracée), A (brouillon → DRAFT avec instrumentiste → ASSIGNED au déploiement), A (sans version → adoption par `generate`), B, C, D (absence, conflit, affiliation, suspension, incompatibilité confidentielle) | F |
| T12 | Idempotence | une réservation = au plus une Mission (UNIQUE + relecture) ; handler rejoué = aucune notification en double | F, C |
| T13 | Libération | réservation libérée (mission publiée annulée, brouillon annulé) ; préaffectation libérée par manager ; désistement instrumentiste (si autorisé) ; expiration (réponse, délai, passé) | F |
| T14 | Réactions | absence créée/modifiée/supprimée ; affiliation retirée ; compte suspendu ; poste modifié (horaire → re-confirmation), désactivé, réactivé | F |
| T15 | Conversion nominatif → libre | aperçu sans écriture ; missions publiées conservées (même id, même état) ; occurrences correspondantes `WITHDRAWN` ; exceptions reportées ; brouillon couvrant → 409 ; binôme proposé `PENDING` | F |
| T16 | Notifications | une notification par proposition groupée (pas par date) ; préférences respectées ; e-mail via dispatcher ; `MAIL_SAFE_MODE` ; textes neutres ; liens ; état métier D-188 | U, F |
| T17 | Droits | chirurgien ne peut ni créer/modifier un poste libre ni une mission ; réservation limitée aux sites affiliés ; instrumentiste ne répond qu'à ses propositions ; manager seul propose/libère ; 403 sur toutes les routes croisées | F |
| T18 | Non-régression planning nominatif | preview/génération/déploiement identiques sur copie de production (diff 0) ; budget de requêtes mis à jour explicitement | F, R |
| T19 | Non-régression salles libérées | suites `RoomTakeover*`, `ReleasedOperatingRoomSlot*`, `AbsenceRoomRelease*`, `RoomSlotAvailableNotification*` vertes ; priorité 48 h inchangée pour `ABSENCE_RELEASE` | F, C |
| T20 | Non-régression financière | facturation firmes, relevés, calculs, « Mes heures », heures manager, PDF : aucune préaffectation ; missions de réservation traitées comme toute mission | F |
| T21 | Non-régression statistiques et exports | comptages D-186 avec réservations en brouillon (selon décision R-9) ; PDF planning | F |
| T22 | Missions publiées préservées | aucune Mission non-DRAFT modifiée par matérialisation, conversion, désactivation, génération | F |
| T23 | Architecture | lecteur d'engagements seul autorisé ; écrivain unique des préaffectations ; routes messenger `async` (YAML) ; `ActivityCoverageTest` | U |
| T24 | Frontend | accordéons exclusifs, compteurs, URL ; sélecteur par date (libellés serveur) ; offres (tout/partiel) ; planning pointillé ; cartes salles selon `source` | FE |
| T25 | Recette | parcours complet sur copie assainie : créer → proposer → accepter partiellement → réserver (mois publié et non publié) → déployer → encodage normal de la mission | R |

---

## 14. Découpage en batches

Découpage validé le 2026-12-07 (Batches 00 à 05), adapté aux dépendances réelles. Chaque batch est
livrable, testable et déployable seul. Aucun batch n'est lancé sans validation explicite.

| Batch | Contenu | Dépend de | Visible | Arbitrages requis avant lancement |
|---|---|---|---|---|
| **00 — Récurrences ISO et alternance** | Extraction de `RecurrenceExpander` (comportement constant, caractérisation) ; `RecurrenceRule.weekPattern` (`EVERY_WEEK` / `ISO_EVEN` / `ISO_ODD` / `ALTERNATING`, `NULL` = ancien comportement) ; commande de classification (dry-run, `--apply --post`) ; presets frontend ; tests 52/53 semaines. Détail : `docs/planning-week-parity-iso.md`. | — | postes pair/impair après classification confirmée | confirmation des 8 postes actifs ; réécriture de l'ancre (B00-1, B00-2) |
| **01 — Sécurisation des affectations** | Règle d'affiliation unique (D-8) dans `MissionEligibilityService`, `NO_SITE_MEMBERSHIP` bloquant partout, suppression des branches freelance ; `InstrumentistCommitmentReader` (source « missions », statuts uniques) ; preview sans filtre de site pour les conflits ; `InstrumentistScheduleLock` sur P1–P15 ; `assertEligible` délégué ; alertes sur retrait d'affiliation et suspension. Détail : `docs/instrumentist-assignment-safety-audit.md`. | — (parallèle à 00) | sélecteurs manager (non-affiliés grisés) | B01-1 à B01-5 ; affiliations créées par les managers avant activation |
| **02 — Postes libres et interface manager** | `FreeSchedulePost` (entité, CRUD, voter, journal gouverné, transitions dédiées) ; matérialisation sur horizon (13 semaines) dans `released_operating_room_slot` (`source`, `free_post_id`, `WITHDRAWN`, unicités) ; exceptions par occurrence ; onglet Postes en deux accordéons, fiche, formulaire (`RecurrenceFields` extrait) ; occurrences **visibles du manager seulement**. Sous-lot **02b** : conversion d'un poste nominatif en poste libre (aperçu + application). | 00 | manager | D-7, D-9 (modalités d'horizon), D-15 |
| **03 — Salles disponibles, réservation, création de mission** | Occurrences `FREE_POST` servies aux chirurgiens (libellés selon `source`, filtres) ; réservation par l'endpoint existant → `FreePostReservationService` ; création de la mission selon le cycle de publication (§4.6) ; adoption des brouillons de réservation par `generate()` ; libération ; **cas B uniquement** (mission à pourvoir, pool existant) ; notifications existantes réutilisées. | 01, 02 | chirurgien | D-2, D-4, D-6b, D-10, D-14 |
| **04 — Préaffectations conditionnelles** | Entités offre + ligne par occurrence ; proposition groupée, éligibilité par date (sélecteur manager), acceptation/refus sélectifs, libération, expiration ; source « préaffectations acceptées » branchée dans le lecteur d'engagements (motif `PREASSIGNMENT_CONFLICT`) ; cas A, C, D de la conversion. **Livré désactivé** (drapeau) jusqu'au Batch 05 : sans les réactions aux absences et aux affiliations, une acceptation survivrait à une absence. | 01, 03 | — (désactivé) | D-3, D-9 (extension, acceptation permanente), D-11 |
| **05 — Intégration complète** | Notifications du §10 (groupées) ; réactions absences / affiliations / suspension / modification de poste sur les préaffectations ; planning instrumentiste (pointillés) et écran Propositions ; annonce des postes libres aux chirurgiens ; matrice de tests complète §13 ; recette sur copie assainie de production ; documentation (api, architecture, decisions, spec §3) ; release compatible D-187 ; activation du drapeau. | 04 | tous | D-5, D-13 |

**Adaptations par rapport au découpage proposé** :

1. L'extraction du moteur de récurrence passe dans le Batch 00, qui modifie le même code. Le
   Batch 02 la consomme sans la refaire.
2. La conversion nominatif → libre forme le sous-lot 02b, côté manager. Elle peut être différée
   sans bloquer 03 : la conversion manuelle reste possible (fin du poste nominatif + création d'un
   poste libre).
3. Le Batch 04 est livré désactivé, et l'activation de la préaffectation se fait au Batch 05. Cela
   respecte l'invariant « une préaffectation acceptée n'est jamais ignorée silencieusement ».
4. Les Batches 00 et 01 sont indépendants l'un de l'autre et peuvent avancer en parallèle. Seul
   le 00 a une échéance (génération de janvier 2027).

---

## 15. Arbitrages

### 15.0 Décisions validées

| Réf. | Décision | Date | Source |
|---|---|---|---|
| A-B | Architecture B : entité dédiée `FreeSchedulePost`, moteur de récurrence mutualisé, table et module « Salles disponibles » réutilisés | 2026-12-07 | validation du rapport |
| A-H | Horizon de 13 semaines glissantes, **modalités techniques à valider** (déclencheurs, cron, extension : voir D-9) | 2026-12-07 | idem |
| **D-0** | **Parité ISO 8601 stricte** ; trois modes distincts (ISO pair, ISO impair, alternance stricte N semaines depuis une date de référence) ; jamais d'inversion après une année de 53 semaines ; postes nominatifs existants et futurs postes libres ; aucune conversion arbitraire d'une récurrence ambiguë ; lot indépendant prioritaire (Batch 00) | 2026-12-07 | décision 1 — **⚠️ Annulé par D-197 (2026-12-17, déployée `v2026.12.20-prod`)** : alternance continue depuis une date de référence, sans parité ISO. |
| **D-1** | Réservation **immédiate** par un chirurgien autorisé, sans validation manager | 2026-12-07 | validation §3 |
| R-1 | Une seule réservation effective par occurrence ; une seule mission par réservation ; aucune mission avant réservation | 2026-12-07 | idem |
| P-1 | Préaffectation distincte d'une mission ; acceptation ou refus explicite ; **acceptation sélective par date** ; préaffectation acceptée bloquante pour les engagements concurrents ; aucune facturation | 2026-12-07 | idem |
| C-1 | Contrôles de conflits **globaux**, indépendants du site et de la version de planning | 2026-12-07 | idem |
| **D-6a** | **Aucune priorité automatique au chirurgien historiquement titulaire** | 2026-12-07 | idem |
| **D-8** | **Affiliation hospitalière obligatoire pour tous les instrumentistes**, freelances compris ; le manager décide des sites autorisés ; condition nécessaire, pas suffisante ; plus aucune distinction d'éligibilité freelance / salarié ; transition sans suppression ni annulation (Batch 01) | 2026-12-07 | décision 2 |
| **D-12** | Sécurisation des affectations en **lot indépendant**, applicable aux missions existantes ; verrou par instrumentiste couvrant **tous** les parcours qui créent un engagement concurrent | 2026-12-07 | validation §5 (modalités : B01-1 à B01-5) |
| B00-1 | Anciens presets : ancre 2024-01-01 → ISO impaires, 2024-01-08 → ISO paires ; 8 postes actifs + 3 inactifs vérifiés individuellement ; vraies alternances jamais converties ; missions publiées jamais modifiées | 2026-12-07 | Batch 00 — **appliqué en production le 2026-12-08** (D-195) — **⚠️ Annulé par D-197 (2026-12-17, déployée `v2026.12.20-prod`)** : alternance continue depuis une date de référence, sans parité ISO. |
| B00-2 | Réécriture de l'ancre (2027-01-04 / 2027-01-11) pour la compatibilité de repli, documentée et réversible (`--revert`) | 2026-12-07 | Batch 00 — appliqué (D-195) — **⚠️ Annulé par D-197 (2026-12-17, déployée `v2026.12.20-prod`)** : alternance continue depuis une date de référence, sans parité ISO. |
| B01-1 | Tout changement d'horaire futur déclenche la vérification complète (affiliation, compte actif, absences, conflits) ; corrections administratives du passé non bloquées. **Précisé le 2026-12-08 : un conflit horaire sur un engagement futur est bloquant, y compris en mode Modification du planning (révision de D-091)** | 2026-12-07 / 2026-12-08 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |
| B01-2 | Retrait d'affiliation ou suspension : alerte manager, aucune annulation, nouvelles affectations interdites | 2026-12-07 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |
| B01-3 | Mission imprévue réellement prestée : toujours enregistrée, conflit signalé et tracé à l'approbation ; un conflit historique n'est jamais aggravé par une nouvelle affectation | 2026-12-07 / 2026-12-08 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |
| B01-4 | Statuts bloquants : toute mission avec instrumentiste sauf CANCELLED et REJECTED ; mission OPEN sans instrumentiste ne bloque personne | 2026-12-07 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |
| B01-5 | Affiliations définies uniquement par les managers, aucune exemption freelance, aucune affiliation automatique ; sites opérationnels configurés avant activation | 2026-12-07 / 2026-12-08 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |
| B01-UX | Listes de choix : instrumentistes affiliés seulement par défaut (disponibles / indisponibles grisés avec motif) ; option « Afficher les instrumentistes non affiliés » (groupe distinct, non sélectionnable) | 2026-12-08 | Batch 01 (D-196) — déployé (`v2026.12.20-prod`) |

### 15.1 Synthèse des décisions restantes

| Réf. | Sujet | Urgence | Requis pour |
|---|---|---|---|
| D-2 | Annulation d'une réservation | Haute | Batch 03 |
| D-3 | Échéance de réponse, délai de libération, désistement | Moyenne | Batch 04 |
| D-4 | Réservations tardives et cycle de publication | **Haute** | Batch 03 |
| D-5 | Temps de déplacement entre sites | Basse | Batch 05 (point d'extension) |
| D-6b | Priorité 48 h (D-177) pour les postes libres | Moyenne | Batch 03 |
| D-7 | Plusieurs salles simultanées sur un site | Moyenne | Batch 02 |
| D-9 | Modalités d'horizon, extension mensuelle, acceptation permanente | Moyenne | Batches 02 et 04 |
| D-10 | Chirurgiens qui voient les postes libres | Moyenne | Batch 03 |
| D-11 | Affectation issue d'une préaffectation refusable par le chirurgien (D-151) | Moyenne | Batch 04 |
| D-13 | Réglage d'annonce des postes libres | Basse | Batch 05 |
| D-14 | Ce que le chirurgien voit de la préaffectation | Basse | Batch 03 |
| D-15 | Déplacement ponctuel d'une occurrence de poste libre | Basse | Batch 02 |

Les points B00-x et B01-x sont détaillés dans les documents des lots (§7 de
`docs/planning-week-parity-iso.md`, §9 de `docs/instrumentist-assignment-safety-audit.md`).

### 15.2 Décisions ouvertes — détail

**D-2 — Annulation d'une réservation**

- *Question* : qui peut annuler la réservation d'une occurrence de poste libre, et jusqu'à quand ?
- *Options* :
  - (a) le chirurgien à tout moment avant le début, comme la libération D-124 actuelle ;
  - (b) le chirurgien jusqu'à un délai (ex. 72 h), puis seulement le manager ;
  - (c) seulement le manager.
- *Recommandation* : (b), avec un délai de 72 h configurable. Au-delà, demande au manager (patron
  D-151). La mission est annulée par la voie existante. Une préaffectation convertie n'est pas
  restaurée automatiquement.
- *Conséquences* :
  - (a) peut laisser un instrumentiste confirmé sans mission la veille ;
  - (b) protège l'organisation sans bloquer le chirurgien ;
  - (c) charge les managers.
- *Urgence* : haute (Batch 03).
- *Dépendances* : `ReleasedRoomSlotVoter::RELEASE`, `allowedActions`, notification à
  l'instrumentiste (Batch 05) ; D-3 si la restauration de la préaffectation est retenue.

**D-3 — Échéance de réponse, délai de libération, désistement**

- *Questions* :
  1. Combien de temps l'instrumentiste a-t-il pour répondre à une proposition ?
  2. Quand une préaffectation acceptée sans réservation est-elle libérée ?
  3. L'instrumentiste peut-il se désister après acceptation ?
- *Options* :
  1. aucune échéance / 7 jours / jusqu'à J-x ;
  2. jamais (jusqu'à la date) / J-7 / J-14 / délai par poste ;
  3. jamais / jusqu'à J-14 / toujours (avec motif).
- *Recommandation* :
  1. min(7 jours, J-8) ;
  2. libération automatique à J-7, configurable par poste ;
  3. désistement autorisé jusqu'à J-14, ensuite via le manager.
- *Conséquences* : sans délai de libération, un instrumentiste reste bloqué pour une salle que
  personne ne réserve, ce qui le retire du pool. Les délais créent des expirations à notifier.
- *Urgence* : moyenne (Batch 04).
- *Dépendances* : cron d'expiration ou `DelayStamp` (patron D-177), statuts `EXPIRED` / `RELEASED`,
  notifications (Batch 05).

**D-4 — Réservations tardives et cycle de publication**

- *Question* : que produit une réservation selon l'état du planning du mois, et jusqu'à quand
  peut-on réserver ?
- *Options* :
  - (a) mission publiée si le mois est déployé, brouillon sinon, publiée au déploiement (§4.6) ;
  - (b) mission toujours publiée immédiatement, comme D-177 ;
  - (c) réservation enregistrée sans mission jusqu'à la génération, qui crée la mission.
- *Recommandation* : (a), réservation possible jusqu'au début de la plage. Après le délai de
  libération (D-3), plus de préaffectation : la mission part au pool.
- *Conséquences* :
  - (a) respecte « ne pas publier prématurément » ; le générateur doit adopter les brouillons de
    réservation (une requête de plus) ;
  - (b) est le plus simple, mais publie des missions de mois non planifiés ;
  - (c) retarde la mission et complique l'invariant « une réservation = une mission ».
- *Urgence* : **haute** (structure le Batch 03).
- *Dépendances* : `PlanningGeneratorServiceV2` (adoption), `PlanningDeploymentService` (inchangé),
  statistiques D-186 (DRAFT comptées ? Annexe A-11).

**D-5 — Temps de déplacement entre sites**

- *Question* : faut-il une marge entre deux engagements sur des sites différents ?
- *Options* : aucune / marge fixe / marge par paire de sites.
- *Recommandation* : aucune pour l'instant. Point d'extension prévu dans
  `InstrumentistCommitmentReader` (marge à 0).
- *Conséquences* : un instrumentiste peut enchaîner deux sites sans battement, ce qui est le
  comportement actuel.
- *Urgence* : basse.
- *Dépendances* : Batch 01 (lecteur unique) ; chantier dédié si un cas réel apparaît.

**D-6b — Priorité 48 h D-177 pour les postes libres**

- *Question* : la priorité exclusive de 48 h donnée à « l'instrumentiste habituelle » lors d'une
  reprise de salle libérée par absence s'applique-t-elle aux postes libres ?
- *Options* :
  - (a) non, la préaffectation acceptée la remplace ;
  - (b) oui, priorité 48 h à l'instrumentiste préaffecté même non acceptant.
- *Recommandation* : (a). Au Batch 03 (sans préaffectation), la mission part directement au pool.
- *Conséquences* : pas de temps mort de 48 h sur les postes libres. La reprise de salles libérées
  par absence reste inchangée.
- *Urgence* : moyenne (Batch 03).
- *Dépendances* : `RoomTakeoverPriorityService` non appelé pour la source `FREE_POST`.

**D-7 — Plusieurs salles physiques simultanées sur un même site**

- *Question* : comment représenter deux salles libres au même moment sur un site ?
- *Options* :
  - (a) un poste libre par salle ;
  - (b) un champ « nombre de salles » par poste ;
  - (c) une notion de salle physique.
- *Recommandation* : (a), sans nouvelle notion. Un chirurgien peut réserver deux plages simultanées
  sur le même site (dérogations D-119 / D-156), jamais sur deux sites.
- *Conséquences* : titres distincts (« … salle 1 / salle 2 ») ; aucun changement de schéma.
- *Urgence* : moyenne (Batch 02).
- *Dépendances* : garde de conflit chirurgien (`findConflict` + D-119).

**D-9 — Modalités de l'horizon et postes sans date de fin**

- *Questions* : déclencheurs de matérialisation, rythme d'extension des propositions, option
  d'acceptation permanente.
- *Options* :
  - extension : proposition mensuelle groupée / une proposition par nouvelle date / aucune
    (re-proposition manuelle) ;
  - acceptation permanente : jamais / option par proposition.
- *Recommandation* :
  - matérialisation synchrone à la création et à la modification, plus un cron quotidien
    idempotent ;
  - extension par proposition mensuelle groupée ;
  - acceptation permanente **désactivée** (pas construite) tant que le métier ne la demande pas.
- *Conséquences* : au plus une notification par mois et par poste. L'instrumentiste ne s'engage
  jamais sur une date qu'il n'a pas vue.
- *Urgence* : moyenne (Batches 02 et 04).
- *Dépendances* : commande `app:free-posts:materialize`, ordonnanceur de production (D-163).

**D-10 — Chirurgiens qui voient les postes libres**

- *Question* : quels chirurgiens voient et peuvent réserver un poste libre ?
- *Options* :
  - (a) tous les chirurgiens actifs affiliés au site, comme les salles libérées ;
  - (b) une liste restreinte par poste ;
  - (c) tous les chirurgiens.
- *Recommandation* : (a).
- *Conséquences* : une affiliation chirurgien à Edith Cavell ne donne pas accès à Delta, et
  inversement. Aucune affiliation chirurgien n'existe à Cavell aujourd'hui (§B01-5).
- *Urgence* : moyenne (Batch 03).
- *Dépendances* : `ReleasedRoomSlotVoter::TAKE_OVER` (inchangé), liste `/api/me/available-rooms`.

**D-11 — Affectation issue d'une préaffectation : refusable par le chirurgien ?**

- *Question* : le chirurgien qui réserve peut-il refuser l'instrumentiste préaffecté, comme une
  acceptation volontaire (D-151) ?
- *Options* :
  - (a) oui, avec la fenêtre D-151 courant depuis la réservation ;
  - (b) non, affectation ferme.
- *Recommandation* : (a). La préaffectation est un engagement volontaire de l'instrumentiste.
  Source `PREASSIGNMENT_CONVERTED` comptée dans `isVoluntaryAcceptance()`.
- *Conséquences* : le chirurgien garde la maîtrise. L'incompatibilité durable (D-152) reste vérifiée
  à la réservation (cas D).
- *Urgence* : moyenne (Batch 04).
- *Dépendances* : `MissionAssignmentSource`, `MissionAssignmentRefusalPolicy`.

**D-13 — Annonce des postes libres**

- *Question* : l'annonce d'un poste libre aux chirurgiens dépend-elle du réglage d'annonce des
  absences (`notifyColleaguesEnabled`) ?
- *Options* :
  - (a) réglage propre par site, activé par défaut ;
  - (b) même réglage que les absences ;
  - (c) toujours annoncer.
- *Recommandation* : (a).
- *Conséquences* : couper l'annonce des absences ne coupe pas celle des postes libres.
- *Urgence* : basse (Batch 05).
- *Dépendances* : `AbsenceCommunicationSiteConfig` ou nouveau réglage, notifier.

**D-14 — Ce que le chirurgien voit de la préaffectation**

- *Question* : avant réservation, le chirurgien voit-il qui est préaffecté ?
- *Options* :
  - (a) « Instrumentiste pressenti : oui / non » ;
  - (b) le nom ;
  - (c) rien.
- *Recommandation* : (a). Le nom n'apparaît qu'après conversion, comme pour toute mission couverte.
- *Conséquences* : pas de « réservation au binôme ». Information utile sans exposer un engagement
  encore conditionnel.
- *Urgence* : basse (Batch 03).
- *Dépendances* : champ `hasPreassignedInstrumentist` (§8.2).

**D-15 — Déplacement ponctuel d'une occurrence de poste libre**

- *Question* : peut-on déplacer une date d'un poste libre (équivalent de MOVED) ?
- *Options* :
  - (a) non : retirer la date et créer un poste libre ponctuel ;
  - (b) oui, avec une exception de déplacement.
- *Recommandation* : (a).
- *Conséquences* : identité d'occurrence stable (une réservation ne change jamais de date).
- *Urgence* : basse (Batch 02).
- *Dépendances* : aucune.

---

## 16. Proposition d'ADR

> À insérer dans `docs/decisions.md` **lors du premier lot implémenté**, sous le prochain numéro
> libre (D-193 est réservé par la PR #103 ouverte) : **D-194**. Les décisions 0 et 10, mises en œuvre
> par les Batches 00 et 01 indépendants, peuvent être extraites dans leurs propres ADR à ce moment-là.
>
> **Mise à jour 2026-12-08** : c'est ce qui a été fait. La décision 0 est l'ADR **D-195** (dans
> `docs/decisions.md`, en production) ; la décision 10 est l'ADR **D-196** (PR #106, en cours).
> D-194 reste la proposition du chantier postes libres (Batches 02 à 05) et sera insérée avec le
> Batch 02 ; prochain numéro libre après D-196 : **D-197**.

### D-194 — Postes libres récurrents, réservation par occurrence et préaffectation conditionnelle ; parité ISO des semaines ; affiliation obligatoire (2026-12-07)

**Statut** : architecture validée sur le principe le 2026-12-07 ; décisions 0, 1, 3, 5, 6 et 10
validées ; arbitrages D-2 à D-15 ouverts (spec §15.2) ; rien d'implémenté.

**Contexte.** À partir de janvier 2027, des plages opératoires récurrentes deviennent disponibles
sans chirurgien attribué (activité déplacée vers Edith Cavell). Elles doivent être visibles et
réservables par les chirurgiens, sans perturber la génération, l'affectation, l'encodage et la
facturation. Un instrumentiste doit pouvoir s'engager conditionnellement sur ces plages. L'audit a
révélé deux défauts transverses : la parité des semaines (année ISO 2026 de 53 semaines) et une
règle d'affiliation appliquée de quatre façons.

**Décision 0 — Parité des semaines (validée).** « Semaines paires » et « Semaines impaires » suivent
strictement la numérotation ISO 8601. Trois modes distincts : semaines ISO paires, semaines ISO
impaires, alternance stricte toutes les N semaines depuis une date de référence. Une année de 53
semaines ne provoque jamais d'inversion d'un poste en parité ISO. La règle vaut pour les postes
nominatifs et les postes libres. Les récurrences existantes sont classées poste par poste après
confirmation, jamais par déduction silencieuse. Aucune mission publiée n'est modifiée.

**Décision 1 — Entité dédiée (validée).** Un poste libre est un `FreeSchedulePost`, jamais un
`SurgeonSchedulePost` sans chirurgien, jamais un chirurgien fictif. Il réutilise l'embeddable
`RecurrenceRule` et l'unique `RecurrenceExpander`, extrait du générateur.

**Décision 2 — Une seule notion de salle disponible.** Les occurrences d'un poste libre sont
matérialisées sur un horizon glissant de 13 semaines (modalités à valider) dans
`released_operating_room_slot`, avec la source `FREE_POST` et l'identité
`(free_post_id, occurrence_date)`. Elles alimentent l'onglet Salles disponibles et se réservent par
l'endpoint existant. La non-rétractation du Lot D reste la règle pour la source `ABSENCE_RELEASE`.
La source `FREE_POST` admet `WITHDRAWN`, jamais sur une occurrence réservée.

**Décision 3 — Réservation (validée).** La réservation est immédiate pour un chirurgien autorisé,
sans validation manager. Il n'existe aucune mission avant réservation. Une réservation par
occurrence, une mission par réservation : `FreePostReservationService` (R-04) agit sous verrou de
l'occurrence, garanti par l'unicité `takeover_mission_id`. Le moment de publication de la mission
dépend de l'état du planning du mois (arbitrage D-4). R-01 et R-02 inchangés. Aucune priorité
automatique au chirurgien historiquement titulaire.

**Décision 4 — Extension contrôlée des droits du chirurgien.** Amende `docs/spec.md` §1/§3
(« Surgeons can NEVER create missions »). Un chirurgien ne crée ni ne modifie jamais librement une
Mission. Il peut réserver une salle disponible d'un site auquel il est affilié, comme la reprise
D-124. La Mission est alors créée par un service applicatif contrôlé : site, horaires et type sont
figés par l'occurrence ; l'instrumentiste est décidé par la préaffectation ou le pool.

**Décision 5 — Une préaffectation n'est jamais une Mission (validée).**
- `FreePostPreassignment` : une ligne par occurrence, au plus une ligne vivante par occurrence,
  garantie par la base ; regroupées en `FreePostPreassignmentOffer`.
- Acceptation ou refus explicite, sélectif par date.
- Statuts PENDING / ACCEPTED / REFUSED / RELEASED / EXPIRED / CONVERTED ; aucun ajout à
  `MissionStatus`.
- Exclue de l'encodage, des heures, des relevés, de la facturation, des statistiques et du pool.

**Décision 6 — Une préaffectation acceptée est un engagement (validée).** Les engagements d'un
instrumentiste (missions, et préaffectations acceptées non converties) sont lus par une source
unique, `InstrumentistCommitmentReader`, globale (tous sites, toutes versions). Nouveau motif
`PREASSIGNMENT_CONFLICT`, bloquant sous toutes les politiques. Une mission confirmée n'est jamais
annulée pour une préaffectation.

**Décision 7 — Sérialisation par instrumentiste (validée sur le principe, lot indépendant).** Toute
voie qui crée ou déplace un engagement prend, après le verrou de sa ligne métier, un verrou sur
l'instrumentiste (ordre par id croissant) et relit ses engagements. Cela vaut aussi pour les
missions existantes (Batch 01).

**Décision 8 — Conversion.**
- Cas A : acceptée et éligible → affectée.
- Cas B : aucune préaffectation → à pourvoir.
- Cas C : non acceptée → à pourvoir.
- Cas D : acceptée mais inéligible → libérée, manager alerté, instrumentiste informé en termes
  neutres, mission à pourvoir.

**Décision 9 — Notifications.** Elles passent par le `NotificationDispatcher`, regroupées par
proposition et par corrélation, jamais une par occurrence. Textes neutres côté instrumentiste
(D-151/D-152).

**Décision 10 — Affiliation hospitalière (validée).**
- Le manager détermine explicitement les sites où chaque instrumentiste peut travailler
  (`SiteMembership`), quel que soit son statut professionnel. Le statut freelance n'exempte jamais.
- Un non-affilié ne peut, sur ce site, ni être nouvellement affecté, ni prendre une mission
  ouverte, ni recevoir une proposition, ni être préaffecté, ni accepter une préaffectation.
- L'affiliation est nécessaire mais non suffisante : compte actif, absences, conflits et engagements
  sont contrôlés globalement.
- La règle est centralisée dans `MissionEligibilityService`, `NO_SITE_MEMBERSHIP` bloquant sous
  toutes les politiques. Amende D-057, D-101 et D-102.
- Transition sans suppression ni annulation automatique (Batch 01).

**Arbitrages ouverts.** §15.1 et §15.2 de `docs/planning-v2-free-posts-spec.md`.

---

## 17. Actualisation du 2026-12-23 — reprise de D-194 après D-196 et D-197

Relecture complète du 2026-12-23 avant la reprise des Batches 02 à 05. Base relue : `origin/main`
`34b396dc` ; production `a9f84655` (`v2026.12.22-prod`). Ce paragraphe prime sur les passages
antérieurs qu'il cite. Le reste de la conception (architecture B, modèle de données, machines d'états,
workflows, API, UX, notifications, matrice de tests) reste la référence. État réel et plan de reprise :
`docs/audits/2026-12-23-reprise-d194-postes-libres.md`.

### 17.1 État des lots

| Batch | État au 2026-12-23 |
|---|---|
| 00 | Livré par D-195 (`v2026.12.08-prod`), puis **corrigé par D-197** (`v2026.12.20-prod`) : `RecurrenceExpander`, moteur unique, est en production et prend une `RecurrenceRule` (pas un `SurgeonSchedulePost`), il est donc réutilisable tel quel pour `FreeSchedulePost`. La parité ISO est abandonnée. |
| 01 | **Livré** par D-196 (PR #106 `7b37b799`, PR #113 `900b88e1`, `v2026.12.20-prod`) : affiliation obligatoire, `InstrumentistCommitmentReader` avec le point d'extension `InstrumentistCommitmentSource` prévu pour les préaffectations acceptées, `InstrumentistScheduleLock` (ordre : ligne métier puis instrumentistes par id croissant), conflits futurs bloquants partout, multi-salles D-156 encadré. |
| 02 à 05 | **Aucun code**, sur aucune branche (vérifié sur toutes les branches distantes, locales et les 74 worktrees). |

### 17.2 Récurrences (D-197 remplace D-0, B00-1, B00-2)

- Un poste libre est récurrent `EVERY_WEEK` ou `ALTERNATING`. Cette seconde forme signifie « une semaine sur
  `interval` (2) comptée depuis `anchorDate` » : c'est la **date de référence** du besoin (« une semaine sur deux
  à partir du … »), sans rupture au changement d'année.
- `ISO_EVEN` / `ISO_ODD` sont refusés à l'écriture (`400` D-197) : le formulaire de poste libre ne les propose
  pas (§12.3). La lecture des anciennes valeurs reste l'affaire de `RecurrenceWeekPatternClassifier`, qui ne
  concerne que les postes nominatifs.
- La matrice de tests T3 (§13) devient : alternance continue sur les transitions 52 / 53 semaines, ancre
  quelconque, test d'équivalence avec le moteur des postes nominatifs.

### 17.3 Engagements et conflits (D-196)

- Depuis D-196, un conflit horaire sur un engagement futur est **bloquant sous toutes les politiques**.
  Une préaffectation acceptée branchée comme `InstrumentistCommitmentSource` est donc bloquante partout,
  sans motif d'éligibilité distinct. `PREASSIGNMENT_CONFLICT` (§4.4) devient facultatif. S'il est conservé,
  il sert seulement à afficher la nature du conflit (`conflict.kind = PREASSIGNMENT`) : à trancher au Batch 04
  (nouvelle décision D-16).
- L'ensemble des statuts bloquants est celui de D-196 (B01-4) : toute mission avec instrumentiste sauf
  `CANCELLED` et `REJECTED`, `DRAFT` compris. Une mission de réservation `DRAFT` avec instrumentiste bloque
  donc déjà sa personne, ce qui est conforme à §4.6.
- L'affiliation est obligatoire (D-8 / B01-5) pour toute préaffectation et toute affectation issue d'une réservation.
- Prestation multi-salles : la réservation d'un poste libre par un chirurgien qui a déjà une salle sur le même
  site le même jour suit l'exception encadrée D-156 de D-196 Révision 3 (§8.5) : groupe confirmé par un manager.
  D-7 (§15.2) est à re-valider dans ce cadre.

### 17.4 Numérotation des ADR

D-194 reste réservé à ce chantier (Batches 02 à 05) et sera inséré dans `docs/decisions.md` avec le Batch 02.
D-197 a été pris par BL-123 (rotations de janvier 2027) : la « prochaine action » de BL-074 qui citait
« ADR D-197 » est caduque. Prochain numéro libre après D-194 : **D-198**.

### 17.5 Rollback (renforce R-10)

Dans le code actuel, `ReleasedOperatingRoomSlot::$postId` est un `int` non nullable. Une release antérieure qui
lirait une ligne `FREE_POST` (`post_id` NULL) échouerait donc à l'hydratation : elle ne servirait pas
simplement une salle mal libellée. Le Batch 02 doit livrer une **release de repli compatible** (D-187),
préparée comme `ae04c57a` pour D-192. Il faut aussi un filtre `source` explicite dans toutes les requêtes
existantes des salles disponibles.

### 17.6 Prérequis de données à Edith Cavell (lecture seule, 2026-12-23)

- **0 chirurgien affilié** : `TAKE_OVER` exige l'affiliation du chirurgien au site (D-10 a), donc personne ne
  pourrait réserver.
- 1 instrumentiste affiliée, 1 poste nominatif actif.
- **Aucune version de planning** : avec D-4 (a), une mission de réservation resterait `DRAFT` faute de génération
  du mois (R-7).

Les affiliations relèvent des managers (B01-5). D-4 doit être tranché en tenant compte de ce cas.


## 18. Actualisation du 2026-12-24 — arbitrages et Batch 02

Ce paragraphe prime sur les §15 et §17 pour les points qu'il cite. L'ADR correspondant est
`docs/decisions.md` (D-194).

### 18.1 Arbitrages de l'utilisateur

- **D-4 (Batch 03) : publication immédiate.** À la réservation, la mission est créée `OPEN` par
  `MissionPostDeployService`. Elle est rattachée à la version `ACTIVE` du mois quand celle-ci existe,
  sinon elle n'a pas de version (cas de Cavell, §17.6). L'option « DRAFT jusqu'à la génération » est
  abandonnée, et R-7 tombe avec elle.
- **D-2 (Batch 03) : réservation ferme, annulation validée par un manager.**
  - Le chirurgien ne peut que demander l'annulation, et cette demande doit être motivée.
  - En attente de décision, rien ne change : salle réservée, mission active, affectation inchangée.
  - Si le manager accepte, la mission est annulée par le workflow existant et l'instrumentiste est
    informée. La salle est remise à disposition ou retirée, au choix du manager.
  - Avant de confirmer sa réservation, le chirurgien voit un avertissement d'engagement ferme.
  - Aucune pénalité.
  - Une note d'analyse sur l'application de cette règle aux reprises D-124 est à produire.
- **D-7 : plusieurs postes libres peuvent coexister** sur un même site, un même jour et aux mêmes
  horaires (des salles distinctes). Il n'y a aucune contrainte d'unicité métier.
- **D-9 : matérialisation idempotente** sur un horizon glissant de 13 semaines. La commande
  quotidienne `app:free-posts:materialize` n'est activée en production qu'après une autorisation
  distincte.
- **D-15 : une date réservée ne se retire jamais en silence** ; elle suit D-2. Le déplacement d'une date
  (§15.2) reste hors périmètre. Seuls existent le retrait ponctuel et le changement d'horaires d'une
  date non réservée.

### 18.2 Batch 02 — état (déployé le 2026-12-28, `v2026.12.28-prod`)

| Élément | Réalisation |
|---|---|
| Modèle | `FreeSchedulePost` (§5.1). Occurrences dans `released_operating_room_slot` (§5.2) : `source`, `free_post_id`, `withdrawn_at`, `withdrawn_reason`, `post_id` nullable, unicité `(free_post_id, occurrence_date)`, statut `WITHDRAWN`. Migration `Version20261224100000`. |
| Récurrence | `RecurrenceRuleBuilder`, extrait sans changement de `SurgeonSchedulePostService`, avec `RecurrenceExpander` comme moteur unique. |
| Service | `FreeSchedulePostService` : une synchronisation unique, verrouillée et non destructive (ADR D-194, décision technique 4) ; aperçu (dates, titre proposé, horaires par défaut du site, impact). |
| API | §8.1 réalisé sous `/api/planning/free-posts…` et `/api/planning/free-post-occurrences/{id}/…` (voir `docs/api.md` §52). |
| Salles disponibles | Champs additifs `source` et `freePost` ; filtre `source` côté manager ; `WITHDRAWN` exclu par défaut. Côté chirurgien, seule la source `ABSENCE_RELEASE` est visible jusqu'au Batch 03. |
| UI | Onglet Postes : les deux accordéons exclusifs « Chirurgiens » / « Postes libres » (§12.1), la fiche (§12.2) et le formulaire « Ajouter un poste libre » (§12.3), sans préaffectation. Colonne « Origine » dans l'onglet Salles disponibles (§12.7). |
| Hors Batch 02 | Réservation par un chirurgien, D-2 et D-4 (Batch 03) ; conversion d'un poste nominatif (Batch 02b) ; préaffectation (Batches 04 et 05) ; release de repli D-187 (§17.5, à préparer avant toute mise en production). |

Écarts assumés par rapport au §12.3 :
- l'activation et la désactivation ne figurent pas dans le formulaire : ce sont des transitions dédiées de la fiche ;
- les exceptions se posent date par date dans la fiche.


---

### 18.3 Batch 03 — état (déployé le 2026-12-28, `v2026.12.28-prod`)

La réservation ferme est implémentée : visibilité des chirurgiens affiliés, une réservation et une mission
par date, publication immédiate (D-4), demande d'annulation validée par un manager (D-2). La release de
repli D-187 est prête et a été testée en recette. La recette navigateur a relevé les anomalies A-01 à A-05,
toutes corrigées et retestées. Détail : ADR D-194, section « Batch 03 » ; contrat : `docs/api.md` §53.

### 18.4 Arbitrages du 2027-01-01 (Batches 04 et 05)

Ces décisions priment sur le §15.2.

| Réf. | Décision de l'utilisateur |
|---|---|
| D-3a | Réponse attendue sous 7 jours au plus, sans dépasser la date de libération. L'expiration ne supprime jamais le poste. |
| D-3b | Sans réservation à **J-14**, l'instrumentiste est libérée automatiquement, informée, et redevient disponible. Le poste libre reste visible et réservable ; une réservation ultérieure suit la recherche habituelle. J-14 est la valeur par défaut, **réglable par poste**. Une date déjà réservée ne libère personne. |
| D-3c | L'instrumentiste se désiste seule jusqu'à J-14, **même si un chirurgien a déjà réservé** : la réservation est conservée, la mission repart aux offres, le chirurgien et les managers sont informés. Ensuite, par le manager. |
| D-5 | Aucune marge de déplacement ajoutée ; les contrôles de conflit et multi-sites existants restent. |
| D-11 | Le chirurgien peut refuser l'instrumentiste préaffectée, selon les règles et délais du refus actuel (D-151). |
| D-13 | Annonce des postes libres aux chirurgiens : réglage par site, activé par défaut. |

Libérer une instrumentiste n'est jamais retirer ni désactiver le poste : ce sont deux actions distinctes.

### 18.5 Cohérence des règles temporelles

| Cas | Comportement |
|---|---|
| Réservation pendant le délai de réponse | La mission part au pool aussitôt ; la proposition est close et la personne informée (D-6). |
| Réservation au moment de la libération automatique | La date est verrouillée : la première opération l'emporte, l'autre constate le nouvel état. |
| Délai de libération modifié par le manager | La date de libération est fixée à l'acceptation. Un délai plus long libère plus tôt les engagements en cours ; un délai plus court, qui les prolongerait, ne vaut que pour les propositions suivantes. |
| Réservation annulée après confirmation de l'instrumentiste | La préaffectation n'est pas rétablie ; le manager peut en proposer une nouvelle. |
| Borne de réponse (validée le 2027-01-01) | 7 jours, sans dépasser la date de libération du poste. |
| Date plus proche que le délai du poste (validé le 2027-01-01) | Elle reste réservable, sans préaffectation possible, sauf si le manager réduit le délai de ce poste. |
| Désistement après réservation, avant J-14 (validé le 2027-01-01) | Permis ; la réservation du chirurgien n'est jamais annulée, la mission retourne au pool (affiliation, disponibilité, incompatibilité contrôlées). |
| Désistement et réservation au même moment | Même résultat dans les deux ordres : réservation conservée, mission à pourvoir, instrumentiste libre. |

### 18.6 Batch 02b — conversion d'un poste nominatif

Développé, en PR, non déployé. Détail : ADR D-194, section « Batch 02b » ; contrat : `docs/api.md` §52.

### 18.7 Batches 04 et 05 — préaffectation, libération, annonce

Développés, en PR, non déployés. Détail : ADR D-194, section « Batches 04 et 05 » ; contrat : `docs/api.md` §52.
Non repris : l'indication « Instrumentiste pressenti » aux chirurgiens (D-14, jamais tranchée) et la proposition
automatique des nouvelles dates de l'horizon (le manager les propose).

---

## Annexe A — Incohérences préexistantes relevées pendant l'audit

Constatées, **non corrigées** (hors périmètre de cette phase) ; chacune demande une décision.

| # | Constat | Référence | Gravité |
|---|---|---|---|
| A-1 | **Parité des semaines** (décidé : ISO strict, D-0 ; préparation `docs/planning-week-parity-iso.md`) : presets pair/impair = alternance stricte depuis une ancre 2024 ; 2026 a une semaine ISO 53 → à partir du 2027-01-04, `EVEN_WEEKS` tombe sur les semaines ISO impaires (W01, W03…) et `ODD_WEEKS` sur les paires. Vérifié par calcul (`weekPhaseMatches`). Aucune documentation ne le mentionne. | `F/features/planning-v2/api/recurrencePresets.ts:33-34` ; `PlanningGeneratorServiceV2.php:855-872` | **Critique** |
| A-2 | Règle freelance / affiliation appliquée de quatre façons (décidé : affiliation obligatoire pour tous, D-8 ; en production l'exemption n'a jamais servi — `docs/instrumentist-assignment-safety-audit.md` §2-§3) : exemptée dans `evaluate`/`findEligibleByMission`/`evaluateRoster`, mais `evaluateAllCandidates` (INNER JOIN) cache les freelances non affiliés et `PlanningAlertActionService::assertEligible` exige l'affiliation sans exception — contraire à D-101 et à sa propre docblock (« duplication supprimée »). | `MissionEligibilityService.php:326-331,644-651` ; `PlanningAlertActionService.php:196-251` ; `docs/api.md:5058` | Élevée |
| A-3 | Deux définitions des statuts bloquants : l'éligibilité bloque tout sauf CANCELLED/REJECTED (CLOSED inclus) ; la détection de conflits utilise `ACTIVE_STATUSES` (CLOSED exclu) ; la preview exclut seulement REJECTED (CANCELLED compte comme conflit) et ne regarde que les sites de la génération. | `MissionEligibilityService.php:394-418` ; `PlanningConflictDetectionService.php:61-70` ; `PlanningGeneratorServiceV2.php:1119-1151` | Moyenne |
| A-4 | Aucun verrou par instrumentiste : deux affectations concurrentes de la même personne sur deux missions qui se chevauchent peuvent réussir. | `MissionPostDeployService.php:691-719` ; `MissionAssignmentService.php:149-218` | Élevée |
| A-5 | Aucune réaction au retrait d'une affiliation ni à la suspension d'un compte (missions futures non réévaluées). | `InstrumentistServiceManager.php:163-214` ; `UserAdministrationService.php:306-333` | Moyenne |
| A-6 | Les mutations post-déploiement (claim, assign, reassign) ne resynchronisent pas les alertes de conflit (seuls la modification de planning et « Vérifier les conflits » le font). | `PlanningConflictDetectionService.php:309-389` | Faible |
| A-7 | Aucune contrainte d'unicité `(schedule_post_id, schedule_occurrence_date)` sur `mission` (COUNT applicatif) ; `createPostDeploy()` ne lie jamais une mission à son occurrence. | `Mission.php:22,181-186` ; `PlanningGeneratorServiceV2.php:762-773` ; `MissionPostDeployService.php:1276-1340` | Faible |
| A-8 | Documentation en retard : `monthlyNthWeekday` (remplacé par `monthWeeks`) encore dans `architecture.md:2403`, `api.md:5014,5041`, freeze §B ; `architecture.md:2482-2488` dit le mensuel non proposé (il l'est) ; D-057 annonce 3 requêtes et 6 motifs (4-5 et 9 aujourd'hui) ; freeze §E/§F (split, `previousPostId`, regroupement des types d'exception) et la pagination des postes jamais faits. | cf. colonnes | Faible |
| A-9 | Le hash de preview (R-10) n'inclut ni type, ni période, ni instrumentiste, ni `active`, ni exceptions : un changement de ces champs entre preview et génération n'est pas détecté. | `PlanningGeneratorServiceV2.php:416-458` | Moyenne |
| A-10 | Le contrôle « un seul brouillon par mois » traite tous les brouillons de groupes (`site IS NULL`) comme un seul ensemble. | `PlanningV2GenerationController.php:428-451` | Faible |
| A-11 | Statistiques d'activité D-186 : comptage `m.status <> 'CANCELLED'`, donc DRAFT, REJECTED, OPEN inclus — à confirmer comme voulu. | `FinancialStatisticsQueryService.php:316,700` | À vérifier |
| A-12 | `docs/spec.md` §1/§3 (« Surgeons can NEVER create missions ») n'a pas été amendé après D-124/D-177 (la reprise de salle crée une Mission à l'initiative du chirurgien). | `docs/spec.md:24-26,103` | Documentaire |
| A-13 | `allowedActions` sous deux formes (liste de chaînes pour les missions, carte de booléens pour les salles) ; éligibilité instrumentiste dupliquée dans `MissionActionsService` et `MissionVoter`. | `MissionActionsService.php:155,305` ; `MissionVoter.php:486` | Faible |
| A-14 | Commentaire « approved absence » alors qu'`Absence` n'a aucun statut d'approbation. | `MissionEligibilityService.php:345-358` ; `Absence.php:22-28` | Documentaire |
| A-15 | `docs/history-and-notifications-roadmap.md:10-15` indique H1–H5b « non commité » alors qu'ils sont en production. | — | Documentaire |
| A-16 | Données de production (lecture seule, 2026-12-07) : aucun instrumentiste affilié à la Basilique (3) — ses 9 missions, toutes OPEN, n'ont jamais pu être prises en libre-service ; aucune affiliation (chirurgien ni instrumentiste) à Edith Cavell (8) ; `employment_type` vide pour les 14 instrumentistes. | `docs/instrumentist-assignment-safety-audit.md` §3 | Prérequis métier (janvier 2027) |
