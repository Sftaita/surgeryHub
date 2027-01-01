# SurgicalHub — API (Single Source of Truth)

_Last updated: 2026-03-18 (v6 — module planning)_

---

## 1. Principes fondamentaux

- Aucun fallback métier côté frontend
- RBAC strict (Voters / Guards)
- Les erreurs backend sont renvoyées telles quelles
- Aucune donnée patient
- FK strictes (cohérence item ↔ firm)
- Encodage modifiable jusqu'au verrouillage comptable
- Aucune mission déclarée (`DECLARED`) ne peut être facturée sans validation manager
- Toute transition de statut passe par un endpoint dédié (pas de mutation libre via `PATCH` générique)

---

## 2. Référentiel Firm

### `GET /api/firms`

**AuthZ :** `MANAGER` / `ADMIN`

Liste toutes les firmes, triées par nom.

**Réponse — 200 :**

```json
[
  { "id": 1, "name": "Arthrex", "active": true, "billingEmail": null, "billingEmailCc": [], "country": null, "representative": null, "phone": null, "logoPath": null },
  { "id": 2, "name": "Zimmer Biomet", "active": true, "billingEmail": null, "billingEmailCc": [], "country": null, "representative": null, "phone": null, "logoPath": "/uploads/firm-logos/firm-2-ab12cd34.png" }
]
```

**Notes :**
- Utilisé pour peupler le select dans les formulaires matériel et le sélecteur de firme de Catalogue > Prestations.
- `POST`/`PATCH`/`DELETE /api/firms(/{id})` existent également (`FirmController`), `MANAGE`-gated — non documentés en détail ici (hors périmètre de ce lot). `DELETE` répond `409` (message en français) si la firme est utilisée : la désactiver.

### `POST /api/firms/{id}/logo` (Catalogue > Prestations, refonte UX)

**AuthZ :** `MANAGER` / `ADMIN` (`BillingVoter::MANAGE`).

Upload ou remplacement du logo d'une firme. `multipart/form-data`, champ `logo`. Mêmes contraintes que `POST /api/me/profile-picture` : JPEG/PNG/WebP uniquement, 5 Mo max (`Assert\Image`, `422` sinon) — jamais de SVG (surface XSS). Remplace et supprime l'ancien fichier s'il existe. `400` si aucun fichier fourni.

**Réponse — 200 :** la firme sérialisée complète (voir `GET /api/firms`), avec `logoPath` mis à jour.

### `DELETE /api/firms/{id}/logo` (Catalogue > Prestations, refonte UX)

**AuthZ :** `MANAGER` / `ADMIN`. Supprime le fichier logo et remet `logoPath` à `null`. Sans effet (200, no-op) si la firme n'avait pas de logo.

---

## 3. Missions — Cycle de vie

| Statut | Description |
|---|---|
| `DRAFT` | Mission créée, non publiée |
| `OPEN` | Publiée, disponible à la prise en charge |
| `ASSIGNED` | Prise en charge par un instrumentiste |
| `CANCELLED` | Annulée post-déploiement (manager) |
| `DECLARED` | Activité imprévue déclarée |
| `REJECTED` | Rejetée par le manager |
| `SUBMITTED` | Soumise par l'instrumentiste — "encodage terminé", ne verrouille rien |
| `VALIDATED` | Contrôlée et validée par le manager — verrouille l'encodage (Lot 7, D-070) |
| `CLOSED` | Fermée — terminal, ne peut plus jamais être rouverte |
| `IN_PROGRESS` | Mission en cours (voir §3.1) |
| `ENCODING_IN_PROGRESS` | L'instrumentiste a explicitement démarré son encodage (Lot 7, D-070, §7.1) |

---

### 3.1 `ASSIGNED → IN_PROGRESS` — démarrage automatique (D-064)

Pas un endpoint : une commande planifiée, `app:missions:start-due`, transitionne toute mission `ASSIGNED` dès que `startAt` est atteint (tant que `endAt` n'est pas déjà dépassé). Recommandé en cron toutes les ~5 minutes.

- Acteur : utilisateur technique `system@surgicalhub.internal` (aucun humain n'a déclenché la transition) — voir migration `Version20260715064809`.
- `notify` par défaut à `false` : pas d'email, transition silencieuse.
- Audit `MISSION_STARTED`.
- Idempotent : une mission déjà `IN_PROGRESS` n'est jamais retraitée (garde de statut dans `MissionPostDeployService::start()`).
- **Piège timezone** : `Mission.startAt`/`endAt` sont persistés par Doctrine sans conversion — la valeur stockée est le cadran (wall-clock) tel que soumis, jamais normalisée en UTC (même hypothèse que `MissionService::DEFAULT_TIMEZONE`). La commande calcule donc son "maintenant" en `Europe/Brussels`, jamais en UTC (qui est le fuseau par défaut du conteneur) — une régression vers `new \DateTimeImmutable()` nu décale toute la logique de l'offset DST.
- **Le badge « En cours » côté instrumentiste ne dépend plus de cette commande** (amendement 2026-07-15) : il se calcule à l'affichage (`statut ∈ {ASSIGNED, IN_PROGRESS}` et `now ∈ [startAt, endAt[`), donc apparaît immédiatement sans attendre le prochain passage du cron. `IN_PROGRESS` persisté reste la source de vérité pour `AbsenceImpactService`/`AbsenceMissionReactionService` — voir `docs/decisions.md` D-064/D-065.

**Offset de `startAt`/`endAt` dans les réponses JSON (D-066)** : `Mission.startAt`/`endAt` sont mappés sur le type Doctrine sur mesure `business_datetime_immutable` (`App\Doctrine\Type\BusinessDateTimeImmutableType`) — l'objet hydraté porte déjà le vrai offset `Europe/Brussels` (`+01:00` hiver / `+02:00` été), quel que soit l'endroit du backend qui le formate. Ceci corrige structurellement tous les endroits identifiés par l'audit D-065 (`MissionMapper`, `ExportService`, `NotificationService`, `PlanningAlertService`, `InstrumentistServiceManager`, `SurgeonServiceManager`, le payload d'audit de `MissionPostDeployService::updateSchedule()`) sans modification individuelle de chacun — voir `docs/decisions.md` D-066 et `docs/architecture.md` pour la convention de stockage. **Important pour tout nouveau code qui construit `Mission.startAt`/`endAt` en interne** (générateurs de planning, scripts, etc.) : ne jamais construire un `\DateTimeImmutable` sans fuseau explicite — voir la convention dans `docs/architecture.md`.

---

### 3.2 `covered: boolean` — champ backend-calculé (Lot 2 chirurgien, D-096, 2026-08-06)

`MissionListDto` et `MissionDetailDto` (donc `GET /api/missions` et
`GET /api/missions/{id}`) exposent désormais `covered: boolean`, calculé par
`PlanningCoverageService::isCovered(Mission $mission)` — **la même règle** que celle
utilisée pour les KPI de couverture planning (`PlanningCoverageService`, Batch 15F) :
`true` si `status ∈ {ASSIGNED, SUBMITTED, VALIDATED, CLOSED, IN_PROGRESS}`, `false`
sinon (y compris pour `OPEN`, qui reste le seul statut réellement "à couvrir", et pour
`CANCELLED`, jamais compté comme couvert ni comme à couvrir). Introduit pour le
planning/l'accueil chirurgien (Home, Planning — voir `docs/architecture.md` §15) afin
qu'aucun frontend n'ait besoin de redéfinir la couverture localement
(`covered = instrumentist != null` aurait été incorrect : une mission `OPEN` peut avoir
un instrumentiste pré-suggéré sans être réellement couverte). Tout nouveau consommateur
frontend de la couverture d'une mission doit lire `mission.covered`, jamais recalculer
une approximation.

---

### 3.3 État d'encodage, verrous réels et missions annulées (D-172, 2026-10-28)

**Bloc `encoding` (managers seulement, `null` pour tout autre rôle)** sur chaque élément de
`GET /api/missions` et sur `GET /api/missions/{id}` — `MissionEncodingOverviewService`,
calculé une fois par page (nombre fixe de requêtes) :

```json
"encoding": {
  "state": "VALIDATED",
  "stateLabel": "Validé",
  "started": true,
  "executedWithoutInstrumentist": false,
  "interventionCount": 2,
  "materialLineCount": 3,
  "finalizedBy": { "name": "Sophie Manager", "role": "MANAGER", "at": "2026-10-23T08:00:00+02:00" },
  "validatedBy": { "name": "Sophie Manager", "role": "MANAGER", "at": "2026-10-23T08:00:00+02:00" },
  "locks": [
    { "level": "ENCODING", "label": "Encodage verrouillé", "reason": "Encodage validé le 23/10/2026 : …" },
    { "level": "FINANCIAL_CALCULATION", "label": "Calcul financier verrouillé", "reason": "Calcul financier verrouillé le 24/10/2026 : …" }
  ]
}
```

- `state` / `stateLabel` : `EncodingState` (`EncodingStateResolver`, seule dérivation) —
  distinct du `status` de planification, qui n'est jamais modifié pour l'affichage. Nouvel
  état **`NOT_DECLARED` (« Aucun encodage »)** : mission terminée, `OPEN` (publiée sans
  instrumentiste), aucune activité déclarée réalisée (D-155) — elle n'est ni « sans objet »
  ni réputée réalisée. Comme `NOT_APPLICABLE`, hors KPI d'encodage attendu ; le résumé du
  suivi des encodages sert son compteur `notDeclared`.
- `started` (D-174) : début planifié passé (`startAt <= now`), avec la **même horloge serveur**
  que `state`. Distingue une mission commencée d'une mission à venir quand ni le statut ni
  `state` ne le disent (`OPEN` en cours de créneau : `NOT_APPLICABLE` jusqu'à sa fin ; `ASSIGNED`
  avant le passage du cron de démarrage). Aucun état ni statut n'en dépend côté serveur ; le
  frontend ne compare jamais d'heure lui-même.
- `executedWithoutInstrumentist` : activité déclarée réalisée sans instrumentiste (D-155).
  `interventionCount` / `materialLineCount` : interventions et lignes de matériel actives
  enregistrées — jamais une preuve de finalisation.
- `finalizedBy` : dernier auteur de `MISSION_ENCODING_COMPLETED` (soumission / finalisation),
  avec son rôle **sur cette mission** (`INSTRUMENTIST`, `SURGEON`, `MANAGER`). `validatedBy` :
  dernier `MISSION_ENCODING_VALIDATED`, seulement si la mission est `VALIDATED`/`CLOSED`.
- `locks` : uniquement des verrous réels, un par niveau — `ENCODING` (`encodingLockedAt`,
  réouvrable), `FINANCIAL_CALCULATION` (un calcul `LOCKED`), `DOCUMENT` (facture firme ou
  décompte instrumentiste `SENT`/`PAID`, ou `invoiceGeneratedAt`), `CLOSED`. Un calcul
  approuvé n'est pas un verrou.

**Filtres de `GET /api/missions`** :

| Paramètre | Effet |
|-----------|-------|
| `excludeCancelled=true` | masque les missions `CANCELLED` ; **sans effet si `status` est fourni** (un statut explicite prime, « Annulée » reste consultable) |
| `withoutInstrumentist=true` | seulement les missions sans instrumentiste affectée |

La réponse sert en plus `cancelledExcluded` : nombre de missions annulées masquées par ce
filtre (avec les mêmes autres filtres), `null` quand aucun masquage n'est demandé. Les
missions annulées restent en base, dans le détail, l'historique et les audits.

---

## 4. Missions standard

### `POST /api/missions`

**AuthZ :** `MANAGER` / `ADMIN`

Crée une mission planning classique (`DRAFT`).

---

### `POST /api/missions/{id}/publish`

**AuthZ :** `MANAGER` / `ADMIN`

**Transition :** `DRAFT → OPEN`

Dispatche `MissionPublishedMessage` (async — Point 8, audit UX) : notifie les
instrumentistes du site (comportement inchangé, déplacé ici depuis un envoi synchrone
dans le contrôleur — dette D-081 résolue) et, désormais, le chirurgien de la mission
(`SURGEON_MISSION_OPEN_PUBLISHED` — push si préférence + abonnement actif, repli email
sinon, aucune donnée patient). Voir `MissionPublishedMessageHandler`.

---

### `POST /api/missions/{id}/claim`

**AuthZ :** `INSTRUMENTIST`

**Transition :** `OPEN → ASSIGNED`

- Transactionnel (verrouillage pessimiste)
- Mission déjà prise : `409` et « Cette mission vient d'être prise par une autre personne. » pour une instrumentiste
  affiliée au site (BL-134) ; `403` sans détail pour toute autre, ou si la mission n'est plus `OPEN`. À l'intérieur
  du verrou pessimiste, `MissionPostDeployService::claim()` relit `status`/`instrumentist` (source de vérité unique)
  pour fermer la fenêtre TOCTOU.
- `409` si instrumentiste non éligible (`MissionEligibilityService`) (Batch 15D)
- Crée un `AuditEvent(MISSION_CLAIMED_FROM_POOL)` (Batch 15B)
- Dispatche `MissionLifecycleChangedMessage(CLAIMED)` (Batch 15B)

> **D-117 (2026-09-09)** — `MissionClaim` (historique append-only) n'est **plus jamais**
> consultée par `claim()` pour une décision métier. Une garde `findOneBy(['mission' =>
> $mission])` bloquait auparavant tout re-claim d'une mission déjà passée par un cycle
> `claim → release`, même correctement redevenue `OPEN`/non-assignée — supprimée sans
> remplacement (les deux vérifications `status`/`instrumentist`, déjà relues dans le
> verrou, suffisaient déjà). Voir `docs/decisions.md` D-117.

**Réponse — 409 `MISSION_CLAIM_INELIGIBLE` (D-117)** — remplace l'ancien message texte
libre (jamais fiable à parser côté frontend). `error.reason` est la raison primaire
(valeur brute d'`EligibilityReason`) ; `error.absenceId`/`error.date`/
`error.absenceDateStart`/`error.absenceDateEnd` ne sont présents que lorsque
`reason = "ABSENT"` :

```json
{
  "error": {
    "status": 409,
    "code": "MISSION_CLAIM_INELIGIBLE",
    "message": "Absent ce jour",
    "reason": "ABSENT",
    "date": "2026-09-11",
    "absenceId": 123,
    "absenceDateStart": "2026-09-11",
    "absenceDateEnd": "2026-09-11"
  }
}
```

---

### `GET /api/missions/{id}/eligible-instrumentists`

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::VIEW_ELIGIBLE_INSTRUMENTISTS`)

Retourne le roster des instrumentistes — chacun annoté de son éligibilité, **jamais
filtré** (D-102) : une personne indisponible reste dans la liste pour que le frontend
puisse l'afficher en fantôme (visible, non sélectionnable) plutôt que de la faire
disparaître sans explication.

> **D-196** — la liste comprend tous les instrumentistes **actifs** (plus les membres
> inactifs du site, fantômes `INACTIVE`) : une personne non affiliée au site de la mission
> y figure, grisée, avec `NO_SITE_MEMBERSHIP` (bloquant sous toutes les politiques), quel
> que soit son statut professionnel. Avant D-196, un freelance non affilié était absent de
> cette liste alors qu'il pouvait prendre la mission lui-même.
>
> **D-196 Révision 1 (2026-12-08)** — chaque candidat porte aussi `affiliated` (affilié au
> site du créneau ; `null` si inconnu ou sans site) et `pickerGroup`, le groupe où les
> sélecteurs l'affichent, décidé par le serveur : `AVAILABLE` (affilié, sélectionnable),
> `AFFILIATED_UNAVAILABLE` (affilié, non sélectionnable — motifs dans `reasons`),
> `NOT_AFFILIATED` (non affilié : masqué par défaut côté interface, jamais `selectable`,
> même sur une mission terminée). Mêmes champs sur `GET|POST /api/planning/v2/eligible-instrumentists`,
> `GET /api/planning/alerts/{id}/eligible-instrumentists` et `GET /api/missions/dispatch-candidates`.
> Les deux politiques bloquent désormais les mêmes motifs, `SCHEDULE_CONFLICT` compris.
>
> **D-196 Révision 2 (2026-12-09)** — `allowedActions` : ce que le manager peut faire de ce
> candidat dans ce contexte, décidé par le serveur — `["ASSIGN"]`,
> `["ASSIGN_ADMINISTRATIVE_CORRECTION"]` (mission **terminée**, personne non affiliée au site,
> aucun autre motif bloquant : correction exceptionnelle d'une activité réellement prestée,
> tracée `administrativeCorrection` dans l'audit `MISSION_REASSIGNED_POST_DEPLOY`) ou `[]`. Une
> mission future ne reçoit jamais `ASSIGN_ADMINISTRATIVE_CORRECTION`.

**Query params :**

| Param | Description |
|---|---|
| `policy` | `STRICT_ASSIGNMENT` (défaut) ou `PLANNING_MODIFICATION` — voir encadré D-102 ci-dessous |

**Réponse — 200 (D-102, remplace l'ancien `{eligible[], ineligible[]}`) :**

```json
{
  "missionId": 42,
  "missionStatus": "OPEN",
  "policy": "STRICT_ASSIGNMENT",
  "candidates": [
    {
      "id": 5, "name": "Alice Martin", "email": "alice@example.com",
      "eligible": true, "selectable": true,
      "affiliated": true, "pickerGroup": "AVAILABLE",
      "reasons": [], "unavailability": null, "conflict": null
    },
    {
      "id": 7, "name": "Bob Dupont", "email": "bob@example.com",
      "eligible": false, "selectable": false,
      "affiliated": true, "pickerGroup": "AFFILIATED_UNAVAILABLE",
      "reasons": ["ABSENT", "SCHEDULE_CONFLICT"],
      "unavailability": { "type": "ABSENCE", "dateStart": "2026-08-01", "dateEnd": "2026-08-16" },
      "conflict": { "missionId": 55, "siteName": "Alpha", "startAt": "2026-08-14T08:00:00", "endAt": "2026-08-14T18:00:00" }
    }
  ]
}
```

**Valeurs de `reasons` :**

| Valeur | Signification |
|---|---|
| `INACTIVE` | Compte inactif |
| `NO_SITE_MEMBERSHIP` | Pas d'affiliation au site — **bloquant sous toutes les politiques, pour tous (freelances compris) depuis D-196** (amende D-101/D-102) ; jamais appliqué à la correction d'une mission déjà terminée |
| `ABSENT` | Absent ce jour |
| `SCHEDULE_CONFLICT` | Conflit d'horaire avec une autre mission (tous sites, groupes et versions) — **bloquant sous les deux politiques depuis D-196 Révision 1** (révise D-091/D-102) |
| `ALREADY_ASSIGNED` | Mission déjà attribuée à un autre |
| `INCOMPATIBLE_STATUS` | Statut de la mission incompatible (non `OPEN`) |

**Notes :**
- `eligible` = fait brut, indépendant du contexte (`reasons` vide). `selectable` =
  contextualisé sous la `policy` de la réponse (`EligibilityResult::selectableUnder()`) —
  c'est le seul champ que le frontend doit utiliser pour désactiver une option ; il ne
  doit jamais recalculer l'éligibilité côté client (D-102).
- Délègue à `MissionEligibilityService::evaluateAllCandidates()` + `serializeCandidate()`
  (≤ 3 requêtes DB — D-036)
- Ajouté en Batch 15D, réponse enrichie en D-102 (Lot 2)

---

### `GET /api/missions/{id}/audit`

**AuthZ :** `MANAGER` / `ADMIN` ou chirurgien de la mission (`MissionVoter::VIEW_AUDIT`)

Retourne le journal chronologique (DESC) des `AuditEvent` liés à une mission déployée.

**Réponse — 200 :**

```json
[
  {
    "eventType": "MISSION_CLAIMED_FROM_POOL",
    "occurredAt": "2026-06-05T10:30:00+00:00",
    "actorId": 7,
    "actorName": "Bob Dupont",
    "payload": {}
  }
]
```

**Notes :**
- Lecture seule — aucun effet de bord, aucun `flush`
- Trié par `createdAt DESC`
- Ajouté en Batch 15F

---

### `POST /api/missions/{id}/assign-instrumentist`

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::ASSIGN_INSTRUMENTIST`) — corrigé en RC1-C (auparavant un check `ROLE_MANAGER` brut, qui excluait un compte `ADMIN` sans le rôle `MANAGER` explicite)

**Précondition :** `mission.status = DRAFT` uniquement — c'est le chemin d'assignation pré-déploiement. Une mission déployée doit passer par `/release`, `/cancel` ou `/reassign` (R-04, D-056).

**Body :**

```json
{ "instrumentistId": 12 }
```

`instrumentistId` peut être `null` pour retirer l'instrumentiste affecté.

**Réponse — 200 :** Mission complète avec le nouvel instrumentiste (ou `instrumentist: null`)

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé (ni `MANAGER` ni `ADMIN`) |
| `404` | Mission ou instrumentiste introuvable |
| `409` `MISSION_NOT_DRAFT` | Mission non `DRAFT` — utiliser `/release`, `/cancel` ou `/reassign` |
| `409` `INSTRUMENTIST_INCOMPATIBLE` | D-101 — le candidat n'est pas éligible pour ce créneau (voir encadré ci-dessous) |

**Effets backend :**
- `mission.instrumentist → newInstrumentist` (ou `null`)
- Statut inchangé (reste `DRAFT`)
- Pas d'`AuditEvent`, pas de `MissionLifecycleChangedMessage` — une mission `DRAFT` n'a aucune publication ni destinataire de notification, cohérent avec `create()`/`patch()` (RC1-C)
- Délègue à `MissionService::assignInstrumentistDraft()` — plus de mutation directe dans le contrôleur

> **D-101 — `409 INSTRUMENTIST_INCOMPATIBLE` (partagé par tous les chemins d'affectation
> pilotés par un manager)**
> Avant toute mutation, `MissionEligibilityService::evaluateForReassignment()` (source
> canonique unique, réutilise les mêmes requêtes absence/conflit qu'`evaluate()`) revalide
> le candidat : `NO_SITE_MEMBERSHIP`, `ABSENT`, `SCHEDULE_CONFLICT`, `INACTIVE` (et les
> exclusions D-151/D-152).
> **D-196** — l'affiliation au site est désormais exigée de tous, managers compris (amende
> D-101 : un manager pouvait affecter n'importe qui n'importe où), sauf pour la correction
> administrative d'une mission déjà terminée. La revalidation s'exécute dans la transaction
> qui écrit l'affectation, sous le verrou de l'instrumentiste (`InstrumentistScheduleLock`,
> lecture verrouillante de ses engagements) : deux affectations concurrentes de la même
> personne sur des missions qui se chevauchent ne peuvent plus réussir toutes les deux.
> Un verrou tenu trop longtemps par une autre opération sur cette personne → `409`
> « Le planning de cet instrumentiste est en cours de modification » (aussi en cas
> d'interblocage détecté par MySQL, D-196 Révision 1). Un interblocage survenu pendant
> l'écriture elle-même répond `409 CONCURRENT_MODIFICATION` « … rien n'a été enregistré.
> Réessayez. » (D-196 Révision 2) — jamais une 500.
> **D-196 Révision 3 (2026-12-09)** — le `409 INSTRUMENTIST_INCOMPATIBLE` porte, pour un
> `SCHEDULE_CONFLICT`, `error.conflict` (`missionId`, `surgeonName`, `siteName`, `startAt`,
> `endAt`, `missionStatus`, `source`) et, pour `apply-modifications`, `error.line`
> (`existingMissionId`, `date`, `startTime`, `endTime`, `surgeonId`, …) : la ligne refusée ;
> `error.message` les nomme. Une prestation multi-salles D-156 n'exempte un chevauchement que
> si elle est un groupe brouillon d'une même version (confirmation exigée au déploiement), un
> groupe confirmé par le manager ou une prestation passée — jamais sur les seuls critères.
> **D-196 Révision 1 (2026-12-08)** — `SCHEDULE_CONFLICT` bloque aussi en Mode Modification
> (`apply-modifications`, `policy=PLANNING_MODIFICATION`) : aucun parcours ne crée ni ne
> déplace un engagement futur sur un créneau occupé. Seul `updateSchedule()` d'un engagement
> existant (même instrumentiste) tolère, en le traçant (`toleratedConflict` dans l'audit
> `MISSION_TIME_CHANGED_POST_DEPLOY`) et en le signalant (alerte `INSTRUMENTIST_CONFLICT`) :
> la correction administrative d'une mission terminée avant et après le changement
> (`ADMINISTRATIVE_CORRECTION`), et un conflit conservé d'avant D-196 que le changement
> n'aggrave pas (`PRE_EXISTING_CONFLICT_NOT_AGGRAVATED` : mêmes missions chevauchées, aucun
> élargissement, même site et type).
> `error.violations` contient une entrée `{ field: "instrumentistId", message: "<raison>" }`
> par cause en échec. S'applique
> à `/assign-instrumentist`, `/release`→`/assign`, `/reassign`, `updateSchedule()`
> (Modification mode), `createPostDeploy()` (ajout post-déploiement), et à la branche
> `overrideLines` de `POST /api/planning/v2/generate` (voir `rejectedAssignments`
> ci-dessus — ce dernier chemin ne rejette jamais toute la génération, il neutralise
> seulement la ligne concernée). Corrige un incident réel (Sophie Collette, absente,
> affectée quand même via `overrideLines`) où aucun de ces contrôles n'existait.

---

### `POST /api/missions/{id}/release`

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::RELEASE`)

**Transition :** `ASSIGNED → OPEN`

Relâche la mission vers le pool. L'instrumentiste assigné est désengagé.

**Body :** `{}` (vide)

**Réponse — 200 :** Mission complète avec `status: "OPEN"`

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé |
| `404` | Mission introuvable |
| `409` | Mission non `ASSIGNED` |

**Effets backend :**
- `status → OPEN`, `instrumentist → null`
- `AuditEvent(MISSION_RELEASED_TO_POOL)` créé avec snapshot `fromInstrumentistName`
- `MissionLifecycleChangedMessage(RELEASED)` dispatché (async)

---

### `POST /api/missions/{id}/assignments/{assignmentId}/refuse` (D-151)

**AuthZ :** `ROLE_SURGEON` **et** chirurgien de cette mission (`MissionVoter::REFUSE_ASSIGNMENT`) —
le chirurgien d'une autre mission, l'instrumentiste et le manager reçoivent `403` (le manager
dispose de `release` / `reassign`).

**Transition :** `ASSIGNED → OPEN` — seule l'affectation est défaite, jamais la mission.

**Body :** `{"scope": "PUNCTUAL" | "DURABLE"}` (défaut `PUNCTUAL` ; `DURABLE` = refus + incompatibilité, D-152 ; toute autre valeur → `422`).

`{assignmentId}` est l'affectation que le chirurgien a vue (`currentAssignment.id`). Les
conditions sont décidées côté serveur, sous verrou de la mission, par
`MissionAssignmentRefusalPolicy` :

| Condition | Erreur `409` (`error.code`) |
|---|---|
| La mission a été attribuée à quelqu'un d'autre depuis | `ASSIGNMENT_SUPERSEDED` |
| L'affectation n'existe plus (déjà refusée, libérée…) — double clic, refus répété | `ASSIGNMENT_ALREADY_ENDED` |
| Affectation non acceptée volontairement (attribution manager, planning, reprise LEGACY…) | `ASSIGNMENT_NOT_REFUSABLE` |
| Après `min(assignedAt + 24 h, début de la mission)` | `REFUSAL_WINDOW_EXPIRED` |
| Moins de 12 h avant le début, ou données d'encodage / calcul financier existants | `REFUSAL_REQUIRES_MANAGER` |
| La mission a été modifiée entre-temps (lecture verrouillante) | `CONFLICT` |

**Réponse — 200 :** Mission complète (`status: "OPEN"`, `instrumentist: null`).

**Effets backend :**
- `MissionAssignment` terminée `REFUSED_BY_SURGEON`, `refusalScope = PUNCTUAL`, `endedBy` = chirurgien ;
- l'instrumentiste refusée ne peut plus jamais reprendre **cette** mission (`EligibilityReason::REFUSED_FOR_MISSION`
  sur toutes les voies : claim, liste des offres, sollicitation du pool, demande nominative,
  attribution et réaffectation manager, sélecteurs) ;
- `AuditEvent(MISSION_ASSIGNMENT_REFUSED_BY_SURGEON)` ;
- `MissionLifecycleChangedMessage(RELEASED, origin = SURGEON_REFUSAL)` : l'instrumentiste reçoit
  `PLANNING_MISSION_RELEASED` (formulation neutre imposée, e-mail « SurgicalHub — Mise à jour de
  votre mission ») ; les managers opérationnels reçoivent `ASSIGNMENT_REFUSED_BY_SURGEON`
  (origine réelle) ; le chirurgien ne reçoit rien ; le pool est sollicité comme pour un release.

---

### `POST /api/missions/{id}/assignment-review-request` (D-151)

**AuthZ :** `ROLE_SURGEON` et chirurgien de cette mission (`MissionVoter::REQUEST_ASSIGNMENT_REVIEW`).

Demande l'intervention des managers sur l'affectation en cours (délai de refus écoulé, mission
imminente ou commencée, affectation non refusable). **Aucun changement d'état** : jamais de
désaffectation automatique.

**Body :** `{}` — **Réponse — 200 :** Mission complète (`currentAssignment.reviewRequestedAt` renseigné).

Idempotente par affectation : une deuxième demande répond `200` sans nouvelle notification.
`409 REVIEW_NOT_POSSIBLE` si aucune affectation n'est en cours (mission ni `ASSIGNED` ni `IN_PROGRESS`).

**Effets backend :** `AuditEvent(MISSION_ASSIGNMENT_REVIEW_REQUESTED)`,
`MissionLifecycleChangedMessage(ASSIGNMENT_REVIEW_REQUESTED)` → `ASSIGNMENT_REVIEW_REQUESTED`
aux managers opérationnels (D-149).

---

### Détail mission — champs D-151

- `currentAssignment` (chirurgien de la mission et managers seulement, sinon `null`) :
  `{id, instrumentist: {id, name}, source, assignedAt, refusalDeadlineAt, refusable,
  refusalBlockedReason, reviewRequestedAt}`. `refusalDeadlineAt` n'existe que pour une
  acceptation volontaire (`POOL_CLAIM` / `OFFER_ACCEPTED`). `refusable` /
  `refusalBlockedReason` sont la décision de `MissionAssignmentRefusalPolicy`, jamais recalculée.
  Toujours `null` sur une mission `CANCELLED`, `REJECTED`, `CLOSED`, `OPEN` ou `DRAFT`
  (invariant D-150) ; `instrumentist` reste renseigné sur une mission `REJECTED`.
- `myAssignmentStatus: "ENDED"` : l'instrumentiste qui consulte a eu une affectation à cette
  mission, terminée. Si elle n'a plus d'autre droit de lecture, `GET /api/missions/{id}` lui
  sert une **vue minimale** (`MissionVoter::VIEW_FORMER_ASSIGNMENT`) : date, horaire, site, type,
  chirurgien — `instrumentist: null`, `allowedActions: ["view"]`, jamais de motif.
- `allowedActions` du chirurgien de la mission : `refuse_assignment` (refus possible
  maintenant) ou `request_assignment_review` (sinon, une fois par affectation).

---

### Incompatibilités chirurgien–instrumentiste (D-152)

Une incompatibilité active exclut l'instrumentiste de toutes les missions du chirurgien (motif
`SURGEON_INCOMPATIBILITY`, voir D-152). Représentation commune :
`{id, surgeon: {id, name}, instrumentist: {id, name}, origin: SURGEON_REFUSAL|SURGEON|MANAGER,
active, createdAt, createdByName, liftedAt, liftedByName, canLift, conflicts?}` — `conflicts`
(managers seulement) : `[{alertId, missionId, startAt, siteName}]`, missions futures encore
affectées à la paire.

| Méthode et route | AuthZ | Effet |
|---|---|---|
| `GET /api/me/blocked-instrumentists` | `ROLE_SURGEON` | ses incompatibilités actives |
| `GET /api/me/blockable-instrumentists?q=` | `ROLE_SURGEON` | instrumentistes qu'il peut bloquer : actifs de ses sites + freelances ; ceux qu'il bloque déjà restent listés → `{items: [{id, name, blocked, incompatibilityId}]}` (affichés « Bloqué », non sélectionnables) |
| `POST /api/me/blocked-instrumentists` `{instrumentistId}` | `ROLE_SURGEON` | crée (origine `SURGEON`) → 201 ; `422 INSTRUMENTIST_NOT_BLOCKABLE` hors périmètre ; `409 INCOMPATIBILITY_ALREADY_ACTIVE` |
| `GET /api/surgeons/{id}/incompatibilities` | manager | actives + historique, avec conflits |
| `GET /api/instrumentists/{id}/incompatibilities` | manager | idem côté instrumentiste |
| `GET /api/incompatibilities/candidates?surgeonId=\|instrumentistId=&q=&page=&limit=` | manager | recherche paginée côté serveur des contreparties : instrumentistes (fiche chirurgien) ou chirurgiens (fiche instrumentiste) actifs, y compris ceux déjà incompatibles (`blocked: true`, `incompatibilityId` de l'incompatibilité active à lever — jamais une deuxième création) ; chaque terme de `q` sur prénom, nom ou e-mail ; `limit` 1–50 (défaut 20) → `{items: [{id, name, email, blocked, incompatibilityId}], page, limit, total, hasMore}` ; un seul des deux identifiants (sinon 422), personne inconnue 404, mauvais rôle 422 |
| `POST /api/incompatibilities` `{surgeonId, instrumentistId}` | manager | crée (origine `MANAGER`) → 201 ; `422 INCOMPATIBILITY_INVALID_PAIR` |
| `POST /api/incompatibilities/{id}/lift` | manager, ou le chirurgien pour ses propres blocages | lève (une fois, `409 INCOMPATIBILITY_ALREADY_LIFTED`), ferme ses conflits ouverts |

À la création, chaque mission future du chirurgien encore `ASSIGNED` à l'instrumentiste devient
une alerte planning `SURGEON_INCOMPATIBILITY` (non ignorable, non résoluble à la main ; voir
`POST /api/planning/alerts/{id}/ignore|resolve` → 409) ; aucune mission n'est modifiée.
`GET /api/planning/v2/eligible-instrumentists` accepte `surgeonId` (sinon le chirurgien de
`excludeMissionId`). `POST /api/missions/{id}/assignments/{assignmentId}/refuse` accepte
désormais `{"scope": "DURABLE"}` (refus + blocage, D-152).

---

### `POST /api/missions/{id}/cancel`

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::CANCEL`)

**Transition :** `DRAFT|OPEN|ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS → CANCELLED` (D-182) ;
`SUBMITTED|VALIDATED → ENCODING_IN_PROGRESS → CANCELLED` dans la même opération, une fois la
correction confirmée (`correctionConfirmed`)

« Programme annulé » : la mission n'a pas eu lieu. Directement depuis `ASSIGNED` (aucune remise au
pool préalable), et aussi quand l'heure de début est passée (`IN_PROGRESS`) ou l'encodage commencé
(`ENCODING_IN_PROGRESS`). Règle unique : `MissionCancellationPolicy` (servie dans le détail,
`cancellation`, et `allowedActions`).

**Body :**

```json
{ "reason": "Chirurgien absent", "internalComment": "Appel du bloc à 9 h", "correctionConfirmed": true }
```

Tous les champs sont optionnels. `reason` est repris dans l'e-mail d'annulation ;
`internalComment` reste dans l'historique (managers seulement), jamais dans une notification.

**Encodage soumis ou validé (non facturé)** : la correction explicite est faite d'abord, dans la
même transaction et sous le même verrou, quand `correctionConfirmed: true` (sinon `409
CANCELLATION_CORRECTION_REQUIRED`, rien n'est modifié) — `SUBMITTED` : renvoi en correction
(mêmes écritures que `POST …/encoding/reject`, `MISSION_ENCODING_REJECTED`) ; `VALIDATED` :
réouverture (mêmes écritures et contrôles que `POST …/encoding/reopen`, calcul verrouillé relu en
base, `MISSION_ENCODING_REOPENED`, calculs ouverts marqués obsolètes). Motif historisé dans
l'encodage : « Annulation de la mission : programme annulé. <reason> » (ou « remplacée par la
mission #N »), payload `beforeCancellation: true`. AuthZ supplémentaire :
`MissionVoter::ENCODING_REJECT` / `ENCODING_REOPEN`. Aucune notification de demande de
correction : seule l'annulation est notifiée. Une mission d'une prestation multi-salles soumise
ou validée reste refusée (correction de toute la prestation d'abord).

**Réponse — 200 :** Mission complète avec `status: "CANCELLED"`

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé |
| `404` | Mission introuvable |
| `409` `CANCELLATION_CORRECTION_REQUIRED` | Encodage soumis / validé : `correctionConfirmed: true` requis (`error.correction` : `REJECT` \| `REOPEN`) |
| `409` `CANCELLATION_ENCODING_SUBMITTED` | Encodage soumis d'une prestation multi-salles : renvoyer d'abord toute la prestation en correction |
| `409` `CANCELLATION_ENCODING_VALIDATED` | Encodage validé d'une prestation multi-salles : rouvrir d'abord toute la prestation |
| `409` `CANCELLATION_MISSION_BILLED` | Calcul financier verrouillé (facturée) : jamais annulée, correction financière explicite |
| `409` `CANCELLATION_MISSION_CLOSED` | Mission clôturée |
| `409` `CANCELLATION_SHARED_PRESENCE` | Mission d'une présence commune (multi-salles) : la détacher d'abord |
| `409` `CANCELLATION_PRESTATION_CONTENT` | Mission qui porte les interventions / le matériel d'une prestation multi-salles (D-156) : corriger d'abord l'encodage de la prestation |
| `409` `CANCELLATION_NOT_POSSIBLE` | Déjà annulée, déclaration en attente (la refuser), refusée |

**Effets backend :**
- `status → CANCELLED`, instrumentiste retirée (affectation close `CANCELLED`, D-150)
- encodage existant (heures, interventions, matériel) **conservé tel quel sur la mission annulée**,
  pour la traçabilité seulement : jamais validé (une mission annulée n'est plus encodable), jamais
  facturé (`isBillable()` = `VALIDATED`), exclu des statistiques d'activité ;
- calculs financiers `CALCULATED` / `APPROVED` laissés par une réouverture → `CANCELLED`
  (`FINANCIAL_CALCULATION_CANCELLED`) ;
- `AuditEvent(MISSION_CANCELLED_POST_DEPLOY)` : `reason`, `previousStatus`, `cancellationReason:
  PROGRAM_CANCELLED`, `archivedEncoding` (faits d'encodage ou `null`), `internalComment`,
  `encodingCorrection` (`{action, fromStatus, obsoleteFinancialCalculationIds}` ou `null`) ;
- `MissionLifecycleChangedMessage(CANCELLED)` dispatché (async) → `PLANNING_MISSION_CANCELLED`
  (e-mail activé par défaut) à l'instrumentiste retirée et au chirurgien — **seulement si la
  mission n'était pas terminée à l'instant de l'annulation** (D-190 : `endAt` > `occurredAt`).
  Une mission déjà terminée (`endAt` ≤ instant de l'action) est annulée et auditée à l'identique,
  sans aucune notification (in-app, push, e-mail).

Les appelants automatiques (réaction aux absences, salle libérée, modifications de planning)
gardent leur règle étroite (`DRAFT|OPEN|ASSIGNED`, sans encodage).

---

### `GET /api/missions/{id}/replacement-candidates` (D-182)

**AuthZ :** `MissionVoter::CANCEL` sur la mission à annuler.

Les missions existantes qui peuvent être conservées à sa place : même jour (Europe/Brussels),
même site, même chirurgien, horaires qui se recouvrent, une instrumentiste dessus, statut
`DECLARED|ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS|SUBMITTED|VALIDATED|CLOSED`, pas déjà conservée
à la place d'une autre mission annulée.

**Réponse — 200 :** `{ items: [{ id, status, startAt, endAt, siteName, roomLabel, instrumentist:
{id, firstname, lastname}, declared, hasEncodingData }] }`

### `POST /api/missions/{id}/cancel-as-replaced` (D-182)

**AuthZ :** `MissionVoter::CANCEL` sur la mission annulée ; `MissionVoter::APPROVE_DECLARED` sur la
mission conservée quand sa déclaration est validée par la même opération.

« Mission remplacée par une autre mission » : la mission `{id}` est annulée comme doublon d'une
mission existante (ex. créée par la remplaçante), conservée intégralement avec son encodage.

**Body :**

```json
{ "replacementMissionId": 77, "approveReplacement": true, "expectedReplacementStatus": "DECLARED", "internalComment": "…", "correctionConfirmed": true }
```

`correctionConfirmed` : comme pour `POST …/cancel`, la mission annulée soumise / validée est
d'abord corrigée dans la même transaction (sinon `409 CANCELLATION_CORRECTION_REQUIRED`, et la
validation éventuelle de la mission conservée est annulée avec le reste).

**Une seule transaction**, les deux missions verrouillées : contrôle de compatibilité (mêmes règles
que les candidats), `expectedReplacementStatus` (sinon `409 CANCELLATION_REPLACEMENT_CHANGED`),
règle d'annulation de `{id}` ; puis, si demandé et la mission conservée `DECLARED`, validation de
sa déclaration (`DECLARED → ASSIGNED`, `MISSION_DECLARED_APPROVED`) ; audit
`MISSION_KEPT_AS_REPLACEMENT` sur la mission conservée ; annulation de `{id}`
(`cancellationReason: REPLACED_BY_MISSION`, `replacementMissionId`, `mission.replaced_by_mission_id`).
Tout refus annule tout : jamais une validation sans l'annulation, ni l'inverse.

**Réponse — 200 :** `{ operationId, cancelledMissionId, replacementMissionId, approved, recipients:
[{userId, name, roles}] }` — statut réel des envois :
`GET /api/missions/reassignment-operations/{operationId}`.

**Notifications** (`MISSION_REASSIGNMENT_NOTICE`, une seule par personne) : l'instrumentiste de la
mission annulée (mission retirée de son planning), la remplaçante **seulement si la validation a eu
lieu** (« SurgicalHub – Mission confirmée »), le chirurgien (changement d'instrumentiste, jamais
une annulation du programme). Aucun `PLANNING_MISSION_CANCELLED` ni `MISSION_DECLARED_APPROVED`
en plus.

**Erreurs :** `409 CANCELLATION_REPLACEMENT_INCOMPATIBLE` (autre jour / site / chirurgien,
horaires disjoints, statut, déjà conservée pour une autre mission), `409
CANCELLATION_REPLACEMENT_CHANGED`, les `409` de `/cancel`, `422` (`replacementMissionId` absent),
`403`, `404`.

---

### `POST /api/missions/{id}/reassign`

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::REASSIGN`)

**Transition :** `ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS →` même statut (nouvel instrumentiste) — D-181

Réassigne une mission à un autre instrumentiste. Le statut ne change pas. Depuis D-181, c'est
la même opération que `POST /api/missions/reassignments` avec une seule mission (voir
ci-dessous) : la date du jour ou une heure de début dépassée ne bloquent pas, les trois
personnes concernées sont informées (`MISSION_REASSIGNMENT_NOTICE`).

**Body :**

```json
{
  "instrumentistId": 12,
  "expectedInstrumentistId": 7,
  "mode": "DIRECT",
  "relayAt": null,
  "comment": "facultatif — commentaire interne, jamais transmis"
}
```

`expectedInstrumentistId`, `mode` (`DIRECT` par défaut | `RELAY`), `relayAt` et `comment` sont
facultatifs (D-181). `confirmEncodingData` / `encodingDataReason` (D-156) restent acceptés.

**Réponse — 200 :** Mission complète avec le nouvel instrumentiste

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé |
| `404` | Mission introuvable / instrumentiste cible introuvable |
| `409` `REASSIGNMENT_ENCODING_SUBMITTED`, `REASSIGNMENT_ENCODING_VALIDATED`, `REASSIGNMENT_MISSION_CLOSED` | D-181 — encodage soumis / validé, mission clôturée : message expliquant la correction à appliquer |
| `409` `REASSIGNMENT_SHARED_PRESENCE` | D-181 — mission d'une présence commune (prestation multi-salles) : la détacher d'abord |
| `409` `REASSIGNMENT_NOT_POSSIBLE` | Mission sans instrumentiste à remplacer (`OPEN`, `DRAFT`, `CANCELLED`…) |
| `409` `REASSIGNMENT_ASSIGNMENT_CHANGED` | D-181 — `expectedInstrumentistId` ne correspond plus (mission modifiée entre-temps) |
| `409` `REASSIGNMENT_NO_CHANGE` | Même instrumentiste : aucune modification, aucun e-mail |
| `409` `MISSION_HAS_ENCODING_DATA` | D-156 — encodage existant : utiliser le relais (`mode: RELAY`) |
| `409` `INSTRUMENTIST_INCOMPATIBLE` | D-101 — voir encadré sous `/assign-instrumentist` |
| `422` | `instrumentistId` manquant ou invalide |

**Effets backend :**
- `mission.instrumentist → newInstrumentist` (historique `MissionAssignment`, D-150)
- `AuditEvent(MISSION_REASSIGNED_POST_DEPLOY)` avec `fromInstrumentistId/Name`, `toInstrumentistId/Name`, `actorId/Name`, `missionStatus`, `internalComment` éventuel
- `MissionReassignmentNotificationMessage` dispatché (async) après commit — ce chemin ne dispatche plus `MissionLifecycleChangedMessage(REASSIGNED)`

---

### `POST /api/missions/reassignments` (D-181)

**AuthZ :** `MissionVoter::REASSIGN` vérifié **pour chaque mission** (refus = résultat `FORBIDDEN`).

Change l'instrumentiste d'une ou plusieurs missions publiées en une seule opération (absence
imprévue sur une journée…). Chaque mission est contrôlée, verrouillée et enregistrée **seule**
(`MissionPostDeployService::reassign()` ou `::relay()`) : un refus n'annule ni ne masque les
autres ; aucune mission n'est laissée à moitié modifiée.

**Body :**

```json
{
  "items": [
    { "missionId": 101, "instrumentistId": 12, "expectedInstrumentistId": 7, "mode": "DIRECT" },
    { "missionId": 102, "instrumentistId": 15, "expectedInstrumentistId": 7, "mode": "RELAY", "relayAt": "2026-11-03T10:30:00+01:00" }
  ],
  "comment": "facultatif — commentaire interne (audit uniquement)"
}
```

- `items` : 1 à 50 missions, chacune au plus une fois (`422` sinon).
- `mode` : `DIRECT` (défaut) — toute la mission change de mains ; `RELAY` — la mission s'arrête
  à `relayAt` avec la première instrumentiste et une mission de relais liée continue avec la
  remplaçante. Le mode doit figurer dans `reassignment.modes` du détail de la mission.
- `expectedInstrumentistId` : l'instrumentiste vue à l'écran (protection contre deux managers).

**Réponse — 200 :**

```json
{
  "operationId": "01a1a10c-8f95-7388-bf2e-9304293a241d",
  "results": [
    { "missionId": 101, "status": "DONE", "mode": "DIRECT", "relayMissionId": null },
    { "missionId": 102, "status": "FAILED", "error": { "status": 409, "code": "INSTRUMENTIST_INCOMPATIBLE", "message": "…", "reasons": ["SCHEDULE_CONFLICT"] } }
  ],
  "recipients": [ { "userId": 7, "name": "Ole Salve", "roles": ["PREVIOUS_INSTRUMENTIST"] } ]
}
```

`error.code` : ceux de `/reassign` ci-dessus, plus `REASSIGNMENT_RELAY_TIME_INVALID` (`relayAt`
absent ou hors de ]début, fin prévue[), `REASSIGNMENT_MODE_NOT_AVAILABLE`, `FORBIDDEN`,
`NOT_FOUND`, `VALIDATION_FAILED`. `recipients` : les personnes qui seront informées
(dédupliquées, avec leurs rôles).

**Effets backend :** voir `/reassign` ; pour un relais, `AuditEvent(MISSION_RELAYED)` sur la
mission d'origine (`role: ORIGINAL`) et sur la mission de relais (`role: RELAY`) avec
`originalMissionId`, `relayMissionId`, `relayAt`, `previousEndAt`, `from/to`, `actor`,
`internalComment`. Un seul `MissionReassignmentNotificationMessage` par opération, et
seulement s'il y a eu au moins un changement réel.

### `GET /api/missions/reassignment-operations/{operationId}` (D-181)

**AuthZ :** `MANAGER` / `ADMIN` (`MissionVoter::VIEW_REASSIGNMENT_OPERATION`).

Statut **réel** des notifications d'une opération, lu dans les traces du `NotificationDispatcher` :

```json
{
  "operationId": "…",
  "recipients": [
    { "userId": 15, "name": "Jean Martin", "missionIds": [101],
      "email": { "status": "SENT", "skipReason": null, "at": "…" },
      "inApp": { "status": "SENT", "skipReason": null, "at": "…" } }
  ]
}
```

`email.status` : `QUEUED` | `SENT` (accepté par le transport, jamais « lu ») | `FAILED` |
`SKIPPED` (`skipReason` : `DISABLED_BY_PREFERENCE`, `NO_EMAIL_ADDRESS`…). Un destinataire absent
de la liste n'a pas encore été traité par le worker.

### Détail mission — champs D-181

`GET /api/missions/{id}` porte, pour les managers, `reassignment` :
`{ modes: ["DIRECT"|"RELAY"…] (le premier est à proposer ; vide = impossible), blockedReason: {code, message}|null, relayWindow: {from, to}|null }`,
et pour tous `relay` : `{ relayOfMissionId, relayMissionIds }` ou `null`. `allowedActions`
contient `reassign` aussi pour `IN_PROGRESS` / `ENCODING_IN_PROGRESS` quand un mode existe.

### Détail mission — champs D-182

`GET /api/missions/{id}` porte, pour les managers, `cancellation` : `{ blockedReason: {code,
message}|null, correction: {action: "REJECT"|"REOPEN", message}|null, hasEncodingData,
notifiesParticipants }` (`MissionCancellationPolicy` ; `notifiesParticipants` D-190 : `false` =
mission terminée, l'annuler maintenant ne prévient personne), et pour tous `replacement` : `{ replacedByMissionId,
replacesMissionIds }` ou `null`. Les éléments de `GET /api/missions` portent aussi, pour les
managers, `cancellation` : `{ blockedReason, correction, notifiesParticipants }`. `allowedActions` contient `cancel`
aussi pour `IN_PROGRESS` / `ENCODING_IN_PROGRESS`, `SUBMITTED` et `VALIDATED` non facturée,
jamais quand `blockedReason` est servi — calculé avec la prestation multi-salles de la mission
(liste et détail), exactement comme le contrôle serveur : le client affiche alors l'action
désactivée avec `blockedReason.message`, jamais une opération engagée puis refusée.

---

### `POST /api/missions/{id}/submit`

**AuthZ :** `MissionVoter::SUBMIT`

**Transition :** `DECLARED\|ASSIGNED\|IN_PROGRESS\|ENCODING_IN_PROGRESS\|SUBMITTED → SUBMITTED`

**Body (optionnel) :**

```json
{ "comment": "Consultation de suivi, aucun matériel utilisé." }
```

**Règles :**
- Ne verrouille pas l'encodage
- **Legacy, inchangé pour compatibilité frontend** (Lot 7, D-070) : délègue à
  `MissionEncodingWorkflowService::complete()`, le même point d'entrée métier que
  `POST /api/missions/{id}/encoding/complete` (§7.1) — jamais deux implémentations.
- **Justification obligatoire si aucun matériel (D-080)** : si le serveur ne trouve
  aucune ligne de matériel active (quantité strictement positive), `comment` devient
  obligatoire et non-blanc — sinon `422`. Voir §32 pour le détail complet de la règle.

---

## 5. Missions déclarées (Unforeseen activity)

### `POST /api/missions/declare`

**AuthZ :** `INSTRUMENTIST` uniquement

**Body :**

```json
{
  "siteId": 1,
  "surgeonId": 45,
  "type": "BLOCK",
  "startAt": "2026-02-20T14:00:00+01:00",
  "endAt": "2026-02-20T18:30:00+01:00",
  "comment": "Urgence fin de journée"
}
```

**Effet backend :**

- `status = DECLARED`
- `instrumentist_user_id = currentUser`
- `createdBy = currentUser`
- `declaredAt = now()`
- Publication interdite
- Audit `MISSION_DECLARED`

**Réponse :**

```json
{
  "id": 123,
  "status": "DECLARED",
  "allowedActions": ["view", "encoding", "submit"]
}
```

**Erreurs possibles :**

| Code | Description |
|---|---|
| `403` | Rôle ≠ `INSTRUMENTIST` |
| `400` | Données invalides |
| `403` | Instrumentiste non autorisé sur site |

---

### `POST /api/missions/{id}/approve-declared`

**AuthZ :** `MANAGER` / `ADMIN`

**Précondition :** `mission.status = DECLARED`

**Transition :** `DECLARED → ASSIGNED`

- Audit `MISSION_DECLARED_APPROVED`
- Notification instrumentiste
- **D-196 (B01-3)** — jamais refusée pour un conflit : une mission imprévue décrit une activité
  réellement prestée. Le conflit qu'elle révèle est servi au manager **avant** l'approbation
  dans `GET /api/missions/{id}` (`declarationReview`, managers seulement, mission `DECLARED`) :
  `{ "reasons": ["SCHEDULE_CONFLICT"], "conflicts": [{ "missionId": 812, "missionStatus":
  "ASSIGNED", "siteName": "…", "surgeonName": "…", "startAt": "…", "endAt": "…", "source":
  "PERSISTED" }] }` ; relu sous le verrou de l'instrumentiste à l'approbation et conservé dans
  le payload de l'audit (`approvedDespite`). La déclaration elle-même (`POST /declare`) garde la
  même trace dans `MISSION_DECLARED` (`declarationReview`).

**Erreurs :**

| Code | Description |
|---|---|
| `400` | Mission non `DECLARED` |
| `403` | Non manager |

---

### `POST /api/missions/{id}/reject-declared`

**AuthZ :** `MANAGER` / `ADMIN`

**Précondition :** `mission.status = DECLARED`

**Transition :** `DECLARED → REJECTED`

- Audit `MISSION_DECLARED_REJECTED`
- Mission non supprimée — statut terminal

**Erreurs :**

| Code | Description |
|---|---|
| `400` | Mission non `DECLARED` |
| `403` | Non manager |

---

## 6. Règles spécifiques `DECLARED`

Une mission `DECLARED` **ne peut pas** :

- Être publiée
- Être claimée
- Passer à `VALIDATED`
- Passer à `CLOSED`
- Générer d'`ImplantSubMission` facturable
- Déclencher une facturation

**Transitions autorisées uniquement :**

```
DECLARED → ASSIGNED
DECLARED → REJECTED
```

---

## 7. Encodage Mission

### `GET /api/missions/{id}/encoding`

**AuthZ :** `MissionVoter::EDIT_ENCODING`

**Inclut :**
- `mission` (id, type, status, surgeonId — D-178, allowedActions)
- `interventions` (voir §8 — `interventionType`/`primaryFirm` depuis Lot 5,
  `suggestedMaterials`/`coherence` depuis Lot 6)
- `interventionTypeRequests` (Lot 5, D-068 — demandes `PENDING` uniquement, voir §23)
- `materialLines`
- `catalog` (`items`, `firms`, `interventionTypes` — actifs uniquement, Lot 5)
- `coherenceSummary` (Lot 7, D-070 — voir §32, informationnel uniquement)
- `encodingComments[]` (Lot 7, D-070 — commentaires manager historisés, voir §32)
- `progress` (D-122) — `{ interventionCount, encodedInterventionCount, materialLineCount }`,
  lu depuis la **même requête** que le suivi des encodages (`EncodingTrackingRepository`,
  D-118) : interventions **réelles** uniquement (jamais un draft `OPEN`/`KEPT_AS_HISTORY`,
  qui restent listés dans `entries`), "encodée" = au moins une ligne de matériel active
  (`quantity > 0`) rattachée à l'intervention, `materialLineCount` = lignes actives de la
  mission. Le frontend affiche ces valeurs telles quelles, jamais recomptées depuis `entries`.

> **Lot 6 — un seul aller-retour, jamais N+1 :** `suggestedMaterials`/`coherence` de
> **toutes** les interventions de la mission sont calculés à partir d'une seule requête
> supplémentaire groupée par couples `(interventionType, primaryFirm)` réellement
> présents — jamais une requête par intervention (voir `MissionEncodingService::
> loadSuggestedMaterialsByTypeAndFirm()`).

> **D-193 — présence du délégué** (chaque intervention réelle, dans `entries` et
> `interventions` ; `null` pour un draft). Deux informations distinctes, servies par le backend :
> - `representativePresenceRecorded` : réponse historiquement enregistrée — `PRESENT`, `ABSENT`,
>   `NOT_RECORDED` (aucune réponse, **jamais** une absence). Exposée telle quelle, même si la
>   politique actuelle ne pose pas la question (la donnée brute reste dans `representativePresent`).
> - `representativePresenceRelevant` : pertinence de la présence selon le paramétrage commercial
>   **actuel** de la prestation (`FirmServiceOffering.representativePresenceRelevant`, même lecture
>   que le contrôle de validation) ; `false` sans firme, sans type ou sans prestation configurée.
>
> Purement informatif : aucune conséquence tarifaire. Le frontend associe ce couple à un libellé
> (« Délégué présent / absent / non renseigné / non applicable », avec la mention « Sans incidence
> selon le paramétrage actuel » pour une réponse enregistrée sur une prestation non pertinente) et
> n'affiche rien sans couple servi. Remplace `representativePresenceState` (jamais fusionné).

> Fonctionne aussi pour les missions `DECLARED`.

> **materialItemRequests dans l'encoding :** seules les demandes avec `status = PENDING` sont incluses. Les demandes RESOLVED ou IGNORED n'apparaissent pas (la RESOLVED génère une MaterialLine visible dans `materialLines`).

> **interventionTypeRequests dans l'encoding :** même règle (`PENDING` uniquement), mais au niveau mission — pas rattachées à une intervention, puisqu'aucune intervention ne peut exister sans type valide (voir §8 et §23).

---

## 8. Interventions

**Lot 5 (D-068)** — `MissionIntervention` rattachée au référentiel fermé `InterventionType` : `interventionTypeId` obligatoire, `primaryFirmId` facultatif. `code`/`label` texte libre (client) ont disparu du payload — ce sont désormais un **instantané figé côté serveur** au moment de la création (copié depuis `interventionType.code`/`.label`), jamais recalculé ensuite même si le manager renomme ou désactive le type. Les lignes créées avant ce lot restent `interventionType: null` (non mappées, ex: mission #529) — legacy, non recalculées.

**AuthZ :** `MissionVoter::EDIT_ENCODING` (instrumentiste assigné)

- Autorisé également si `mission.status = DECLARED`
- Interdit si `mission.status = REJECTED`

### `POST /api/missions/{missionId}/interventions`

**Body JSON :**

```json
{
  "interventionTypeId": 12,
  "primaryFirmId": 4,
  "orderIndex": 0,
  "representativePresent": true
}
```

| Champ | Requis | Description |
|---|---|---|
| `interventionTypeId` | ✓ | Doit exister et être `active` |
| `primaryFirmId` | — | Doit exister et être `active` si fourni |
| `orderIndex` | ✓ | Position d'affichage |
| `representativePresent` | — | D-101 — donnée factuelle ("délégué présent ?"), jamais financière |
| `selectedChoiceOptionId` | — | D-111 — tarification firme conditionnée à un choix obligatoire, donnée factuelle, jamais financière |

**Réponse — 201 :** `{ "id": 88, "orderIndex": 0, "representativePresent": true, "selectedChoiceOptionId": null }`

**Validation serveur — présence du délégué (D-101, finalisation UX instrumentiste) :** si la
prestation effective (`primaryFirm` × `interventionType` résolus, via `FirmServiceOffering`)
a `representativePresenceRelevant = true`, `representativePresent` **doit** valoir `true` ou
`false` — jamais `null`/absent. Sans firme résolue (`primaryFirmId` omis), la question n'est
jamais pertinente et aucune réponse n'est exigée. Défendu côté serveur (`InterventionService`),
pas uniquement côté frontend.

**Validation serveur — choix obligatoire (D-111) :** même principe : si la prestation
effective a un `choiceGroup` opérationnel (actif, ≥ 2 options actives), `selectedChoiceOptionId`
est requis (422 sinon) et doit désigner une option appartenant à ce groupe (422 sinon —
défense contre un id arbitraire).

**Erreurs (codes stables, voir `ApiExceptionSubscriber`) :**

| Code | Status | Description |
|---|---|---|
| `INTERVENTION_TYPE_NOT_FOUND` | 404 | `interventionTypeId` inexistant |
| `INTERVENTION_TYPE_INACTIVE` | 422 | Type désactivé |
| `PRIMARY_FIRM_NOT_FOUND` | 404 | `primaryFirmId` inexistant |
| `PRIMARY_FIRM_INACTIVE` | 422 | Firme désactivée |
| — (422, message brut) | 422 | `representativePresent` manquant alors que la prestation l'exige — message : "Indiquez si un délégué de {Firme} était présent." |
| — (422, message brut) | 422 | `selectedChoiceOptionId` manquant alors que la prestation l'exige, ou option ne correspondant pas à cette prestation |
| `INCOMPATIBLE_CHOICE_MATERIAL` | 409 | (sur `POST/PATCH .../material-lines`) matériel appartenant à une AUTRE option du même groupe que celle sélectionnée |

### `PATCH /api/missions/{missionId}/interventions/{interventionId}`

**Body JSON (tous les champs optionnels) :**

```json
{
  "interventionTypeId": 15,
  "primaryFirmId": null,
  "orderIndex": 2,
  "representativePresent": null,
  "selectedChoiceOptionId": 57,
  "confirmRemoveIncompatibleMaterial": false
}
```

- `interventionTypeId`, si fourni, ré-dérive aussi le snapshot `code`/`label` depuis le nouveau type (jamais de retrait — un type reste toujours obligatoire).
- `primaryFirmId` supporte le **tri-état** : clé absente = inchangé ; `null` explicite = retrait ; valeur = définit/remplace.
- `representativePresent` supporte le même tri-état (D-101) : clé absente = inchangé ; `null` explicite = efface une réponse devenue obsolète (ex: changement vers une firme/prestation non pertinente — voir `EditInterventionDialog.tsx`) ; `true`/`false` = répond.
- `selectedChoiceOptionId` supporte le même tri-état (D-111) : clé absente = inchangé ; `null` explicite = retire la sélection ; valeur = nouvelle option.
- **Validation serveur** : dès que la requête touche `interventionTypeId`, `primaryFirmId`, `representativePresent` ou `selectedChoiceOptionId`, le serveur recalcule la prestation effective (valeurs fournies fusionnées avec l'existant) et applique les mêmes règles qu'à la création. Un PATCH qui ne touche à aucun de ces champs (ex: réordonnancement via `orderIndex` seul) n'est jamais bloqué par ces règles, y compris sur une ancienne intervention jamais répondue.
- **D-111 — changement de choix avec matériel déjà encodé** : si le nouveau choix rendrait incompatible un `MaterialLine` déjà attaché à cette intervention, la requête échoue avec `409 CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION` (corps `error.violations: [{ materialLineId, materialItemLabel }]`) tant que `confirmRemoveIncompatibleMaterial: true` n'est pas explicitement fourni — jamais de suppression silencieuse. Confirmé, la ligne incompatible est retirée et la nouvelle sélection appliquée dans la même transaction.
- Réponse — **204** (pas de corps).

**D-154 — concurrence :** envoyer la version lue (`version`, servie par `GET .../encoding`)
en `If-Match: "N"`. Version différente → `409 ENCODING_CONCURRENT_MODIFICATION` (rien
n'est écrit, relire l'encodage) ; `If-Match` absent → `428 ENCODING_VERSION_REQUIRED` pour
le chirurgien de la mission (facultatif pour l'instrumentiste et le manager, compatibilité).
**D-191 — CORS :** `If-Match` figure dans `allow_headers` (`nelmio_cors.yaml`) ; sans lui, le
preflight du navigateur (front et API sur deux origines) est refusé (400) et la requête n'est
jamais envoyée (« Network Error »). Tout nouvel en-tête client doit y être ajouté.

### `DELETE /api/missions/{missionId}/interventions/{interventionId}`

_(Inchangé, sauf **D-154** : même `If-Match` / `409` / `428` que le `PATCH`.)_

**D-192 :** supprime aussi le matériel de l'intervention, dans la même transaction. Une ligne de calcul
financier historique qui la référence est conservée (référence libérée, `sourceMissionInterventionId`
conservé). Refus `409` (rien supprimé), `error.code` :
`ENCODING_DELETION_FINANCIAL_DOCUMENT` (facture / relevé), `ENCODING_DELETION_FINANCIAL_LOCKED`,
`ENCODING_DELETION_FINANCIAL_ACTIVE` (calcul approuvé non invalidé : rouvrir), `ENCODING_DELETION_SNAPSHOT_INCOMPLETE`,
`ENCODING_DELETION_LINKED_REQUESTS` (`error.linked` : demandes catalogue, signalements, demandes résolues),
`ENCODING_DELETION_BUSY`, `ENCODING_DELETION_REFERENCED`. Un calcul provisoire (`CALCULATED`) non invalidé
qui la contient est invalidé.

### Champs Lot 6 (D-069) dans chaque intervention de `GET .../encoding`

```json
{
  "id": 88,
  "code": "PTG", "label": "Prothèse totale de genou",
  "interventionType": { "id": 12, "code": "PTG", "label": "Prothèse totale de genou" },
  "primaryFirm": { "id": 4, "name": "Zimmer Biomet" },
  "selectedChoiceOptionId": null,
  "selectedChoiceOptionLabel": null,
  "suggestedMaterials": [
    { "id": 45, "firm": { "id": 4, "name": "Zimmer Biomet" }, "label": "Anchor suture 5.5mm", "referenceCode": "AR-1234", "unit": "pièce", "isImplant": false, "active": true }
  ],
  "coherence": {
    "hasNoMaterialLines": false,
    "unusedSuggestedMaterialItemIds": [45],
    "unexpectedMaterialItemIds": [],
    "materialLineIdsFromOtherFirm": []
  }
}
```

- `suggestedMaterials` : matériels suggérés par la prestation (`FirmServiceOffering`)
  couvrant `(interventionType, primaryFirm)` — **vide** si `primaryFirm` n'est pas
  défini ou si aucune prestation ne couvre ce couple (jamais une agrégation
  ambiguë toutes firmes confondues).
- `coherence` : signaux **informationnels, jamais bloquants** — préparent de futurs
  contrôles qualité manager, l'UX des avertissements n'est pas de ce lot.
  - `hasNoMaterialLines` : aucune ligne matériel sur cette intervention.
  - `unusedSuggestedMaterialItemIds` : suggérés mais pas encore ajoutés.
  - `unexpectedMaterialItemIds` : ajoutés mais absents de la liste suggérée (y compris
    ceux d'une autre firme — ne pas être suggéré et venir d'ailleurs sont deux faits
    distincts, tous deux vrais pour un même matériel).
  - `materialLineIdsFromOtherFirm` : lignes dont la firme diffère de `primaryFirm`.

### `GET /api/intervention-types/{id}/encoding-context` (Lot 6, D-069)

**AuthZ :** Tout utilisateur authentifié (comme `GET /api/intervention-types`) — c'est
l'instrumentiste, pas seulement le manager, qui en a besoin pendant l'encodage.

Réponse riche renvoyée quand l'instrumentiste sélectionne un `InterventionType` :
regroupe prestations, matériels suggérés et firme principale suggérée en un seul appel
plutôt que d'enchaîner plusieurs requêtes pour ouvrir une intervention.

**Réponse — 200 :**

```json
{
  "interventionType": { "id": 12, "code": "PTG", "label": "Prothèse totale de genou" },
  "suggestedPrimaryFirm": { "id": 4, "name": "Zimmer Biomet" },
  "offerings": [
    {
      "offeringId": 7,
      "firm": { "id": 4, "name": "Zimmer Biomet" },
      "label": null,
      "suggestedMaterials": [
        { "id": 45, "firm": { "id": 4, "name": "Zimmer Biomet" }, "label": "Anchor suture 5.5mm", "referenceCode": "AR-1234", "unit": "pièce", "isImplant": false, "active": true }
      ]
    }
  ]
}
```

- `suggestedPrimaryFirm` : non nul **seulement** s'il existe exactement une prestation
  active pour ce type (aucune ambiguïté à résoudre) — sinon `null`, et `offerings`
  liste toutes les prestations actives pour que l'instrumentiste choisisse.
- `offerings` : toutes les prestations actives pour ce type, chacune avec ses propres
  matériels suggérés (jamais fusionnées entre firmes).

### Présence du délégué « non renseignée » — correction manager (D-172)

`POST /api/missions/{id}/interventions` et `PATCH /api/missions/{id}/interventions/{interventionId}`
acceptent `"representativePresenceUnknown": true` : la présence du délégué de la firme
principale est historiquement inconnue. Réservé à `MissionVoter::RECORD_UNKNOWN_REPRESENTATIVE_PRESENCE`
(manager/admin pouvant corriger l'encodage, sinon `403`). La réponse est enregistrée `null`
(jamais `false`) ; la règle « réponse requise » (422) n'est pas appliquée à cette écriture.
Ses conséquences restent celles du backend : tant que la prestation exige la réponse,
l'encodage n'est pas validable (`422 ENCODING_INCOMPLETE`, `missing[].code =
INTERVENTION_REPRESENTATIVE_PRESENCE`) et un calcul serait en anomalie. Le journal
(H5b) trace l'ancienne et la nouvelle valeur, l'auteur et la date.

---

## 9. Material Lines

### `POST /api/missions/{missionId}/material-lines`

**AuthZ :** `MissionVoter::EDIT_ENCODING` (instrumentiste assigné)

Ajouter une ligne matériel à une intervention.

**Body JSON :**

```json
{
  "missionInterventionId": 12,
  "itemId": 45,
  "quantity": "3",
  "comment": "Commentaire optionnel"
}
```

| Champ | Requis | Description |
|---|---|---|
| `missionInterventionId` | ✓ | ID de l'intervention de la mission |
| `itemId` | ✓ | ID du `MaterialItem` dans le catalogue |
| `quantity` | ✓ | Quantité (string décimale : `"1"`, `"0.5"`, `"2,5"`) |
| `comment` | — | Commentaire libre |

**Effets backend :**
- Vérifie que l'intervention appartient bien à la mission
- Normalise la quantité en `DECIMAL(10,2)` (ex: `"3"` → `"3.00"`)
- Set `createdBy = currentUser`

**Réponse — 201 :**

```json
{
  "id": 88,
  "missionInterventionId": 12,
  "item": {
    "id": 45,
    "firm": { "id": 1, "name": "Arthrex" },
    "label": "Anchor suture 5.5mm",
    "referenceCode": "AR-1234",
    "unit": "pièce",
    "isImplant": false
  },
  "quantity": "3.00",
  "comment": "Commentaire optionnel"
}
```

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé / encoding guard |
| `404` | Mission, intervention ou item introuvable |

---

### `PATCH /api/missions/{missionId}/material-lines/{lineId}`

**AuthZ :** `MissionVoter::EDIT_ENCODING`

Mise à jour partielle d'une ligne matériel.

**Body JSON :**

```json
{
  "quantity": "2",
  "comment": "Nouveau commentaire"
}
```

Tous les champs sont optionnels. `missionInterventionId` peut aussi être modifié.

**Réponse — 200 :** MaterialLine mise à jour (même format que POST, **D-154 :** avec sa
nouvelle `version`)

**D-154 — concurrence :** envoyer la version lue (`version`, servie par `GET .../encoding`)
en `If-Match: "N"`. Version différente → `409 ENCODING_CONCURRENT_MODIFICATION` (rien
n'est écrit, relire l'encodage) ; `If-Match` absent → `428 ENCODING_VERSION_REQUIRED` pour
le chirurgien de la mission (facultatif pour l'instrumentiste et le manager, compatibilité).

---

### `DELETE /api/missions/{missionId}/material-lines/{lineId}`

**AuthZ :** `MissionVoter::EDIT_ENCODING`

Supprimer une ligne matériel. **D-154 :** même `If-Match` / `409` / `428` que le `PATCH`.

**D-192 :** mêmes contrôles financiers et mêmes codes `409` que la suppression d'une intervention.

**Réponse — 204 :** Pas de corps

**Erreurs :** `404` si la ligne n'appartient pas à la mission

---

**Contraintes supplémentaires (toutes opérations material-lines) :**

- Interdit si `mission.status = REJECTED`
- Interdit si `mission.type = CONSULTATION`
- Interdit si `encodingLockedAt` ou `invoiceGeneratedAt` non null

---

## 10. Verrouillage encodage

- `submittedAt` indique que l'instrumentiste s'est déclaré "fini" — **ne verrouille PAS l'encodage**
- `encodingLockedAt` est renseigné uniquement par `POST .../encoding/validate` (Lot 7,
  D-070, §32) — c'est `VALIDATED` qui verrouille, jamais `SUBMITTED`. Seul
  `POST .../encoding/reopen` le remet à `null`.

**Encodage modifiable tant que :**
- `encodingLockedAt IS NULL`
- `invoiceGeneratedAt IS NULL`
- `mission.status ≠ REJECTED`

**Une mission `CLOSED` ne peut plus jamais être rouverte** — `POST .../encoding/reopen`
le rejette explicitement (§32), quel que soit l'état de `encodingLockedAt`.

---

## 11. MissionClaim

_(Inchangé)_

> Non applicable aux missions `DECLARED`.

---

## 12. `allowedActions[]` — Contrat frontend

Calculé dynamiquement. **Le frontend ne déduit jamais les droits.**

**Si `status = DECLARED` :**

| Rôle | Actions autorisées |
|---|---|
| Instrumentiste (owner) | `view`, `encoding`, `submit`, `edit_hours` |
| Manager / Admin | `approve`, `reject`, `edit` |
| Surgeon | `view` |

**Cycle de vie de l'encodage (Lot 7, D-070 — voir §32) :** `ASSIGNED`/`IN_PROGRESS`
ajoutent `start_encoding` (instrumentiste, optionnel) + `edit_encoding` + `submit` ;
`ENCODING_IN_PROGRESS` ajoute `edit_encoding` + `submit` (pas `start_encoding`, déjà
fait) ; `SUBMITTED` ajoute `validate` + `reject` (manager) ; `VALIDATED` ajoute
`reopen` (manager) uniquement — plus aucune action d'édition, l'encodage est verrouillé.

**Relances (manager/admin) :** `remind` (D-120, relance d'encodage) et `remind_hours`
(D-136, rappel des heures réelles manquantes) sont deux actions distinctes qui peuvent
coexister. `remind_hours` n'est présent que si `MissionHoursReminderPolicy` le juge
pertinent : instrumentiste affecté, mission terminée (`endAt <= now`), aucune heure réelle
(source `PLANNED`), statut `ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS|DECLARED`, encodage ni
verrouillé ni facturé — même condition que `MissionVoter::HOURS_REMIND`.
**D-166 :** aucune relance sans instrumentiste affectée — `remind` et `remind_hours` ne sont
jamais servis pour une mission non pourvue, désaffectée ou réalisée sans instrumentiste (D-155),
et réapparaissent dès qu'une instrumentiste est affectée. Règle unique :
`EncodingReminderPolicy` (Voter, `allowedActions`, relances automatiques, rappel des heures).

**Corrections directes du manager (D-153) :** `edit_encoding` (interventions, matériel) et
`edit_hours` (heures réelles) sont proposés au manager / admin en `DECLARED`, `ASSIGNED`,
`IN_PROGRESS`, `ENCODING_IN_PROGRESS` et `SUBMITTED`, encodage ni verrouillé ni facturé et sans
calcul financier `LOCKED` ; `edit_hours` exige en plus une instrumentiste affectée. Jamais en
`VALIDATED` (rouvrir d'abord), `CLOSED`, `OPEN`, `DRAFT`, `CANCELLED`, `REJECTED`. Même règle
exactement que `MissionVoter::EDIT_ENCODING` et `MissionExecutionVoter::UPDATE` : un appel
direct hors de ces cas répond `403`.

---

## 13. Erreurs standard

| Code HTTP | Description |
|---|---|
| `400` | Violation règle métier / payload invalide |
| `403` | Action interdite |
| `404` | Ressource inexistante |
| `409` | Conflit métier |
| `422` | Validation métier / validation de formulaire |

**Cas supplémentaires :**
- `400` si transition invalide (ex : approve mission non `DECLARED`)
- `403` si tentative de publish mission `DECLARED`
- `403` si tentative de claim mission `DECLARED`

**Format d'erreur API normalisé :**

```json
{
  "error": {
    "status": 422,
    "code": "VALIDATION_FAILED",
    "message": "Validation failed",
    "violations": [
      {
        "field": "email",
        "message": "This value is not a valid email address."
      }
    ]
  }
}
```

**Codes `error.code` possibles :**

| Code | Description |
|---|---|
| `BAD_REQUEST` | Requête invalide |
| `UNAUTHORIZED` | Non authentifié |
| `FORBIDDEN` | Accès refusé |
| `NOT_FOUND` | Ressource introuvable |
| `CONFLICT` | Conflit |
| `VALIDATION_FAILED` | Échec de validation |
| `HTTP_ERROR` | Erreur HTTP générique |
| `INTERNAL_ERROR` | Erreur interne serveur |

---

## 14. Audit obligatoire

**Événements supplémentaires :**

| Événement | Déclencheur |
|---|---|
| `MISSION_DECLARED` | Déclaration d'une mission imprévue |
| `MISSION_DECLARED_APPROVED` | Approbation par le manager |
| `MISSION_DECLARED_REJECTED` | Rejet par le manager |

---

## 15. Instrumentistes — Gestion manager (V1)

**Périmètre V1 retenu :**

- Ressource instrumentiste portée par `User`
- `employmentType` global au user
- `hourlyRate` et `consultationFee` globaux au user
- `profilePicturePath` : chemin relatif de la photo de profil, défini lors de la complétion du compte
- Affiliations portées par `SiteMembership`
- Invitation stockée dans `User`
- Statut manager mappé sur `User.active` :
  - `active = true` → **Active**
  - `active = false` → **Suspended**
- Aucun droit métier déduit côté frontend
- Aucune donnée patient

**Endpoints V1 implémentés :**

```
GET    /api/instrumentists
GET    /api/instrumentists/{id}
POST   /api/instrumentists
GET    /api/invitations/{token}
POST   /api/invitations/complete
PATCH  /api/instrumentists/{id}/rates
POST   /api/instrumentists/{id}/suspend
POST   /api/instrumentists/{id}/activate
POST   /api/instrumentists/{id}/site-memberships
DELETE /api/instrumentists/{id}/site-memberships/{membershipId}
GET    /api/instrumentists/{id}/planning?from=...&to=...
```

**Sécurité :**

- Endpoints instrumentistes manager : `AuthZ` via `ROLE_MANAGER` ou `ROLE_ADMIN` — `InstrumentistVoter`
- Capacités couvertes : `INSTRUMENTIST_LIST`, `INSTRUMENTIST_CREATE`, `INSTRUMENTIST_UPDATE_RATES`, `INSTRUMENTIST_ADD_SITE_MEMBERSHIP`, `INSTRUMENTIST_DELETE_SITE_MEMBERSHIP`, `INSTRUMENTIST_SUSPEND`, `INSTRUMENTIST_ACTIVATE`
- Endpoints invitation : **publics** — aucun `denyAccessUnlessGranted()` dans `InvitationController`

---

## 16. Instrumentistes — Endpoints manager

### 16.1 `GET /api/instrumentists`

**AuthZ :** `MANAGER` / `ADMIN`

Alimente la liste _Ressources > Instrumentistes_.

**Query params :**

| Param | Type | Description |
|---|---|---|
| `search` | string (optionnel) | Filtrage textuel — ignoré si vide après trim |
| `active` | boolean (optionnel) | `true`, `false`, `1`, `0` — défaut : `true` si absent |
| `siteId` | integer (optionnel) | Filtre par site — aucun filtre si absent |

**Réponse — 200 :**

```json
{
  "items": [
    {
      "id": 12,
      "email": "ole@example.com",
      "firstname": "Ole",
      "lastname": "Salve",
      "active": true,
      "employmentType": null,
      "defaultCurrency": "EUR",
      "displayName": "Ole Salve",
      "specialties": ["GENOU", "EPAULE"],
      "profilePicturePath": "/uploads/profile-pictures/user-12-abc123.jpg",
      "hasCurrentHourlyRate": true
    }
  ],
  "total": 1
}
```

**Notes frontend :**
- Pas de pagination
- Pas de filtre `employmentType`
- Pas d'affiliations détaillées ni de montant de tarif dans la réponse
- `displayName` : `firstname + lastname` si disponible, sinon `email`
- `specialties` : tableau de codes spécialité (voir module planning pour les valeurs possibles)
- `profilePicturePath` : chemin relatif au web root du backend (ou `null`), même convention que `GET /api/instrumentists/{id}` — construire l'URL complète avec `VITE_API_BASE_URL + profilePicturePath`
- `hasCurrentHourlyRate` (diagnostic tarifs instrumentistes, 2026-08-05) : `true` si une `InstrumentistRate` de type `HOURLY_RATE` couvre la date du jour (`InstrumentistRateResolver`, même règle que `FinancialCalculationService` — jamais de fallback vers `User.hourlyRate` legacy). Sert uniquement au badge « Tarif configuré »/« Tarif manquant » de la liste manager — jamais recalculé côté frontend.

**Erreurs possibles :**

| Code | Description |
|---|---|
| `400` | `active` invalide / `siteId` invalide |

```json
{
  "error": {
    "status": 400,
    "code": "BAD_REQUEST",
    "message": "Query parameter \"siteId\" must be a positive integer.",
    "violations": []
  }
}
```

---

### 16.2 `GET /api/instrumentists/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

Alimente le drawer instrumentiste.

**Réponse — 200 :**

```json
{
  "id": 12,
  "email": "ole@example.com",
  "firstname": "Ole",
  "lastname": "Salve",
  "displayName": "Ole Salve",
  "active": true,
  "employmentType": null,
  "defaultCurrency": "EUR",
  "hourlyRate": "350",
  "consultationFee": "120",
  "profilePicturePath": "/uploads/profile-pictures/user-12-abc123.jpg",
  "siteMemberships": [
    {
      "id": 44,
      "site": { "id": 3, "name": "Delta" },
      "siteRole": "INSTRUMENTIST"
    }
  ]
}
```

**Notes frontend :**
- `hourlyRate` et `consultationFee` sont des chaînes décimales ou `null`
- `profilePicturePath` est un chemin relatif au web root du backend — construire l'URL complète avec `VITE_API_BASE_URL + profilePicturePath`
- `siteMemberships` liste toutes les affiliations de l'instrumentiste
- L'instrumentiste doit porter le rôle `ROLE_INSTRUMENTIST`, sinon traité comme introuvable

**Erreurs possibles :**

```json
{
  "error": {
    "status": 404,
    "code": "NOT_FOUND",
    "message": "Instrumentist not found",
    "violations": []
  }
}
```

---

### 16.3 `POST /api/instrumentists`

**AuthZ :** `MANAGER` / `ADMIN`

Création rapide d'un instrumentiste depuis le manager.

**Body JSON :**

```json
{
  "email": "ole@example.com",
  "firstname": "Ole",
  "lastname": "Salve",
  "phone": "+32470000000",
  "siteIds": [1, 2]
}
```

**Champs acceptés :**

| Champ | Type | Contrainte |
|---|---|---|
| `email` | string | Obligatoire |
| `firstname` | string | Nullable |
| `lastname` | string | Nullable |
| `phone` | string | Nullable (non persisté à la création) |
| `siteIds` | integer[] | Obligatoire, min. 1 élément |

**Validations :**
- `email` : `NotBlank`, `Email`
- `siteIds` : `NotNull`, `Count(min: 1)`, chaque élément `NotNull` et `Positive`

**Effets backend :**
- Création d'un `User` (`roles = ['ROLE_INSTRUMENTIST']`, `active = true`, `password = null`)
- Génération d'un `invitationToken` et `invitationExpiresAt = now + 48h`
- Création d'une `SiteMembership` par site
- Envoi (ou mise en queue) de l'email d'invitation — la création est conservée même si l'envoi échoue

**Réponse succès — 201 :**

```json
{
  "instrumentist": {
    "id": 12,
    "email": "ole@example.com",
    "firstname": "Ole",
    "lastname": "Salve",
    "displayName": "Ole Salve",
    "active": true,
    "employmentType": null,
    "defaultCurrency": "EUR",
    "siteIds": [1, 2],
    "invitationExpiresAt": "2026-03-16T10:00:00+00:00"
  },
  "warnings": []
}
```

**Réponse avec warning email — 201 :**

```json
{
  "instrumentist": { "...": "..." },
  "warnings": [
    {
      "code": "INVITATION_EMAIL_NOT_SENT",
      "message": "Instrumentist created successfully but the invitation email could not be queued."
    }
  ]
}
```

**Notes frontend :**
- `employmentType` non alimenté à la création
- `phone` accepté dans le DTO, mais non écrit sur le `User`
- Pas de `profilePicture`, `companyName` ou `vatNumber` à la création manager

**Erreurs possibles :**

| Code | Description |
|---|---|
| `400` | JSON invalide / email vide / payload mal formé |
| `404` | `siteId` inconnu |
| `409` | Email déjà utilisé |
| `422` | Validation DTO |

---

### 16.4 `PATCH /api/instrumentists/{id}/rates`

**AuthZ :** `MANAGER` / `ADMIN`

Mise à jour partielle des tarifs globaux d'un instrumentiste.

**Body JSON :**

```json
{
  "hourlyRate": 350,
  "consultationFee": 120
}
```

> Les deux champs sont optionnels, mais **au moins un doit être présent**.

**Validations :**
- Type numérique, valeur `>= 0`
- Au moins un de `hourlyRate` ou `consultationFee` requis

**Réponse succès — 200 :**

```json
{
  "id": 12,
  "hourlyRate": "350",
  "consultationFee": "120"
}
```

**Notes frontend :**
- Les tarifs sont persistés comme chaînes décimales
- Si un seul champ est envoyé, l'autre reste inchangé
- Compatible autosave

**Erreurs possibles :**

| Code | Description |
|---|---|
| `400` | JSON invalide |
| `404` | Instrumentiste introuvable |
| `422` | Aucune valeur / type non numérique / valeur négative |

---

### 16.5 `POST /api/instrumentists/{id}/suspend`

**AuthZ :** `MANAGER` / `ADMIN`

Suspendre un instrumentiste. Endpoint **idempotent**.

- `active = true` → passe à `false`
- `active = false` → aucun changement

**Réponse succès — 200 :**

```json
{ "id": 12, "active": false }
```

**Erreurs :** `404` si instrumentiste introuvable.

---

### 16.6 `POST /api/instrumentists/{id}/activate`

**AuthZ :** `MANAGER` / `ADMIN`

Réactiver un instrumentiste. Endpoint **idempotent**.

- `active = false` → passe à `true`
- `active = true` → aucun changement

**Réponse succès — 200 :**

```json
{ "id": 12, "active": true }
```

**Erreurs :** `404` si instrumentiste introuvable.

---

### 16.7 `POST /api/instrumentists/{id}/site-memberships`

**AuthZ :** `MANAGER` / `ADMIN`

Ajouter une affiliation site à un instrumentiste.

**Body JSON :**

```json
{ "siteId": 3 }
```

**Validations :** `siteId` — `NotNull`, `Positive`

**Effets backend :**
- Chargement du site
- Refus si le couple (site, user) existe déjà
- Création d'une `SiteMembership` avec `siteRole = "INSTRUMENTIST"`

**Réponse succès — 201 :**

```json
{
  "id": 44,
  "site": { "id": 3, "name": "Delta" },
  "siteRole": "INSTRUMENTIST"
}
```

**Notes frontend :**
- Pas d'édition d'affiliation en V1
- `siteRole` fixé côté backend

**Erreurs possibles :**

| Code | Description |
|---|---|
| `400` | JSON invalide |
| `404` | Instrumentiste introuvable / site introuvable |
| `409` | Affiliation déjà existante |
| `422` | `siteId` absent ou invalide |

---

### 16.8 `DELETE /api/instrumentists/{id}/site-memberships/{membershipId}`

**AuthZ :** `MANAGER` / `ADMIN`

Supprimer une affiliation site d'un instrumentiste.

**Règles backend :**
- La membership doit exister
- Elle doit appartenir à l'instrumentiste ciblé
- Sinon : `404`
- Refusé (`409`) si c'est la **dernière** affiliation de l'instrumentiste — un instrumentiste doit
  toujours garder au moins un site (D-049)

**Réponse succès — 200 :**

```json
{ "id": 44, "deleted": true }
```

**Erreurs possibles :** `404` — messages : `Instrumentist not found` / `Site membership not found` ;
`409` — `Impossible de retirer le dernier site : une personne doit garder au moins un site.`

---

### 16.9 `GET /api/instrumentists/{id}/planning?from=...&to=...`

**AuthZ :** `MANAGER` / `ADMIN`

Lecture du planning instrumentiste sur une fenêtre temporelle.

**Query params (obligatoires) :**

| Param | Format | Exemples valides |
|---|---|---|
| `from` | ISO 8601 strict avec fuseau | `2026-03-14T08:00:00Z`, `2026-03-14T08:00:00+01:00` |
| `to` | ISO 8601 strict avec fuseau | `2026-03-14T08:00:00.000000+01:00` |

**Règles backend :**
- `from` et `to` obligatoires, scalaires, format ISO 8601 strict
- `from < to`
- Filtre par intersection : `mission.startAt < to` ET `mission.endAt > from`

**Réponse succès — 200 :**

```json
[
  {
    "id": 19,
    "title": "Samy Ftaita",
    "start": "2026-03-14T08:00:00+01:00",
    "end": "2026-03-14T12:00:00+01:00",
    "allDay": false,
    "surgeon": {
      "id": 7,
      "firstname": "Samy",
      "lastname": "Ftaita",
      "displayName": "Samy Ftaita"
    },
    "site": { "id": 2, "name": "Delta" }
  }
]
```

**Notes frontend :**
- Endpoint lecture seule — aucune mutation métier
- `title` / `surgeon.displayName` : nom du chirurgien → email → `Mission #{id}`
- `allDay` vaut toujours `false`

**Erreurs possibles :**

| Code | Description |
|---|---|
| `404` | Instrumentiste introuvable |
| `422` | `from` manquant / `to` manquant / format invalide / `from >= to` |

Messages backend : `Query parameter "from" is required` / `Invalid from datetime format (ISO 8601 expected)` / `from must be strictly before to`

---

## 17. Invitations instrumentistes — Activation / Complétion du compte

**Flux V1 :**

1. Le manager crée le compte
2. L'instrumentiste reçoit un email
3. L'instrumentiste ouvre le lien frontend
4. L'instrumentiste complète son profil et définit son mot de passe
5. Le token est invalidé après activation

**Champs `User` visibles dans ce flux :** `invitationToken`, `invitationExpiresAt`, `phone`, `companyName`, `vatNumber`, `profilePicturePath`

**Lien d'invitation généré :**

```
{FRONTEND_URL}/complete-account?token=XXXX
```

---

### 17.1 `GET /api/invitations/{token}`

**AuthZ :** Public

Vérifie l'état d'un token d'invitation avant affichage du formulaire frontend.

**Règles backend :**
- Token doit être un hexadécimal de 64 caractères
- Format invalide → `invalid`
- Utilisateur inexistant → `invalid`
- Password déjà défini → `used`
- `invitationExpiresAt` absent ou expiré → `expired`

**Réponse — token valide — 200 :**

```json
{
  "status": "valid",
  "valid": true,
  "invitation": {
    "email": "ole@example.com",
    "firstname": "Ole",
    "lastname": "Salve",
    "displayName": "Ole Salve",
    "expiresAt": "2026-03-16T10:00:00+00:00"
  }
}
```

**Autres réponses — 200 :**

```json
{ "status": "invalid",  "valid": false }
{ "status": "used",     "valid": false }
{ "status": "expired",  "valid": false }
```

**Notes frontend :**
- Pas de `404` sur token invalide — piloter l'UX avec `status` / `valid`
- Le token en URL est masqué dans les logs d'erreur API

---

### 17.2 `POST /api/invitations/complete`

**AuthZ :** Public

Finalise l'activation du compte invité.

**Content-Type supportés :** `application/json` | `multipart/form-data`

**Body JSON :**

```json
{
  "token": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
  "firstname": "Ole",
  "lastname": "Salve",
  "phone": "+32470000000",
  "companyName": "Ole SRL",
  "vatNumber": "BE0123456789",
  "password": "StrongPass123",
  "confirmPassword": "StrongPass123"
}
```

**Champs multipart/form-data :** `token`, `firstname`, `lastname`, `phone`, `companyName` _(optionnel)_, `vatNumber` _(optionnel)_, `password`, `confirmPassword`, `profilePicture` _(optionnel)_

**Validations DTO :**

| Champ | Règle |
|---|---|
| `token` | `NotBlank` |
| `firstname` | `NotBlank` |
| `lastname` | `NotBlank` |
| `phone` | `NotBlank` |
| `password` | `NotBlank`, `Length(min: 8)` |
| `confirmPassword` | `NotBlank`, égal à `password` |

**Validation fichier `profilePicture` :**
- Type image, taille max 5 Mo
- MIME acceptés : `image/jpeg`, `image/png`, `image/webp`

**Effets backend :**
- Recherche par `invitationToken` — refus si introuvable / expiré / déjà utilisé
- Hash du mot de passe
- Mise à jour : `firstname`, `lastname`, `phone`, `companyName`, `vatNumber`, `password`
- Nullification : `invitationToken`, `invitationExpiresAt`
- Remplacement de la photo si `profilePicture` fourni

**Réponse succès — 200 :**

```json
{ "status": "account_completed" }
```

**Erreurs possibles :**

| Code | Description |
|---|---|
| `400` | JSON invalide / upload `profilePicture` invalide |
| `404` | Invitation introuvable |
| `409` | Invitation expirée / déjà utilisée |
| `422` | Validation formulaire / fichier image invalide / mots de passe différents |

**Notes frontend :**
- `companyName` et `vatNumber` acceptés uniquement dans ce flux
- `profilePicture` n'existe pas dans la création manager
- Sur `409` + message `Invitation already used` → rediriger vers login

---

## 18. Distinction future — Auto-inscription instrumentiste

> Hors périmètre V1 actuel.

Si l'instrumentiste se crée lui-même un compte, un flux séparé devra exiger une **validation email préalable**. Ce flux n'impacte pas la V1 manager décrite ci-dessus.

---

## 19. Catalogue matériel — Gestion manager

**Principe :** 1 MaterialItem = 1 Firm. Un matériel appartient toujours à une seule firme.

**Modèle MaterialItem :**

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant |
| `firm` | object | `{ id, name }` |
| `label` | string | Nom du matériel |
| `referenceCode` | string | Référence fabricant (peut être vide) |
| `unit` | string | Unité (ex: `pièce`, `boîte`) |
| `isImplant` | bool | `true` = implantable |

---

### 19.1 `GET /api/material-items`

**AuthZ :** Tous rôles authentifiés

**Query params :**

| Param | Type | Description |
|---|---|---|
| `search` | string | Recherche sur `label` et `referenceCode` |
| `firmId` | int | Filtre par firme |
| `implantOnly` | bool | Filtre implants uniquement |
| `active` | bool | Défaut : tous |
| `page` | int | Défaut : 1 |
| `limit` | int | Défaut : 50 |

**Réponse — 200 :**

```json
{
  "items": [
    {
      "id": 1,
      "firm": { "id": 1, "name": "Arthrex" },
      "label": "FiberTape",
      "referenceCode": "AR-7234",
      "unit": "pièce",
      "isImplant": true,
      "billingStatus": "BILLABLE",
      "currentPrice": "125.00",
      "currentCurrency": "EUR"
    }
  ],
  "total": 42,
  "page": 1,
  "limit": 50
}
```

**`currentPrice`/`currentCurrency`** (Point 10, audit tarification) — tarif `MATERIAL_FEE`
actif résolu côté serveur (`PricingRuleResolver::resolveMaterialFee()`), `null` si aucun
tarif actif. **Présents uniquement pour `ROLE_MANAGER`/`ROLE_ADMIN`** (`BillingVoter::MANAGE`)
— absents (jamais juste `null`) pour tout autre rôle, cet endpoint restant par ailleurs
volontairement non gardé par ce voter (consommé aussi par l'instrumentiste pour
l'encodage, via `MaterialItemMapper::toSlim()`, qui lui n'expose jamais de tarif).

---

### 19.1b `GET /api/material-items/billing-regularisation` (D-142)

Manager / admin (`BillingVoter::MANAGE`, 403 sinon). **Lecture seule** : aucune écriture, aucun
audit, aucun calcul. Alimente Catalogue > Prestations > « Matériel à régulariser ».

Les missions bloquées sont décidées par le moteur lui-même : `FinancialCalculationService::evaluate()`
est rejoué pour chaque mission `VALIDATED` **sans calcul actif** (CALCULATED / APPROVED / LOCKED)
qui utilise du matériel. Une mission dont le calcul est actif n'est jamais réévaluée : modifier le
catalogue ne la touche pas ; elle est **comptée** dans `usage` (`calculatedMissionCount`, lignes,
dates) mais **pas listée** dans `missions[]`, qui ne contient que les missions en attente
(`calculationState` vaut donc toujours `"PENDING"`).

```json
{
  "summary": { "itemCount": 45, "toConfigureCount": 40, "undecidedCount": 40, "rateMissingCount": 0,
               "billableCount": 5, "notBillableCount": 0, "blockedMissionCount": 31, "pendingMissionCount": 40 },
  "items": [{
    "id": 34, "label": "SwiveLock C Anchor", "referenceCode": "SwiveLock", "unit": "pièce", "isImplant": true, "active": true,
    "firm": { "id": 5, "name": "Arthrex" },
    "billingStatus": "UNSPECIFIED", "status": "UNDECIDED", "statusLabel": "Non décidé", "toConfigure": true,
    "currentRate": null, "pricingConflict": false, "rules": [],
    "usage": { "lineCount": 26, "missionCount": 13, "calculatedMissionCount": 0, "firstDate": "2026-09-08", "lastDate": "2026-10-09",
               "blockedMissionCount": 13, "onlyBlockerMissionCount": 1 },
    "missions": [{ "id": 471, "date": "2026-09-23", "site": "…", "surgeon": "…", "lineCount": 2,
                   "calculationState": "PENDING", "blockedByThisItem": true, "otherBlockingAnomalyCount": 0 }]
  }]
}
```

- `status` : `UNDECIDED` (« Non décidé » : `UNSPECIFIED` et aucun tarif — jamais assimilé à « non
  facturable »), `BILLABLE_RATE_MISSING` (« Tarif manquant » : facturable/tarifé mais aucun tarif ne
  couvre une mission en attente, ou aucun tarif aujourd'hui), `BILLABLE`, `NOT_BILLABLE`.
  `toConfigure` = `UNDECIDED` ou `BILLABLE_RATE_MISSING`.
- `rules` : tous les tarifs `MATERIAL_FEE` de l'article (actifs ou non), même forme que
  `targetRules` (D-141). `currentRate` : tarif applicable aujourd'hui (`null` si aucun ou conflit).
- `usage.lineCount` (lignes de matériel) ≠ `usage.missionCount` (missions) : une mission peut porter
  plusieurs lignes du même article. `blockedMissionCount` : missions où le moteur produit une anomalie
  de tarif sur une ligne de cet article ; `onlyBlockerMissionCount` : parmi elles, celles sans aucune
  autre anomalie (`otherBlockingAnomalyCount = 0`).
- `missions[].otherBlockingAnomalyCount` : anomalies du moteur qui ne viennent pas de cet article ;
  > 0 = corriger l'article ne suffit pas à rendre la mission calculable. Elles incluent toutes les
  causes du moteur, dont `MISSING_ACTUAL_HOURS` (D-143 : aucune heure réelle déclarée — le seul
  planifié n'est jamais rémunéré) : une mission sans heures réelles n'est donc jamais « seule cause
  : ce matériel » ni « Plus bloquée — à calculer », même une fois son matériel corrigé.
- Tri : à configurer d'abord, puis missions bloquées, puis lignes.
- Coût : les requêtes propres à la vue sont en nombre **constant** (lignes des missions en attente
  + exécution + site + chirurgien en une requête ; l'historique déjà calculé en une requête
  d'agrégats, jamais hydraté ; tous les tarifs `MATERIAL_FEE` en une requête, résolus par
  `PricingRuleResolver::resolveMaterialFeeAmong()` — la même sélection que `resolveMaterialFee()`).
  Les lectures de configuration faites par `evaluate()` (tarifs, offres firme × prestation, tarifs
  instrumentiste) sont mémorisées **pendant cet appel seulement** (`ReadScopeCache::within()`) : une
  requête par clé distincte au lieu d'une par ligne ; hors de cette portée, rien n'est jamais
  mémorisé (calculs, écritures et worker inchangés). Mesures (base jetable, `php -S` local) :
  jeu proche de la production (45 articles, 32 missions en attente) ≈ 220 requêtes, ~0,3 s ;
  500 articles / 80 en attente / 3 200 missions calculées ≈ 550 requêtes, ~0,7 s, ~16 Mo.

Les décisions se prennent avec les endpoints existants : `POST /api/firms/{id}/pricing-rules`
(facturable — l'article passe `BILLABLE`, D-092), `PATCH /api/material-items/{id}`
`{billingStatus: "NOT_BILLABLE" | "UNSPECIFIED"}` (non facturable / retour à « non décidé »).
Aucune ne recalcule quoi que ce soit.

### 19.2 `GET /api/material-items/quick-search?q=fiber&firmId=4`

**AuthZ :** Tous rôles authentifiés

Autocomplete ultra-rapide (mobile-first, max 20 résultats). **Point d'entrée unique**
de recherche matériel (Lot 6) — la logique de filtrage vit dans
`MaterialCatalogService::quickSearch()`, jamais dupliquée. `firmId` (optionnel) scope
la recherche à une firme déjà connue (ex : firme principale de l'intervention en cours
d'encodage) plutôt que de filtrer côté client.

**Réponse — 200 :**

```json
{
  "items": [
    { "id": 1, "firm": { "id": 1, "name": "Arthrex" }, "label": "FiberTape", "referenceCode": "AR-7234", "unit": "pièce", "isImplant": true, "active": true }
  ]
}
```

---

### 19.3 `POST /api/material-items`

**AuthZ :** `MANAGER` / `ADMIN`

Créer un matériel dans le catalogue.

**Body JSON :**

```json
{
  "firmId": 1,
  "label": "FiberTape",
  "unit": "pièce",
  "referenceCode": "AR-7234",
  "isImplant": true
}
```

| Champ | Requis | Description |
|---|---|---|
| `firmId` | ✓ | ID de la firme |
| `label` | ✓ | Nom du matériel |
| `unit` | ✓ | Unité |
| `referenceCode` | — | Référence fabricant |
| `isImplant` | — | Défaut `false` |

**Réponse — 201 :** MaterialItem complet (même format que GET)

**Erreurs :**

| Code | Description |
|---|---|
| `404` | Firm introuvable |
| `422` | `firmId`, `label` ou `unit` manquant |

---

### 19.4 `PATCH /api/material-items/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

Mise à jour partielle — tous les champs sont optionnels.

**Body JSON :**

```json
{
  "label": "FiberTape v2",
  "referenceCode": "AR-7235",
  "isImplant": false
}
```

**Réponse — 200 :** MaterialItem mis à jour

**Erreurs :** `404` si introuvable, `422` si `label`/`unit` vide

---

## 20. Demandes matériel — Gestion manager

Les `MaterialItemRequest` sont créées par les instrumentistes lors de l'encodage quand un matériel est absent du catalogue.

**Modèle MaterialItemRequest :**

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant |
| `status` | string | `PENDING` / `RESOLVED` / `IGNORED` |
| `label` | string | Nom demandé |
| `referenceCode` | string\|null | Référence demandée |
| `comment` | string\|null | Commentaire libre |
| `createdAt` | ISO 8601 | Date de création |
| `mission` | object | `{ id, site }` |
| `requestedBy` | object | `{ id, displayName }` |
| `materialItem` | object\|null | Matériel associé après résolution |

**Transitions de statut :**

```
PENDING → RESOLVED  (via resolve)
PENDING → IGNORED   (via ignore)
```

---

### 20.1 `GET /api/material-item-requests`

**AuthZ :** `MANAGER` / `ADMIN`

**Query params :**

| Param | Valeurs | Description |
|---|---|---|
| `status` | `PENDING` \| `RESOLVED` \| `IGNORED` | Filtre (optionnel — tous si absent) |

**Réponse — 200 :**

```json
{
  "items": [
    {
      "id": 14,
      "status": "PENDING",
      "label": "FiberTape",
      "referenceCode": "AR-7234",
      "comment": "Utilisé lors de la ligamentoplastie",
      "createdAt": "2026-03-15T10:00:00+01:00",
      "mission": { "id": 42, "site": "Delta", "status": "SUBMITTED", "locked": false, "reopenAvailable": false },
      "proposedFirm": { "id": 3, "name": "Arthrex", "active": true },
      "proposedFirmName": null,
      "quantity": "2.00",
      "target": { "kind": "INTERVENTION", "id": 12, "label": "Ligamentoplastie LCA", "firm": { "id": 3, "name": "Arthrex" } },
      "requestedBy": { "id": 5, "displayName": "Ole Salve" },
      "materialItem": null,
      "ignoreReason": null,
      "ignoreComment": null,
      "decidedBy": null,
      "decidedAt": null
    }
  ],
  "total": 1
}
```

`ignoreReason`/`ignoreComment` (correctif Demandes Catalogue, D-113) ne sont renseignés
que pour une demande `IGNORED`. `decidedBy`/`decidedAt` sont posés à toute décision
(`IGNORED` depuis D-113, `RESOLVED` depuis D-146 bis).

**D-146 bis :** `proposedFirm` (firme du référentiel) **ou** `proposedFirmName` (nom libre
« Ma firme n'est pas dans la liste », jamais créé automatiquement) et `quantity` reflètent
la déclaration de l'instrumentiste — `null` pour une demande antérieure à D-146 bis.
`target` = intervention (ou demande d'intervention `DRAFT`) concernée avec sa firme.
`mission.locked` / `mission.reopenAvailable` : la résolution sera refusée (voir 20.2).

### 20.1 bis `GET /api/material-item-requests/{id}/duplicate-candidates` (D-146 bis)

**AuthZ :** `MANAGER` / `ADMIN`. Lecture seule, jamais bloquant : matériels actifs dont la
référence ou le nom ressemble à la demande, ceux de la firme proposée en premier (max 10).

**Réponse — 200 :** `{ "items": [{ "id", "label", "referenceCode", "firm": {id, name}, "billingStatus", "active" }] }`

---

### 20.2 `POST /api/material-item-requests/{id}/resolve`

**AuthZ :** `MANAGER` / `ADMIN`

**Précondition :** `status = PENDING`, mission non verrouillée.

**Body JSON (D-146 bis — une seule transaction, tout ou rien) :**

```json
{ "materialItemId": 45, "quantity": "2" }
```

ou, pour créer la référence :

```json
{
  "quantity": "2",
  "newItem": {
    "label": "Ultrabutton Adjustable",
    "unit": "pièce",
    "referenceCode": "AR-8920",
    "isImplant": false,
    "firmId": 3
  },
  "confirmPossibleDuplicate": false
}
```

| Champ | Description |
|---|---|
| `quantity` | Quantité validée (> 0, 2 décimales max). Défaut : celle de la demande ; **obligatoire** pour une demande antérieure qui n'en porte pas (jamais 1 inventé). |
| `materialItemId` | Associer un matériel existant : sa firme et ses tarifs sont repris tels quels, jamais modifiés. |
| `newItem` | Créer la référence (exclusif avec `materialItemId`) : `firmId` (firme existante) **ou** `newFirmName` (firme créée dans la même transaction). Statut de facturation `UNSPECIFIED`, aucun tarif (→ « Matériel à régulariser », D-142). |
| `confirmPossibleDuplicate` | Confirme la création malgré un doublon possible. |

**Effets backend (même transaction, verrou pessimiste sur la demande) :**
1. Crée éventuellement la firme puis le matériel.
2. Vérifie l'exclusivité matérielle (D-111) quand la cible est une intervention réelle.
3. Crée la `MaterialLine` sur la cible de la demande (intervention, ou draft encore ouvert) avec la quantité validée.
4. `status → RESOLVED`, `decidedBy`/`decidedAt`, `AuditEvent` `MATERIAL_ITEM_REQUEST_RESOLVED` (firme proposée/validée, quantités, créations).
5. La firme de l'intervention n'est jamais modifiée ; aucun calcul financier n'est lancé.

**Réponse — 200 :**

```json
{
  "request": { "id": 14, "status": "RESOLVED", "materialItem": { "...": "..." }, "...": "..." },
  "materialLine": { "id": 88, "quantity": "2.00" },
  "createdFirm": false,
  "createdItem": true
}
```

**Erreurs (`{error:{status, code, message, ...extra}}`) :**

| Code | Description |
|---|---|
| `404` | Demande introuvable |
| `409` `MATERIAL_ITEM_REQUEST_ALREADY_PROCESSED` | Demande déjà `RESOLVED`/`IGNORED` (verrou pessimiste, D-113) |
| `409` `MISSION_LOCKED_FOR_CATALOGUE_RESOLUTION` | Mission validée / clôturée / annulée / refusée, encodage verrouillé ou facturée. `extra` : `missionId`, `missionStatus`, `reopenAvailable` (réouverture existante possible — jamais automatique). |
| `409` `MATERIAL_ITEM_DUPLICATE` | Même firme + même référence existe déjà — `extra.existingMaterialItem` |
| `409` `MATERIAL_ITEM_POSSIBLE_DUPLICATE` | Même nom chez la même firme, ou même référence ailleurs — `extra.candidates` ; renvoyer avec `confirmPossibleDuplicate: true` |
| `409` `FIRM_ALREADY_EXISTS` | `newFirmName` existe déjà (insensible à la casse) — `extra.existingFirm` |
| `409` `INCOMPATIBLE_CHOICE_MATERIAL` | Matériel lié à une autre option du système choisi sur l'intervention |
| `422` `MATERIAL_ITEM_REQUIRED` | Ni `materialItemId` ni `newItem`, les deux, ou matériel introuvable |
| `422` `FIRM_REQUIRED` / `FIRM_AMBIGUOUS` | Firme du nouveau matériel manquante / `firmId` et `newFirmName` ensemble |
| `422` `QUANTITY_REQUIRED` | Quantité absente ou invalide |

**Effet async (D-093, D-146 bis) :** dispatche `CatalogueRequestProcessedMessage(accepted: true,
resolution: {name, reference, firm, quantity, existingItem})` — instantané de ce qui a été
DÉFINITIVEMENT enregistré. L'instrumentiste reçoit l'in-app, le push et un **e-mail
d'accusé** (« recherchez désormais « nom » dans SurgicalHub ») selon ses préférences
(activé par défaut, `WHEN_ENABLED`), avec nom, référence, firme retenus et quantité ajoutée
à la mission — jamais le libellé ou la firme initialement proposés comme valeur finale,
aucune donnée patient ni financière. Envoyé uniquement après le commit de la résolution ;
idempotent par demande (`catalogue_request:MATERIAL_ITEM:{id}`). Voir D-093/D-094/D-146 bis.

---

### 20.3 `POST /api/material-item-requests/{id}/ignore`

**AuthZ :** `MANAGER` / `ADMIN`

**Précondition :** `status = PENDING`

**Body JSON (D-113 — motif et explication toujours obligatoires) :**

```json
{
  "reason": "MATERIAL_ALREADY_EXISTS",
  "comment": "Matériel déjà existant sous la référence AR-1120."
}
```

`reason` ∈ `ALREADY_EXISTS` \| `MATERIAL_ALREADY_EXISTS` \| `DUPLICATE` \|
`INVALID_REQUEST` \| `OTHER` (`App\Enum\CatalogueRequestIgnoreReason`). `comment` est un
texte libre, toujours requis (jamais seulement pour `OTHER`) : le demandeur doit toujours
recevoir une réponse utile.

**Effets backend :** passe `status → IGNORED`, pose `ignoreReason`/`ignoreComment`/
`decidedBy`/`decidedAt`, écrit un `AuditEvent` `MATERIAL_ITEM_REQUEST_IGNORED`.

**Réponse — 200 :** MaterialItemRequest avec `status: "IGNORED"` et les 4 champs ci-dessus renseignés.

**Erreurs :**

| Code | Description |
|---|---|
| `404` | Demande introuvable |
| `409` | `MATERIAL_ITEM_REQUEST_ALREADY_PROCESSED` — déjà traitée (verrouillage pessimiste) |
| `422` | `reason` manquant/invalide, ou `comment` vide |

**Effet async (D-093/D-113) :** dispatche `CatalogueRequestProcessedMessage(accepted:
false, ignoreReason, explanation)` — le message transporte le code métier de l'enum,
jamais un libellé déjà traduit (voir `docs/decisions.md` D-113). Le demandeur reçoit un
email/push mentionnant le motif et l'explication.

---

## 21. Profil utilisateur connecté

### `GET /api/me`

**AuthZ :** Tout utilisateur authentifié

Retourne le profil de l'utilisateur connecté, adapté à son rôle.

**Réponse — 200 (instrumentiste) :**

```json
{
  "id": 12,
  "email": "ole@example.com",
  "firstname": "Ole",
  "lastname": "Salve",
  "phone": null,
  "profilePictureUrl": "http://localhost/uploads/profile-pictures/user-12.jpg",
  "role": "INSTRUMENTIST",
  "sites": [
    { "id": 2, "name": "Delta", "timezone": "Europe/Brussels" }
  ],
  "activeSiteId": null,
  "instrumentistProfile": {
    "id": 12,
    "email": "ole@example.com",
    "firstname": "Ole",
    "lastname": "Salve",
    "displayName": "Ole Salve",
    "active": true,
    "employmentType": null,
    "defaultCurrency": "EUR",
    "hourlyRate": "350",
    "consultationFee": "120",
    "profilePicturePath": "/uploads/profile-pictures/user-12.jpg",
    "siteMemberships": [
      {
        "id": 44,
        "site": { "id": 2, "name": "Delta" },
        "siteRole": "INSTRUMENTIST"
      }
    ]
  }
}
```

**Notes :**
- `profilePictureUrl` (racine) et `profilePicturePath` (dans `instrumentistProfile`) sont tous les deux l'URL complète (absolue) construite par le backend à partir de `User.profilePicturePath` — malgré le nom `...Path`, `instrumentistProfile.profilePicturePath` n'est **pas** un chemin relatif.
- Pour les rôles `MANAGER` / `ADMIN` / `SURGEON`, `instrumentistProfile` est `null`
- `phone` (racine, commun à tous les rôles) — exposition en lecture seule ajoutée au socle mobile partagé chirurgien (2026-08-05) ; le champ existait déjà sur `User` (renseigné à l'invitation, modifiable par un admin via `PATCH /api/admin/users/{id}`) mais n'était jamais lu par l'utilisateur lui-même avant ce lot. Aucun endpoint self-service de modification n'existe pour ce champ à ce stade.

### `POST /api/me/profile-picture`

**AuthZ :** Tout utilisateur authentifié — aucune autorisation supplémentaire : on ne modifie jamais que sa propre ressource, pas de Voter dédié.

**Requête :** `multipart/form-data`, champ `profilePicture` (fichier).

**Validation (source de vérité serveur) :**
- Types acceptés : `image/jpeg`, `image/png`, `image/webp`
- Taille max : 5 Mo
- Fichier manquant → `400`
- Type/taille invalide → `422`

**Comportement :**
- Stocke le fichier dans `/public/uploads/profile-pictures/` via `ProfilePictureStorage` (même service que `POST /api/invitations/complete`).
- Si l'utilisateur avait déjà une photo, l'ancien fichier est supprimé du disque après le déplacement du nouveau (remplacement atomique côté service).
- Persiste `User.profilePicturePath`.

**Réponse — 200 :** le même objet `MeResponse` que `GET /api/me` (voir ci-dessus), avec `profilePictureUrl` à jour.

**Erreurs :** `400` fichier manquant/invalide, `422` type/taille refusé, `401` non authentifié.

**Usage produit :** utilisé à la fois par l'écran "Mon profil" (changement direct) et par le modal de rappel post-onboarding (`ProfilePhotoPromptModal`) affiché aux utilisateurs actifs sans photo — voir D-060 dans `docs/decisions.md`.

---

## 22. Demandes matériel — Côté instrumentiste

### `POST /api/missions/{missionId}/material-item-requests`

**AuthZ :** `MissionVoter::EDIT_ENCODING` (instrumentiste assigné)

Déclarer un matériel absent du catalogue lors de l'encodage. La demande est transmise au manager.

**Body JSON :**

```json
{
  "missionInterventionId": 12,
  "label": "Anchor suture 5.5mm",
  "referenceCode": "REF-12345",
  "firmId": 4,
  "quantity": "2",
  "comment": "Utilisé lors de la ligamentoplastie LCA"
}
```

| Champ | Requis | Description |
|---|---|---|
| `missionInterventionId` / `interventionDraftId` | — | Intervention (ou demande d'intervention) concernée |
| `label` | ✓ | Nom du matériel demandé (non vide après normalisation — `422 LABEL_REQUIRED`) |
| `referenceCode` | — | Référence fabricant connue |
| `firmId` | ✓ (D-146 bis) | Firme fabricante du référentiel… |
| `proposedFirmName` | ✓ (D-146 bis) | …**ou** nom libre (« Ma firme n'est pas dans la liste », 150 car. max, jamais créé). Exactement l'un des deux : `422 FIRM_REQUIRED` / `FIRM_AMBIGUOUS`. |
| `quantity` | ✓ (D-146 bis) | Quantité utilisée, > 0, 2 décimales max (`422 QUANTITY_REQUIRED`) |
| `comment` | — | Informations complémentaires pour le manager |

**Effets backend :**
- Crée un `MaterialItemRequest` avec `status = PENDING`
- Set `createdBy = currentUser`
- La mission peut continuer sans bloquer l'encodage

**Effet async (D-094) :** dispatche `CatalogueRequestCreatedMessage` — notifie tous les
managers/admins actifs (in-app + push, jamais d'email) qu'une proposition attend leur
traitement.

**Réponse — 201 :**

```json
{ "id": 14 }
```

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé / encoding guard |
| `404` | Mission introuvable / intervention introuvable |
| `422` | `label` manquant |

**Notes frontend :**
- La demande n'est visible dans `GET /api/missions/{id}/encoding` que tant qu'elle est `PENDING`
- Une fois résolue par le manager, une `MaterialLine` est créée automatiquement et la demande disparaît de l'encoding

---

## 23. Chirurgiens — Gestion manager

Même principe que les instrumentistes : création par le manager, invitation par email, complétion du profil via `/complete-account?token=XXX`.

**Différences par rapport aux instrumentistes :**
- Pas de tarifs (`hourlyRate`, `consultationFee`)
- Pas de toggle actif/suspendu
- Planning : missions où le chirurgien est `mission.surgeon` (pas instrumentiste)

**Endpoints implémentés :**

```
GET    /api/surgeons
GET    /api/surgeons/{id}
POST   /api/surgeons
GET    /api/surgeons/{id}/planning?from=...&to=...
POST   /api/surgeons/{id}/site-memberships
DELETE /api/surgeons/{id}/site-memberships/{membershipId}
```

---

### 23.1 `GET /api/surgeons`

**AuthZ :** `MANAGER` / `ADMIN`

**Query params :**

| Param | Type | Description |
|---|---|---|
| `q` | string | Recherche sur email / prénom / nom |
| `active` | bool | Défaut : `true` |

**Réponse — 200 :**

```json
{
  "items": [
    {
      "id": 7,
      "email": "dr.martin@example.com",
      "firstname": "Jean",
      "lastname": "Martin",
      "displayName": "Jean Martin",
      "active": true,
      "profilePicturePath": null,
      "specialties": ["RACHIS"]
    }
  ],
  "total": 1
}
```

---

### 23.2 `GET /api/surgeons/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 200 :**

```json
{
  "id": 7,
  "email": "dr.martin@example.com",
  "firstname": "Jean",
  "lastname": "Martin",
  "displayName": "Jean Martin",
  "active": true,
  "profilePicturePath": null,
  "siteMemberships": [
    { "id": 12, "site": { "id": 2, "name": "Delta" }, "siteRole": "SURGEON" }
  ]
}
```

**Erreurs :** `404` si introuvable ou rôle ≠ `ROLE_SURGEON`

---

### 23.3 `POST /api/surgeons`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :**

```json
{
  "email": "dr.martin@example.com",
  "firstname": "Jean",
  "lastname": "Martin",
  "phone": "+32470000000",
  "siteIds": [1, 2]
}
```

**Effets backend :**
- Création `User` (`roles = ['ROLE_SURGEON']`, `active = true`, `password = null`)
- Token d'invitation généré (`invitationToken`, `invitationExpiresAt = now + 48h`)
- `SiteMembership` créée par site avec `siteRole = "SURGEON"`
- Email d'invitation envoyé (async via Messenger, même template que les instrumentistes)

**Réponse — 201 :**

```json
{
  "surgeon": {
    "id": 7,
    "email": "dr.martin@example.com",
    "firstname": "Jean",
    "lastname": "Martin",
    "displayName": "Jean Martin",
    "active": true,
    "siteIds": [1, 2],
    "invitationExpiresAt": "2026-03-17T10:00:00+00:00"
  },
  "warnings": []
}
```

**Erreurs :**

| Code | Description |
|---|---|
| `409` | Email déjà utilisé |
| `404` | Site introuvable |
| `422` | Validation DTO |

---

### 23.4 `GET /api/surgeons/{id}/planning?from=...&to=...`

**AuthZ :** `MANAGER` / `ADMIN`

Même format de params que `GET /api/instrumentists/{id}/planning`.

**Réponse — 200 :** Tableau d'événements FullCalendar.

Le `title` de chaque événement est le nom de l'instrumentiste assigné (ou l'email, ou `"Mission #id"`).
`status` (D-158) est le statut de la mission tel qu'enregistré (toutes les missions du chirurgien
sont renvoyées, y compris `CANCELLED`) : le calendrier affiche une mission annulée comme telle,
jamais comme un créneau occupé.

```json
[
  {
    "id": 19,
    "title": "Ole Salve",
    "start": "2026-03-14T08:00:00+01:00",
    "end": "2026-03-14T12:00:00+01:00",
    "allDay": false,
    "status": "ASSIGNED",
    "instrumentist": { "id": 5, "firstname": "Ole", "lastname": "Salve" },
    "site": { "id": 2, "name": "Delta" }
  }
]
```

---

### 23.5 `POST /api/surgeons/{id}/site-memberships`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :** `{ "siteId": 3 }`

**Réponse — 201 :**

```json
{ "id": 12, "site": { "id": 3, "name": "Delta" }, "siteRole": "SURGEON" }
```

**Erreurs :** `404` site/chirurgien introuvable, `409` affiliation déjà existante

---

### 23.6 `DELETE /api/surgeons/{id}/site-memberships/{membershipId}`

**AuthZ :** `MANAGER` / `ADMIN`

**Erreurs :** `404` membership inconnu/n'appartient pas au chirurgien ; `409` si c'est la
**dernière** affiliation du chirurgien — un chirurgien doit toujours garder au moins un site
(D-049).

**Réponse — 200 :** `{ "id": 12, "deleted": true }`

---

## 24. Facturation Firmes

**AuthZ :** `MANAGER` / `ADMIN` (via `BillingVoter::MANAGE`)

### 24.1 Configuration contact facturation

#### `PATCH /api/firms/{id}/billing-contact`

**Body JSON :**

```json
{
  "billingEmail": "facturation@arthrex.com",
  "billingEmailCc": ["comptabilite@arthrex.com"]
}
```

**Réponse — 200 :**

```json
{
  "id": 1,
  "billingEmail": "facturation@arthrex.com",
  "billingEmailCc": ["comptabilite@arthrex.com"]
}
```

---

### 24.2 Règles tarifaires — CRUD

> Modèle évolué par le Lot 1 (voir D-067, `docs/decisions.md`, et §30) :
> `interventionCode` (texte libre) → `interventionType` (référentiel fermé
> `InterventionType`) ; `IMPLANT_FEE` → `MATERIAL_FEE`. `isImplant` sur `MaterialItem`
> n'a plus aucun rôle dans la décision de facturabilité — seule l'existence d'une
> `PricingRule` active fait foi.

#### `GET /api/firms/{id}/pricing-rules`

Retourne toutes les règles (actives + inactives) pour la firme.

**Réponse — 200 :**

```json
[
  {
    "id": 1,
    "ruleType": "INTERVENTION_FEE",
    "interventionType": { "id": 3, "code": "LCA", "label": "Ligamentoplastie" },
    "materialItem": null,
    "unitPrice": "100.00",
    "currency": "EUR",
    "validFrom": null,
    "validTo": null,
    "active": true
  },
  {
    "id": 2,
    "ruleType": "MATERIAL_FEE",
    "interventionType": null,
    "materialItem": { "id": 45, "label": "Anchor 5.5mm", "referenceCode": "SN-001", "firm": { "id": 1, "name": "S&N" } },
    "unitPrice": "35.00",
    "currency": "EUR",
    "validFrom": null,
    "validTo": null,
    "active": true
  }
]
```

#### `POST /api/firms/{id}/pricing-rules`

**Body JSON (INTERVENTION_FEE) :**

```json
{
  "ruleType": "INTERVENTION_FEE",
  "interventionTypeId": 3,
  "unitPrice": 100,
  "currency": "EUR",
  "validFrom": null,
  "validTo": null
}
```

**Body JSON (MATERIAL_FEE) :**

```json
{
  "ruleType": "MATERIAL_FEE",
  "materialItemId": 45,
  "unitPrice": 35
}
```

**Contraintes :**
- `materialItem` doit appartenir à la même firme que la règle (`MATERIAL_FEE`)
- `unitPrice` numérique (« abc », « 12abc », vide, booléen → `422 VALIDATION_FAILED`, D-142) et `>= 0` (`422 VALIDATION_FAILED` sinon) ; pour `MATERIAL_FEE`, `unitPrice > 0`
  (D-142) : `422 MATERIAL_FEE_ZERO_REFUSED` — un matériel jamais facturé se marque
  « non facturable » (`PATCH /api/material-items/{id}` `{billingStatus: "NOT_BILLABLE"}`),
  jamais par un tarif à 0 €. Même refus sur `PATCH .../{ruleId}` et `POST .../{ruleId}/replace`.
- `currency` : défaut `EUR` si omis
- `validFrom`/`validTo` : nullables, `null` = borne ouverte (date au format `Y-m-d`)
- `409` si la règle créée ou modifiée chevauche, en dates, une autre règle active déjà
  posée sur la même cible (firme + type d'intervention, ou firme + matériel) — refus
  bloquant, jamais un choix silencieux à la lecture (voir `PricingRuleResolver::hasOverlap()`)

**Réponse — 201 :** PricingRule complète (même format que GET)

#### `PATCH /api/firms/{id}/pricing-rules/{ruleId}` (D-072, Lot 2 — restreint)

> **Changement de comportement (D-072) :** n'est plus autorisé que sur une règle
> **future** (`validFrom` strictement postérieure à aujourd'hui). Une règle déjà
> applicable ou passée renvoie **409 `PRICING_RULE_IMMUTABLE`** — pour changer un tarif
> déjà en vigueur, utiliser `POST .../pricing-rules/{ruleId}/replace` ci-dessous. Le
> champ `active` n'est plus modifiable par ce endpoint (retiré, jamais lu par
> `updateFutureRule()`).

**Body JSON :**

```json
{
  "unitPrice": 110,
  "validFrom": "2027-01-01",
  "validTo": "2027-12-31"
}
```

**Réponse — 200 :** PricingRule mise à jour (même contrôle anti-chevauchement que POST)
**Erreurs :** `409 PRICING_RULE_IMMUTABLE` si la règle n'est pas future ; `409 PRICING_RULE_PERIOD_OVERLAP` si le nouveau chevauche une autre règle.

#### `DELETE /api/firms/{id}/pricing-rules/{ruleId}` (D-072, Lot 2 — restreint)

> **Changement de comportement (D-072) :** n'est plus autorisé que sur une règle
> **future**, jamais une règle déjà applicable ou passée — `409 PRICING_RULE_IMMUTABLE`
> sinon. Une règle déjà applicable ne doit jamais être supprimée physiquement.

**Réponse — 200 :** `{ "id": 1, "deleted": true }`

#### `POST /api/firms/{id}/pricing-rules/{ruleId}/replace` (D-072, Lot 2 — nouveau)

Le cas principal : remplacer le tarif **actuellement en vigueur** à partir d'une date.
Ferme l'ancienne règle (`validTo = effectiveFrom`) et ouvre la nouvelle
(`validFrom = effectiveFrom`, `validTo = null`) — **atomique**, aucun état intermédiaire
avec deux règles ouvertes, aucune règle active, ou un chevauchement.

**Body JSON :**

```json
{ "unitPrice": 275, "currency": "EUR", "effectiveFrom": "2026-08-01" }
```

**Contraintes :** `{ruleId}` doit référencer une règle **actuellement active**
(`validFrom <= aujourd'hui`, `validTo` null ou future) ; `effectiveFrom` ne peut jamais
être dans le passé, ni antérieure ou égale au `validFrom` de la règle actuelle.

**Réponse — 201 :** la **nouvelle** PricingRule (même format que GET).

**Erreurs :** `409 PRICING_RULE_IMMUTABLE` (règle pas actuellement active, ou date
d'effet invalide) ; `409 PRICING_RULE_PERIOD_OVERLAP` (cas normalement impossible par
construction, gardé en défense).

---

### 24.3 Génération de facture — voir §36

**D-121/D-074 — suppression du chemin legacy (2026-09-14) :** `POST /api/firm-invoices/preview`
et `POST /api/firm-invoices` (qui recalculaient les montants depuis `PricingRule` au moment
de la génération) ont été supprimés — aucune facture n'avait jamais été produite par ce
chemin en production. **Depuis D-137, le seul chemin de génération est le brouillon**
(§24.3.2 : `POST /api/firm-invoices/drafts` → lignes → `POST /api/firm-invoices/{id}/generate`),
qui consomme exclusivement des `FinancialCalculationLine` déjà figées. La génération directe
`POST /api/firm-invoices/from-financial-calculations` (§36) a été **supprimée** (D-137). **Ces anciennes routes
ne constituent plus un chemin supporté et ne doivent jamais être réintroduites** (un seul
moteur : le calcul financier, D-073/D-074 ; la facture n'en est qu'un snapshot, D-123).

### 24.3.1 Worklist « Facturation firmes » (D-133, remplace le cockpit D-123)

`GET /api/firm-invoices/cockpit` (D-123) est **supprimé** : il partait des
`FinancialCalculationLine` et rendait invisible toute activité validée sans calcul réussi.
La worklist part de l'**activité validée** et l'enrichit de son état financier. Lecture
seule, **aucun calcul tarifaire, aucun montant estimé**. AuthZ : `BillingVoter::MANAGE`
sur les trois routes.

#### `GET /api/firm-billing/worklist`

**Query params :** `from`, `to` (requis, `AAAA-MM-JJ` inclusifs, `from ≤ to`, ≤ 1 an) ;
`firmIds[]` (optionnel, plusieurs = **OU**) ; `type` = `INTERVENTION` | `MATERIAL` ;
`status` = `BILLABLE` | `NOT_BILLABLE` | `TO_REVIEW` | `INVOICED` (filtre les **lignes**,
jamais les tuiles).

**Périmètre.** Missions `VALIDATED` dont `COALESCE(actual_start_at, start_at)` tombe dans
la période (même règle que `FinancialCalculationService::resolveEffectiveAt()`), plus toute
mission ayant une ligne FIRM d'un calcul actif datée de la période (mission rouverte
depuis). **Une ligne par élément source** : chaque `MissionIntervention`
(`key = MISSION_INTERVENTION:{id}`), chaque `MaterialLine` de quantité > 0
(`MATERIAL_LINE:{id}`), et toute ligne FIRM du calcul actif sans source encodée
(`FINANCIAL_LINE:{id}`) — rien ne disparaît. Le moteur produit au plus une ligne FIRM par
source (firme principale de l'intervention / firme de l'article) : la paire source × firme
est la source elle-même. Calcul actif = `CALCULATED`/`APPROVED`/`LOCKED` (plus haute
version) ; `SUPERSEDED`/`CANCELLED` jamais lus.

**Ligne (`rows[]`) :** `key`, `sourceType`, `sourceId`, `mission {id, date, status, site,
surgeon}`, `firm {id, name} | null`, `label`, `reference`, `quantity`, `billingStatus`,
`billingStatusLabel`, `reasonCode`, `reasonLabel`, `reasonDetail`, `amount | null`,
`currency | null`, `financialLineId`, `calculationId`, `canInvoice`. Aucune donnée
patient. **D-134 :** `currentInvoice {id, number, status, statusLabel, firmName, editable} |
null` (appartenance ACTUELLE à un document), `invoiceState` (`FREE` | `IN_DRAFT` |
`GENERATED` | `SENT` | `PAID`) + `invoiceStateLabel`, `sourceKey`
(`INTERVENTION:{id}` / `MATERIAL:{id}`), `hasHistory` (la ligne figure au journal, même si
elle est libre).

**Catalogue `billingStatus` / `reasonCode`** (`App\Enum\FirmBillingReason`, codes stables) :

| `billingStatus` | `reasonCode` | Condition | `amount` |
|---|---|---|---|
| `BILLABLE` | `BILLABLE` | ligne FIRM d'un calcul `APPROVED`/`LOCKED`, total > 0, non facturée (`canInvoice = true`) | total de la ligne |
| `INVOICED` | `INVOICED` | une `FirmInvoiceLine` référence la ligne | montant facturé (snapshot) |
| `NOT_BILLABLE` | `REPRESENTATIVE_PRESENT` | ligne à 0 neutralisée par la présence du délégué (`adjustmentReasonSnapshot` en `reasonDetail`) | `0.00` |
| `NOT_BILLABLE` | `FEE_NOT_APPLICABLE` | `FirmServiceOffering.feeApplicable = false` (même ordre de garde que le moteur) | `null` |
| `NOT_BILLABLE` | `MATERIAL_NOT_BILLABLE` | `MaterialItem.billingStatus = NOT_BILLABLE` | `null` |
| `NOT_BILLABLE` | `ZERO_AMOUNT` | ligne active à 0 sans neutralisation (tarif 0) | `0.00` |
| `TO_REVIEW` | `CALCULATION_REQUIRED` | mission validée sans calcul ni échec | `null` |
| `TO_REVIEW` | `CALCULATION_PENDING_APPROVAL` | calcul actif `CALCULATED` | total (non facturable) |
| `TO_REVIEW` | `RECALCULATION_REQUIRED` | élément encodé absent du calcul actif, sans exclusion | `null` |
| `TO_REVIEW` | `ENCODING_REOPENED` | ligne active non facturée d'une mission qui n'est plus `VALIDATED` | total |
| `TO_REVIEW` | `CALCULATION_OBSOLETE` | **D-153** — mission revalidée, calcul actif rendu obsolète par la réouverture de son encodage (`obsolete: true`) : à recalculer ; anomalie mission avec l'action `RECALCULATE`, jamais `APPROVE` | total |
| `TO_REVIEW` | `CALCULATION_BLOCKED` | élément correct, calcul de la mission en échec sur une autre anomalie. **D-141 :** `reasonDetail` donne le tarif résolu (montant, règle, période) et les anomalies qui bloquent ENCORE la mission (évaluation actuelle du moteur) | `null` |
| `TO_REVIEW` | `FIXED_PENDING_RECALCULATION` | **D-141** — mission en échec dont l'évaluation actuelle du moteur ne trouve plus aucune anomalie : il reste à relancer le calcul (`reasonDetail` = tarif résolu) | `null` |
| `TO_REVIEW` | `MISSING_FIRM_INTERVENTION_RATE`, `MISSING_FIRM_MATERIAL_RATE`, `MISSING_PRIMARY_FIRM`, `MISSING_INTERVENTION_TYPE`, `MISSING_REPRESENTATIVE_PRESENCE_ANSWER`, `MISSING_REQUIRED_CHOICE_ANSWER` | anomalie rattachée à l'élément (codes identiques au moteur ; `MISSING_PRIMARY_FIRM` aussi avant calcul). **D-141 :** pour une mission en échec sans calcul actif, c'est l'anomalie que le moteur produit MAINTENANT pour l'élément — une anomalie auditée dont la cause a disparu ne qualifie plus la ligne (ex. « Pas de forfait » posé depuis → `FEE_NOT_APPLICABLE`, `reasonDetail` le signale) | `null` |
| — (anomalie de mission) | `MISSING_INSTRUMENTIST_RATE`, `INVALID_EFFECTIVE_DURATION`, `MISSING_ACTUAL_HOURS` (D-144 — aucune heure réelle déclarée, jamais de valorisation sur le planifié), `CALCULATION_FAILED` (code moteur inconnu) | uniquement dans `anomalies[]` | — |

**`anomalies[]` (onglet « À corriger ») :** `key`, `code`, `title` (libellé français),
`explanation` (contextualisée : élément, firme, date), `mission`, `firm | null`
(`null` = anomalie de mission, suit les firmes de la mission pour le filtre),
`element {type, label, reference?} | null`, `action {code, label} | null`
(`CONFIGURE_INTERVENTION_RATE`, `CONFIGURE_MATERIAL_RATE`, `CONFIGURE_INSTRUMENTIST_RATE`,
`OPEN_MISSION`, `CALCULATE`, `APPROVE`, `RECALCULATE`), `resolved` (la cause n'existe plus
dans la configuration actuelle — **D-141 : le moteur lui-même, rejoué en lecture seule**
(`FinancialCalculationService::evaluate()`), à la date effective actuelle),
`currentResolution {kind, label, rule} | null` (D-141 — issue actuelle de l'élément : `LINE`
(tarif résolu, `rule` = règle), `FEE_NOT_APPLICABLE`, `MATERIAL_NOT_BILLABLE`, `ANOMALY`,
`ELEMENT_REMOVED`, `RESOLVED` ; `null` pour une anomalie de workflow), `referenceDate`
(AAAA-MM-JJ), `targetRules` (D-141 — tarifs existants de la cible dont aucun ne couvre la date ;
`[]` = jamais saisi), `detectedAfterFailure` (D-141 — anomalie qu'un recalcul produirait et que
l'échec audité ne contenait pas ; elle est ajoutée à la liste), `calculationId`, `rowKey`,
`calculationLocked`. **Le message technique du moteur
(`No active … PricingRule …`) n'est jamais renvoyé** ; il reste dans `audit_event`.

**`summary` (tuiles, après filtres firme/type, avant filtre statut) :** `lineCount`,
`billable {lineCount, amounts[]}`, `notBillable {lineCount}`, `toReview {lineCount}`,
`invoiced {lineCount, amounts[]}`, `anomalyCount` (**D-141** : anomalies qui bloquent ENCORE —
hors `resolved`, y compris celles apparues depuis l'échec ; même nombre que
`recalculation.remainingAnomalyCount` du Suivi des encodages pour une mission), `resolvedAnomalyCount`
(**D-141**, additif : anomalies du dernier échec déjà corrigées, en attente de recalcul),
`pendingValidationMissionCount`
(missions `SUBMITTED` de la période, hors worklist), `invoices {generated, sent, paid,
cancelled}` (documents `STANDARD` dont `periodStart` tombe dans la période, firmes filtrées).

**`bulkActions` :** `recalculateFixed` (missions dont toutes les anomalies — celles du dernier
échec et celles apparues depuis (D-141) — sont `resolved` et dont le calcul n'est pas `LOCKED`), `calculatePending` (missions
`CALCULATION_REQUIRED`).

**Erreurs :** `422 VALIDATION_FAILED` (dates, `type`, `status`, `firmIds`), `404` (firme
inconnue), `403`.

#### `POST /api/firm-billing/worklist/export`

**Body :** `{ "from", "to", "firmIds": int[], "keys": string[], "format": "pdf" | "xlsx" }`.
Rejoue la projection (période + firmes) puis ne garde **que** les `keys` demandées, dans
l'ordre de la worklist, sans doublon. `.xlsx` = vrai classeur OOXML
(`App\Service\Export\XlsxWriter`, ext-zip) ; PDF = dompdf (`PdfService`, paysage). Contenu :
période, firmes sélectionnées, date, site, chirurgien, type, prestation, référence, firme,
quantité, statut, motif, montant, devise, facture ; **total = somme des seules lignes
`BILLABLE`**, par devise. Aucune donnée patient.

**Erreurs :** `422 EXPORT_SELECTION_INVALID` (une clé n'appartient plus à la
période/aux firmes — jamais un export partiel silencieux), `422 VALIDATION_FAILED`, `403`.

#### `GET /api/firm-billing/lines/{sourceType}/{sourceId}/history` (D-134)

`sourceType` = `INTERVENTION` | `MATERIAL`. AuthZ `BillingVoter::MANAGE`. Lu
**exclusivement** dans le journal append-only `firm_billing_line_event`, jamais reconstitué
depuis les `FirmInvoiceLine`. **Réponse 200 :**
`{ sourceKey, sourceType, sourceId, label, currentInvoice | null, history: [{ id, eventType,
label, description, occurredAt, actorName, firmName, invoice {id, number, statusAtEvent} |
null, amount, currency }] }` — ordre chronologique. `eventType` : `INVOICE_GENERATED`,
`INVOICE_SENT`, `PAYMENT_RECORDED`, `INVOICE_PAID`, `INVOICE_CANCELLED` (facture GENERATED
annulée : la ligne redevient libre) ; `ADDED_TO_DRAFT`, `REMOVED_FROM_DRAFT`,
`MOVED_TO_DRAFT` sont émis par le brouillon (D-135, §24.3.2).

**Lien direct (frontend) :** `/app/m/billing/firm-invoices/{id}?focusLine={sourceKey}` —
`GET /api/firm-invoices/{id}` expose `lines[].sourceKey`.

### 24.3.2 Brouillon de facture firme (D-135)

AuthZ `BillingVoter::MANAGE`. Chaque transition a son endpoint ; toutes renvoient le
détail de la facture (`GET /api/firm-invoices/{id}`, avec `lines[].stale` et
`lines[].sourceKey`). Un brouillon : `status = DRAFT`, `number = null`,
`allowedActions = ["editLines", "generate", "abandon"]`. Le calcul n'est verrouillé qu'à la
génération.

| Méthode & route | Corps | Effet |
|---|---|---|
| `POST /api/firm-invoices/drafts` | `{firmId, currency, periodStart, periodEnd, financialLineIds[]}` | crée un brouillon (201) ; `ADDED_TO_DRAFT` par ligne |
| `POST /api/firm-invoices/{id}/lines` | `{financialLineIds[]}` | ajoute des lignes LIBRES ; idempotent pour une ligne déjà dans ce brouillon |
| `POST /api/firm-invoices/{id}/lines/move` | `{financialLineIds[]}` | « Déplacer vers… » ce brouillon : retrait de l'origine + ajout, une transaction, `MOVED_TO_DRAFT` (`details.fromInvoiceId`) |
| `DELETE /api/firm-invoices/{id}/lines/{lineId}` | — | retire une ligne (id de `FirmInvoiceLine`) ; `REMOVED_FROM_DRAFT` |
| `POST /api/firm-invoices/{id}/generate` | — | `DRAFT → GENERATED` : revalidation sous verrou, numéro, calculs `LOCKED`, `INVOICE_GENERATED` |
| `GET /api/firm-invoices/{id}/candidate-lines` | — | D-137 — prestations ajoutables à CE brouillon : `{rows: WorklistRow[]}` = la projection worklist de la firme et de la période du brouillon, restreinte aux lignes `canInvoice` (libres, facturables, calcul approuvé, ni obsolètes, ni dans un autre document) de sa devise. 409 si le document n'est pas un brouillon. |
| `POST /api/firm-invoices/{id}/abandon` | `{reason?}` | `DRAFT → ABANDONED` (D-137 : « Brouillon abandonné », jamais `CANCELLED`), lignes libérées (`REMOVED_FROM_DRAFT`, `draftAbandoned`, « Retirée lors de l'abandon du brouillon X ») |

**Erreurs :** `422 DOCUMENT_LINE_SELECTION_FAILED` avec `violations[].code` ∈
`FINANCIAL_LINE_IN_DRAFT` (déjà dans un autre brouillon — `draftId` ; retirer ou déplacer),
`FINANCIAL_LINE_NOT_BILLABLE` (ligne à 0 € — `context.reasonCode` = `REPRESENTATIVE_PRESENT`
délégué présent ou `ZERO_AMOUNT` tarif nul ; mêmes règles que la worklist, revue PR #1),
`MISSION_NOT_VALIDATED` (encodage rouvert après le calcul — « Encodage rouvert » dans la worklist),
`FINANCIAL_CALCULATION_OBSOLETE` (**D-153** — calcul rendu obsolète par une réouverture, à
recalculer ; aussi pour les relevés instrumentiste),
`FINANCIAL_LINE_ALREADY_ASSIGNED` (document émis), `FINANCIAL_LINE_STALE` (calcul changé
depuis l'ajout, **D-153 :** ou rendu obsolète par une réouverture), `FINANCIAL_LINE_BENEFICIARY_MISMATCH`, `FINANCIAL_LINE_CURRENCY_MISMATCH`,
`FINANCIAL_LINE_NOT_ELIGIBLE`, `FINANCIAL_CALCULATION_NOT_APPROVED`, `DRAFT_EMPTY`,
`DRAFT_LINE_NOT_FOUND` ; `409 INVOICE_STATUS_TRANSITION_INVALID` (le document n'est pas/plus
un brouillon) ; `422 VALIDATION_FAILED` ; `404` ; `403`.

Worklist : une ligne en brouillon a `billingStatus = BILLABLE`, `reasonCode = IN_DRAFT`,
`invoiceState = IN_DRAFT`, `canInvoice = false`, `canMoveToDraft = true` ; une version
périmée restée dans un brouillon donne `reasonCode = DRAFT_LINE_STALE` (`TO_REVIEW`) et
une anomalie `OPEN_DRAFT` (`invoiceId`, `focusLine`). `summary.invoices.draft` compte les
brouillons de la période ; `summary.invoices.abandoned` (D-137) compte les brouillons
abandonnés, **jamais** inclus dans `cancelled` (seules les vraies factures annulées).

**Statuts d'un document firme (D-137)** : `DRAFT` (brouillon) → `GENERATED` (générée) →
`SENT` (envoyée) → `PAID` (payée) ; `GENERATED → CANCELLED` (facture annulée) ;
`DRAFT → ABANDONED` (brouillon abandonné : aucun numéro, conservé pour l'audit, lecture
seule, `allowedActions = []`). `GET /api/firm-invoices/{id}/pdf` renvoie
`409 INVOICE_STATUS_TRANSITION_INVALID` pour un `DRAFT` ou un `ABANDONED` (pas de PDF de
facture sans numéro).

#### `POST /api/firm-billing/calculations`

**Body :** `{ "missionIds": int[] }` (1 à 100). Pour chaque mission : `calculate()` si
aucun calcul actif, sinon `recalculate()` (refusé si `LOCKED`) — **le moteur existant**,
mission par mission, chacune dans sa transaction. **Réponse 200 :**
`{ results: [{missionId, outcome: CALCULATED|FAILED|SKIPPED|NOT_PROCESSED, message, issues[], calculationId}], calculated, failed, skipped }`
(`issues` = libellés français des anomalies, jamais les messages moteur).

---

### 24.4 Détail, PDF, Envoi, Paiement

#### `GET /api/firm-invoices` (liste)

**Query params :** `firmId`, `status`, `year` (existants) ; **D-123 :** `from`/`to`
(dates `AAAA-MM-JJ` inclusives sur `periodStart`), `documentType=STANDARD` ; **D-133 :** `firmIds[]` (plusieurs firmes, OU) ;
**D-137 :** les brouillons abandonnés (`ABANDONED`) sont **exclus par défaut** —
`includeAbandoned=1` les ajoute, `status=ABANDONED` ne liste qu'eux ; un `status` inconnu
renvoie `422 VALIDATION_FAILED`. Chaque
facture expose en plus `lineCount` et `allowedActions`.

#### `GET /api/firm-invoices/{id}`

**Réponse — 200 :**

```json
{
  "id": 1,
  "number": "FIRM-2026-001",
  "firm": { "id": 1, "name": "Arthrex" },
  "status": "GENERATED",
  "periodStart": "2026-03-01",
  "periodEnd": "2026-03-31",
  "totalAmount": "100.00",
  "billingEmailTo": "facturation@arthrex.com",
  "billingEmailCc": [],
  "generatedAt": "2026-03-18T10:00:00+01:00",
  "sentAt": null,
  "paidAt": null,
  "lineCount": 1,
  "allowedActions": ["send", "cancel"],
  "lines": [ {
    "id": 1, "missionId": 501, "missionDate": "2026-03-02",
    "siteName": "Delta", "surgeonName": "Dr X",
    "interventionLabel": "Ligamentoplastie LCA", "materialLabel": null, "materialReferenceCode": null,
    "lineType": "INTERVENTION_FEE", "descriptionSnapshot": "…", "unitPrice": "100.00", "quantity": "1.00", "totalAmount": "100.00",
    "financialCalculationLineId": 9001, "financialCalculationId": 77
  } ]
}
```

**D-123 :** `allowedActions` suit strictement le cycle de vie `GENERATED → SENT → PAID` —
`GENERATED` : `["send", "cancel"]`, `SENT` : `["markPaid"]`, `PAID`/`CANCELLED` : `[]`. Le
frontend n'affiche un bouton que s'il y figure. `missionDate` = date effective de la ligne
financière (horaires réels sinon planifiés). Les montants des lignes sont le **snapshot**
figé à la génération : une modification ultérieure de tarif ne les change jamais (le PDF
lit les mêmes snapshots). Lien bidirectionnel : `financialCalculationLineId` →
`FinancialCalculationLine` ; côté worklist (D-133), `rows[].invoice.id` → la facture.

#### `GET /api/firm-invoices/{id}/pdf`

**Réponse :** PDF binaire (`Content-Type: application/pdf`)

#### `POST /api/firm-invoices/{id}/send`

**Précondition :** `status = GENERATED`

**Body JSON :**

```json
{
  "emailTo": "facturation@arthrex.com",
  "emailCc": ["comptabilite@arthrex.com"]
}
```

**Effets :** `status → SENT`, snapshot email mis à jour. H5b (D-132) : le PDF est rendu **une
fois** et figé (`GeneratedDocument` `IMMUTABLE_EVIDENCE`, source `firm_invoice:{id}`) ;
événement `FIRM_INVOICE_SENT` (sujet : la facture) ; email remis à la couche de livraison
tracée (`OutboundNotification` QUEUED → SENT / FAILED, jamais soumis aux préférences, aucun
in-app). La réponse n'affirme pas la réception : l'état de livraison se lit dans l'historique.

**Réponse — 200 :** FirmInvoice mise à jour

#### `POST /api/firm-invoices/{id}/resend`

H5b (D-132). **Précondition :** `status ∈ {SENT, PAID}` (sinon `409`).

**Body JSON (optionnel) :** `{ "emailTo": "…", "emailCc": ["…"] }` — par défaut, les
destinataires enregistrés lors du premier envoi.

**Effets :** aucun changement de statut ; renvoie **exactement le même PDF** que le premier
envoi (même `sha256`), événement `FIRM_INVOICE_RESENT`, nouvelle livraison tracée. Le
`GET /{id}/pdf` reste la vue vivante (solde, paiements) — ce n'est pas le document envoyé.

**Réponse — 200 :** FirmInvoice

#### `POST /api/firm-invoices/{id}/mark-paid`

**Précondition (D-123) :** `status = SENT` uniquement.

**Effets :** `status → PAID`, `paidAt = now()` — la facture envoyée est considérée
entièrement réglée. Les paiements partiels (`POST /{id}/payments`, D-075) restent un
mécanisme distinct.

**Réponse — 200 :** FirmInvoice mise à jour

**Erreurs :** `409 INVOICE_STATUS_TRANSITION_INVALID` avec un message métier explicite —
`GENERATED` (« doit d'abord être envoyée »), `CANCELLED`, `PAID` (« déjà marquée payée »).

---

## 25. Décomptes Instrumentistes

**AuthZ :** `MANAGER` / `ADMIN` (via `BillingVoter::MANAGE`)

### 25.1 Génération de décompte — voir §36

**D-121/D-074 — suppression du chemin legacy (2026-09-14) :** `POST /api/instrumentist-statements/preview`
et `POST /api/instrumentist-statements` (qui relisaient `User.hourlyRate`/`consultationFee`
et recalculaient la durée au moment de la génération) ont été supprimés — aucun décompte
n'avait jamais été produit par ce chemin en production. Le seul chemin de génération est
désormais celui du §36 (`GET /api/instrumentist-statements/eligible-lines` +
`POST /api/instrumentist-statements/from-financial-calculations`), qui consomme
exclusivement des `FinancialCalculationLine` déjà figées.

---

### 25.2 Détail, PDF, Envoi, Paiement

#### `GET /api/instrumentist-statements/{id}`

**Réponse — 200 :**

```json
{
  "id": 1,
  "instrumentist": { "id": 12, "displayName": "Ole Salve", "email": "ole@example.com" },
  "periodYear": 2026,
  "periodMonth": 3,
  "status": "GENERATED",
  "totalAmount": "1400.00",
  "sentAt": null,
  "paidAt": null,
  "lines": [
    {
      "id": 1,
      "missionId": 42,
      "missionDate": "2026-03-14",
      "lineType": "BLOC",
      "durationMinutesRaw": 240,
      "durationMinutesRounded": 240,
      "rateSnapshot": "350.00",
      "quantity": "4.0000",
      "totalAmount": "1400.00",
      "surgeonName": "Jean Martin",
      "siteName": "Delta"
    }
  ]
}
```

#### `GET /api/instrumentist-statements/{id}/pdf`

**Réponse :** PDF binaire

#### `POST /api/instrumentist-statements/{id}/send`

**Précondition :** `status = GENERATED`

**Body JSON :**

```json
{ "emailTo": "ole@example.com" }
```

**Effets (tout ou rien, BL-130) :** `status → SENT`, PDF figé au premier envoi (source `instrumentist_statement:{id}`),
e-mail rendu une première fois (un gabarit en erreur refuse l'envoi, le décompte reste `GENERATED`),
événement `INSTRUMENTIST_STATEMENT_SENT`, livraison tracée (destinataire rattaché à
l'instrumentiste quand l'adresse est la sienne, sinon « adresse explicite »). Adresse invalide : `422`.
Décompte déjà envoyé, y compris par une demande simultanée : `409`, aucun second e-mail.

Le détail expose `emailDelivery` : `null` si aucun e-mail n'est parti, sinon
`{ status: QUEUED|SENT|FAILED, recipient, queuedAt, sentAt, failedAt, failureReason }`.
`status = SENT` sur le décompte veut dire « émis » ; seul `emailDelivery` dit si l'e-mail est parti.

#### `POST /api/instrumentist-statements/{id}/resend`

H5b (D-132). **Précondition :** `status ∈ {SENT, PAID}` (sinon `409`). Body optionnel
`{ "emailTo": "…" }` (défaut : adresse du premier envoi). Même PDF (même `sha256`),
événement `INSTRUMENTIST_STATEMENT_RESENT`, nouvelle livraison tracée, aucun changement de statut. `409` tant que l'envoi précédent est `QUEUED`.

#### `POST /api/instrumentist-statements/{id}/mark-paid`

**Effets :** `status → PAID`, `paidAt = now()`

---

## 26. Module Planning — Gestion manager

Le module Planning permet au manager de définir des gabarits de semaine (templates), de gérer les absences des utilisateurs et de générer/déployer un planning de missions sur une plage de dates.

### Spécialités disponibles

Les codes de spécialité suivants sont reconnus dans tout le module :

| Code | Libellé |
|---|---|
| `GENOU` | Genou |
| `EPAULE` | Épaule |
| `HANCHE` | Hanche |
| `RACHIS` | Rachis |
| `MAIN` | Main / Poignet |
| `PIED` | Pied / Cheville |
| `NEUROCHIRURGIE` | Neurochirurgie |
| `CARDIOTHORACIQUE` | Cardiothoracique |
| `VISCERAL` | Viscéral |
| `UROLOGIE` | Urologie |
| `GYNECOLOGIE` | Gynécologie |
| `PEDIATRIQUE` | Pédiatrique |

---

### 26.1 Templates de planning

Un `PlanningTemplate` définit un gabarit de semaine récurrent. Il est associé à un site obligatoire et possède un type de semaine.

**Modèle PlanningTemplate :**

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant |
| `type` | string | `PAIR` / `IMPAIR` / `TOUTES` |
| `label` | string\|null | Nom personnalisé (optionnel) |
| `site` | object | `{ id, name }` — obligatoire |
| `slots` | PlanningSlot[] | Créneaux du gabarit |
| `createdAt` | ISO 8601 | Date de création |

**Modèle PlanningSlot :**

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant |
| `dayOfWeek` | int | 1 = Lundi … 7 = Dimanche |
| `period` | string | `AM` / `PM` |
| `startTime` | string | Format `HH:MM:SS` |
| `endTime` | string | Format `HH:MM:SS` |
| `missionType` | string | `BLOCK` / `CONSULTATION` |
| `surgeon` | object | `{ id, name }` |
| `instrumentist` | object\|null | `{ id, name }` |
| `site` | object\|null | `{ id, name }` |

> **Important :** `surgeon` et `instrumentist` dans les slots sont sérialisés sous la forme compacte `{ id, name }` (pas `{ id, firstname, lastname }`).

---

#### `GET /api/planning/templates`

**AuthZ :** `MANAGER` / `ADMIN`

Retourne tous les templates du site courant, triés par `createdAt DESC`.

**Réponse — 200 :**

```json
[
  {
    "id": 1,
    "type": "PAIR",
    "label": "Semaine standard genou",
    "site": { "id": 2, "name": "Delta" },
    "slots": [],
    "createdAt": "2026-03-18T10:00:00+01:00"
  }
]
```

---

#### `POST /api/planning/templates`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :**

```json
{
  "type": "PAIR",
  "siteId": 2,
  "label": "Semaine standard genou"
}
```

| Champ | Requis | Description |
|---|---|---|
| `type` | ✓ | `PAIR` / `IMPAIR` / `TOUTES` |
| `siteId` | ✓ | Site du template |
| `label` | — | Nom personnalisé |

**Réponse — 201 :** PlanningTemplate créé (sans slots)

---

#### `GET /api/planning/templates/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 200 :** PlanningTemplate avec tous ses slots

**Erreurs :** `404` si introuvable

---

#### `PATCH /api/planning/templates/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

Renommer (ou effacer le nom de) un template.

**Body JSON :**

```json
{ "label": "Nouveau nom" }
```

Passer `null` pour effacer le nom.

**Réponse — 200 :** PlanningTemplate mis à jour

---

#### `DELETE /api/planning/templates/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 204 :** Pas de corps

---

### 26.2 Slots

#### `POST /api/planning/templates/{templateId}/slots`

**AuthZ :** `MANAGER` / `ADMIN`

Ajouter un créneau au template.

**Body JSON :**

```json
{
  "dayOfWeek": 1,
  "period": "AM",
  "startTime": "08:00:00",
  "endTime": "13:00:00",
  "surgeonId": 7,
  "missionType": "BLOCK",
  "instrumentistId": 12,
  "siteId": 2
}
```

| Champ | Requis | Description |
|---|---|---|
| `dayOfWeek` | ✓ | 1–7 (lundi–dimanche) |
| `period` | ✓ | `AM` ou `PM` |
| `startTime` | ✓ | `HH:MM:SS` |
| `endTime` | ✓ | `HH:MM:SS` |
| `surgeonId` | ✓ | ID du chirurgien |
| `missionType` | ✓ | `BLOCK` ou `CONSULTATION` |
| `instrumentistId` | — | ID de l'instrumentiste |
| `siteId` | — | Surcharge de site pour ce slot |

**Réponse — 201 :** PlanningSlot créé

---

#### `PUT /api/planning/templates/{templateId}/slots/{slotId}`

**AuthZ :** `MANAGER` / `ADMIN`

Mise à jour complète d'un slot (tous les champs sont optionnels dans le body).

**Body JSON :**

```json
{
  "dayOfWeek": 2,
  "period": "PM",
  "startTime": "13:00:00",
  "endTime": "17:00:00",
  "surgeonId": 7,
  "missionType": "BLOCK",
  "instrumentistId": 12
}
```

**Réponse — 200 :** PlanningSlot mis à jour

Utilisé notamment pour les déplacements drag & drop (changement de `dayOfWeek` + `period`).

---

#### `DELETE /api/planning/templates/{templateId}/slots/{slotId}`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 204 :** Pas de corps

---

### 26.3 Absences

> ⚠️ **Effet de bord (D-062)** : `POST`/`PATCH`/`DELETE /api/absences[/{id}]` déclenchent
> désormais, en plus de la détection d'alertes existante (`PlanningAlertService`), une
> réaction automatique sur les **missions déjà déployées** qui chevauchent la période
> (`AbsenceMissionReactionService`) : une mission `ASSIGNED` dont l'instrumentiste devient
> absent est libérée (`OPEN`, instrumentiste retiré) ; une mission `OPEN`/`ASSIGNED` dont le
> chirurgien devient absent est annulée (`CANCELLED`). Voir D-062 pour le détail complet
> (statuts concernés, notifications, idempotence). La forme de la requête/réponse de ces
> endpoints n'a pas changé — seul cet effet de bord est nouveau.
>
> **Lot 5 (D-105)** : chaque appel `create()`/`update()`/`delete()` dispatche au plus **un**
> email/notice manager consolidé (`NotificationType::ABSENCE_IMPACT_SUMMARY`), combinant
> missions annulées/relâchées/restaurées et occurrences futures neutralisées/restaurées —
> jamais un email par catégorie. `delete()` ne restaure jamais rien à l'aveugle (revalidation
> systématique, voir D-104) et n'envoie plus aucune notice si rien n'a réellement été
> restauré. Voir docs/decisions.md D-105 pour l'architecture complète.
>
> **H4 (D-130)** : contrats inchangés. Qui est informé dépend du niveau de chaque occurrence
> (N3 mission publiée > N2 DRAFT > N1 organisation habituelle), une seule fois par occurrence :
> `ABSENCE_OCCURRENCE_CANCELLED` (chirurgien absent → instrumentiste prévue) et
> `ABSENCE_OCCURRENCE_UNCOVERED` (instrumentiste absente → chirurgien) portent dans leur payload
> `level` (`USUAL_SCHEDULE` | `DRAFT`), `status` (`IMPACTED` | `RESTORED`), `date`,
> `occurrenceDate`, `startTime`, `endTime`, `siteName`, `surgeonName`, `instrumentistName`,
> `missionId` (N2), `postId` (N1) et `sentence` (la phrase D-127 à afficher telle quelle). Les
> notifications N3 (`ABSENCE_MISSION_CANCELLED`, …) portent `level: PUBLISHED`. Les
> `PlanningAlert` d'absence ne déclenchent plus de notification « Alerte planning ».

**Modèle Absence :**

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant |
| `user` | object | `{ id, name, firstname, lastname, email, role }` — `role` est `INSTRUMENTIST`\|`SURGEON`\|`null` (D-051) |
| `dateStart` | string | `YYYY-MM-DD` |
| `dateEnd` | string | `YYYY-MM-DD` |
| `reason` | string\|null | Motif libre |
| `createdAt` | ISO 8601 | Date de création |

---

#### `GET /api/absences`

**AuthZ :** `MANAGER` / `ADMIN`

**Query params :**

| Param | Type | Description |
|---|---|---|
| `userId` | int | Filtre par utilisateur |
| `from` | string | Date de début (`YYYY-MM-DD`) |
| `to` | string | Date de fin (`YYYY-MM-DD`) |

**Réponse — 200 :** Tableau d'absences

---

#### `POST /api/absences`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :**

```json
{
  "userId": 12,
  "dateStart": "2026-03-24",
  "dateEnd": "2026-03-28",
  "reason": "Congé"
}
```

**Réponse — 201 :** Absence créée

---

#### `DELETE /api/absences/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 204 :** Pas de corps

---

### 26.3a Communication des absences chirurgiens — Lot A « Libération de salle » + Lot B « Gestion du bloc » (D-114)

Effet de bord asynchrone (aucun endpoint dédié pour la création/modification — déclenché
automatiquement par `POST /api/absences`, `PATCH /api/absences/{id}`, `POST
/api/absences/mine` et `PATCH /api/absences/mine/{id}`) : si l'utilisateur de l'absence est
un `SURGEON`, deux communications indépendantes peuvent se déclencher par site concerné (au
moins une occurrence `BLOCK` future de son planning habituel dans la période de l'absence,
jamais `CONSULTATION`) :
- **Libération de salle (Lot A)** — **retiré par D-161** : plus aucun e-mail automatique aux
  confrères. Les salles réellement créées sont annoncées par la notification
  `ROOM_SLOT_AVAILABLE` (push par défaut, e-mail seulement si le chirurgien l'a activé ; voir
  `GET /api/me/notification-preferences`). `notifyColleaguesEnabled` gouverne désormais cette
  annonce. Comportement historique : un email individuel à chaque
  chirurgien collègue actif affilié au site (le chirurgien absent exclu). Aucune
  correction/rétractation : raccourcir ou supprimer l'absence ne déclenche jamais rien pour ce
  flux ; un allongement révélant de nouvelles occurrences BLOCK jamais annoncées déclenche un
  complément (email ne listant que les nouvelles dates).
- **Gestion du bloc (Lot B)** — `notifyBlockManagementEnabled` : un email à l'adresse `To` +
  `CC` de l'établissement (`Hospital.blockManagementContactEmail`/`blockManagementContactCc`
  — voir `PATCH /api/sites/{id}` ci-dessous ; **revue post-déploiement** : déplacées hors de
  cette config, ce sont des coordonnées organisationnelles de l'établissement, pas un
  paramètre de communication d'absence), le chirurgien concerné toujours ajouté en copie,
  avec `Reply-To` = son adresse (jamais une usurpation du `From` SMTP). Envoyé immédiatement
  si le délai configuré est déjà écoulé (`dateStart - blockManagementDelayDays <= maintenant`),
  sinon programmé et envoyé par le cron `app:absences:send-scheduled-communications`
  (recommandé horaire). Une modification **avant** le premier envoi reprogramme silencieusement
  (aucun email) ; une modification **après** envoi (dates réellement différentes) déclenche un
  nouvel email de modification. Voir `docs/decisions.md` D-114 (Lot A, Lot B, et la revue
  post-déploiement pour le déplacement des coordonnées).

#### `GET /api/planning/absence-communication-settings`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 200 :**

```json
{
  "items": [
    {
      "site": { "id": 3, "name": "CHIREC - Hôpital Delta" },
      "notifyColleaguesEnabled": true,
      "notifyBlockManagementEnabled": true,
      "blockManagementContactEmail": "bloc@example.com",
      "blockManagementContactCc": ["secretariat@example.com"],
      "blockManagementDelayDays": 14
    }
  ]
}
```

Un item par site existant (`Hospital`), y compris un site sans réglage explicite
(`notifyColleaguesEnabled: false`, `notifyBlockManagementEnabled: false`,
`blockManagementDelayDays: null` par défaut). `blockManagementContactEmail`/
`blockManagementContactCc` sont **lecture seule ici** — sourcées depuis `Hospital`, jamais
modifiables via cet endpoint (voir `PATCH /api/sites/{id}`).

#### `PATCH /api/planning/absence-communication-settings/{siteId}`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON (mise à jour partielle — chaque champ optionnel, absent = inchangé) :**

```json
{
  "notifyColleaguesEnabled": true,
  "notifyBlockManagementEnabled": true,
  "blockManagementDelayDays": 14
}
```

**Revue post-déploiement — coordonnées retirées du contrat** : `blockManagementEmailTo`/
`blockManagementEmailCc` ne sont plus acceptés ici (données établissement, voir
`PATCH /api/sites/{id}`). Ce endpoint ne porte plus que le comportement.

**Réponse — 200 :** même forme qu'un item de `GET` ci-dessus.

**Validation :** si `notifyBlockManagementEnabled` résultant (après application du patch) est
`true`, l'établissement (`Hospital.blockManagementContactEmail`) doit déjà avoir une adresse
valide et `blockManagementDelayDays` résultant doit être un entier ∈ [0, 365] → `400` sinon
(garde-fou technique — le parcours normal frontend empêche l'envoi de ce patch tant que
l'établissement n'a pas de contact configuré, voir `docs/decisions.md`). Désactiver
(`notifyBlockManagementEnabled: false`) conserve le délai déjà configuré (pas de ré-saisie
nécessaire à la réactivation). Corps vide → `200` no-op.

**Erreurs :** `404` site introuvable, `400` validation ci-dessus (même convention que
`ShiftPeriodController`).

#### `PATCH /api/sites/{id}` — coordonnées établissement (D-114, revue post-déploiement)

**AuthZ :** `MANAGER` / `ADMIN`

En plus des champs déjà existants (`name`/`address`/`timezone`), accepte désormais (mise à
jour partielle, comme le reste de ce contrôleur) :

```json
{
  "blockManagementContactEmail": "bloc@example.com",
  "blockManagementContactCc": ["secretariat@example.com", "coordination@example.com"]
}
```

`blockManagementContactEmail` doit être une adresse valide ou vide (`null`) → `400` sinon.
`blockManagementContactCc` est normalisé silencieusement (trim, déduplication insensible à
la casse, retire l'adresse principale si dupliquée) avant validation — une variante triviale
n'est jamais rejetée, seule une adresse réellement invalide l'est → `400` sinon. Ces deux
champs sont retournés en lecture seule par `GET /api/planning/absence-communication-settings`
pour l'affichage inline côté Communication des absences.

#### `GET /api/absences/{id}/deletion-info` et `GET /api/absences/mine/{id}/deletion-info`

**AuthZ :** `MANAGER`/`ADMIN` (`PlanningVoter::PLANNING_MANAGE`) pour la première,
propriétaire de l'absence (`AbsenceVoter::SELF_MANAGE`) pour la seconde.

Calcule côté backend, **jamais déduit côté client**, si la gestion du bloc a déjà été
réellement notifiée (delivery `SENT`) pour au moins un site concerné par cette absence — sert
à décider si l'UI doit poser la question Oui/Non avant suppression.

**Réponse — 200 :**

```json
{
  "blockManagementAlreadyNotified": true,
  "sites": [{ "siteId": 3, "siteName": "CHIREC - Hôpital Delta", "notificationSentAt": "2026-09-01T08:00:00+00:00" }]
}
```

`sites` ne liste que les sites déjà `SENT` — un site encore `SCHEDULED` (jamais envoyé) n'y
figure jamais, puisqu'il sera de toute façon annulé silencieusement à la suppression.

#### `DELETE /api/absences/{id}` et `DELETE /api/absences/mine/{id}` — query param Lot B

Gagnent le query param optionnel `notifyBlockManagementCancellation` (bool, défaut `false`),
pertinent uniquement si `deletion-info` a signalé au moins un site déjà notifié : `true`
déclenche un email `BLOCK_MANAGEMENT_CANCELLATION` pour chaque site réellement `SENT`
(texte : « Je vous informe que mon congé prévu du [...] est annulé. », jamais de mention
laissant entendre que des vacations pourraient être maintenues) ; `false` ou absent
n'envoie rien. Un site encore `SCHEDULED` (jamais envoyé) est **toujours** annulé
silencieusement, indépendamment de ce paramètre.

```
DELETE /api/absences/42?notifyBlockManagementCancellation=true
```

---

### 26.3a-C Communication des absences chirurgiens — Lot C : rattrapage et journal (D-114)

#### `POST /api/planning/absence-communications/backfill/preview`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :** `{ "createdFrom": "2026-09-01" }` — filtre strict sur `Absence.createdAt`
(borne inclusive), jamais sur `dateStart`/`dateEnd`. Interprété comme minuit **Europe/Brussels**
(jamais UTC naïf) puis converti en UTC avant comparaison — voir `docs/decisions.md` D-114 Lot C,
revue finale, pour la justification. Purement en lecture : aucun journal créé, aucune delivery
créée, aucun email dispatché, aucun statut modifié, aucune programmation.

**Réponse — 200 :**

```json
{
  "createdFrom": "2026-09-01",
  "summary": {
    "totalAbsencesAnalyzed": 22, "ignoredOlderAbsences": 14, "eligibleAbsences": 8,
    "noActionAbsences": 1, "roomReleaseEmailsPotential": 5, "blockManagementImmediate": 2,
    "blockManagementScheduled": 3, "alreadyProcessedSites": 4
  },
  "items": [{
    "absenceId": 42, "surgeonId": 7, "surgeonName": "Etienne Willemart",
    "createdAt": "2026-09-03T10:00:00+00:00", "dateStart": "2026-09-10", "dateEnd": "2026-09-15",
    "selectable": true,
    "sites": [{
      "siteId": 3, "siteName": "CHIREC - Hôpital Delta", "futureBlockOccurrenceCount": 2,
      "roomRelease": { "status": "WILL_SEND", "recipientCount": 4, "newOccurrenceCount": 2 },
      "blockManagement": { "status": "WILL_SCHEDULE", "scheduledAt": "2026-09-06T00:00:00+00:00" }
    }]
  }]
}
```

`roomRelease.status` : `WILL_SEND` | `NO_NEW_OCCURRENCE` | `NO_RECIPIENT` | `NO_FUTURE_BLOCK` | `DISABLED`.
`blockManagement.status` : `WILL_SEND_NOW` | `WILL_SCHEDULE` | `ALREADY_PROCESSED` | `DISABLED` | `MISSING_CONFIG` | `ABSENCE_ALREADY_ENDED`
(ce dernier : congé déjà entièrement terminé, jamais de notification rétroactive).
`selectable` : `true` si au moins un site de cette absence produirait un envoi réel —
l'exécution se fait au grain de l'absence complète, jamais par site (voir `docs/decisions.md`
D-114 Lot C pour la justification).

**Erreurs :** `400` si `createdFrom` absent ou invalide.

#### `POST /api/planning/absence-communications/backfill/execute`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON :** `{ "createdFrom": "2026-09-01", "absenceIds": [42, 43] }`

Revalide **tout** côté serveur — ne fait jamais confiance au contenu d'une preview
précédente (une absence a pu être modifiée, supprimée, ou déjà traitée par un autre process
entretemps). Chaque absence est traitée indépendamment ; un échec isolé n'affecte jamais les
absences déjà traitées avec succès dans le même appel.

**Réponse — 200 :**

```json
{
  "createdFrom": "2026-09-01",
  "results": [
    { "absenceId": 42, "status": "PROCESSED", "blockManagementSkippedReason": null, "newCommunicationCount": 2 },
    { "absenceId": 43, "status": "SKIPPED_NOT_FOUND" }
  ]
}
```

`status` par item : `PROCESSED` | `SKIPPED_NOT_FOUND` (absence supprimée entre preview et
execute) | `SKIPPED_BEFORE_CUTOFF` | `SKIPPED_NOT_A_SURGEON` | `ERROR` (avec un champ `error`).

**Erreurs :** `400` si `createdFrom` ou `absenceIds` (liste non vide d'entiers) absent/invalide.

#### `GET /api/planning/absence-communications`

**AuthZ :** `MANAGER` / `ADMIN`

Journal manager en lecture. Filtres : `siteId`, `surgeonId`, `type`
(`ROOM_RELEASE`|`BLOCK_MANAGEMENT_ABSENCE`|`BLOCK_MANAGEMENT_MODIFICATION`|`BLOCK_MANAGEMENT_CANCELLATION`),
`status` (statut global calculé — voir `docs/decisions.md` D-114 Lot C), `periodFrom`/`periodTo`
(`Y-m-d`, chevauchement avec la période de congé snapshotée), `page`, `limit` (défaut 25, max 100).
Tri : `createdAt DESC, id DESC` — le tie-breaker sur `id` garantit une pagination stable même
quand deux communications partagent exactement le même `createdAt` (rattrapage créant
plusieurs lignes très rapprochées).

**Réponse — 200 :**

```json
{
  "items": [{
    "id": 12, "type": "BLOCK_MANAGEMENT_ABSENCE", "revisionNumber": 0,
    "surgeon": { "id": 7, "name": "Etienne Willemart" },
    "site": { "id": 3, "name": "CHIREC - Hôpital Delta" },
    "absenceId": 42, "absenceDateStart": "2026-09-10", "absenceDateEnd": "2026-09-15",
    "createdAt": "2026-09-03T10:00:00+00:00", "globalStatus": "SENT",
    "deliveryCount": 1, "sentCount": 1, "failedCount": 0, "cancelledCount": 0, "scheduledCount": 0
  }],
  "page": 1, "limit": 25, "total": 8
}
```

#### `GET /api/planning/absence-communications/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

Reste entièrement exploitable même si l'`Absence` source a été supprimée (`absenceId: null`
— tout le reste provient des snapshots déjà posés par les Lots A/B, jamais une dépendance à
l'existence de l'Absence).

**Réponse — 200 :** même forme qu'un item de liste, plus :

```json
{
  "subject": "Congé — Dr Etienne Willemart",
  "body": "Bonjour,\n\nJe vous informe...",
  "occurrences": [],
  "replyTo": "etienne@surgicalhub.test",
  "deliveries": [{
    "id": 9, "to": "bloc@example.com", "cc": ["secretariat@example.com"], "status": "SENT",
    "attemptCount": 1, "scheduledAt": null, "sentAt": "2026-09-03T10:05:00+00:00",
    "cancelledAt": null, "lastError": null
  }]
}
```

`replyTo` n'est jamais présent pour `ROOM_RELEASE` (aucun Reply-To pour ce type).

**Erreurs :** `404` si l'id n'existe pas.

---

### 26.3a-D Communication des absences chirurgiens — Lot D « Salles disponibles » (D-114)

Vue native SurgicalHub (pas Google Calendar) des créneaux opératoires `BLOCK` réellement
libérés — indépendante du canal email et de `notifyColleaguesEnabled`. Voir
`docs/decisions.md` D-114 Lot D pour l'architecture, le modèle minimal
(`ReleasedOperatingRoomSlot`, seul statut possible `AVAILABLE`), la non-rétractation, et les
limites documentées (pas de snapshot nom site/chirurgien).

#### `GET /api/planning/available-rooms`

**AuthZ :** `PlanningVoter::PLANNING_MANAGE` (aucun scoping par site pour ce rôle).

**Query params :** `siteId?`, `status?`, `surgeonId?`, `includePast?` (bool, défaut `false`),
`page?` (défaut 1), `limit?` (défaut 25, borné à 100), `dateFrom?`/`dateTo?` (`Y-m-d`, 400 si
malformé), `period?` (`MATIN`/`APRES_MIDI`/`JOURNEE`, 400 si invalide).

**D-194 (Batch 02) — champs et filtre additifs.** Chaque élément porte :
- `source` : `ABSENCE_RELEASE` pour une salle libérée par un chirurgien, `FREE_POST` pour une date de poste libre ;
- `freePost` : `{id, title}` pour une date de poste libre, `null` sinon.

Pour une date de poste libre, `surgeon` vaut `null`. Le filtre `source?` est accepté (`400` si sa valeur est
invalide). Sans filtre `status`, les dates `WITHDRAWN` (retirées d'un poste libre) sont exclues ; on les obtient
avec `status=WITHDRAWN`. Voir §52.

#### `GET /api/me/available-rooms`

**AuthZ :** `ROLE_SURGEON`. Scopé strictement aux sites du chirurgien courant
(`SiteMembership`) — `surgeonId` non disponible sur cet endpoint. **`includePast` n'est
jamais lu côté serveur pour cet endpoint** (revue intégration agenda, 2026-09-07, §9) — même
envoyé explicitement par le client, il est ignoré : le passé n'est jamais visible dans
l'espace chirurgien, contrairement au manager ci-dessus.

**Query params :** `siteId?`, `status?`, `page?`, `limit?`, `dateFrom?`/`dateTo?`, `period?`
(mêmes formats/bornes que l'endpoint manager).

#### `GET /api/me/available-rooms/{id}` (D-161)

**AuthZ :** `ROLE_SURGEON` (403 sinon). Le créneau annoncé par une notification « Salle
opératoire disponible », relu à l'ouverture, avec exactement les mêmes règles de visibilité que
`GET /api/me/available-rooms` : sites du chirurgien, jamais le passé, jamais une salle reprise
par un confrère. Réponse `200` : même forme qu'un élément de la liste (`status`,
`allowedActions`, …). `404` `{"error": {"code": "ROOM_SLOT_UNAVAILABLE"}}` quand le créneau
n'existe pas ou n'est plus visible. La reprise reste revérifiée par `take-over`.

#### `GET /api/me/available-rooms/count`

**AuthZ :** `ROLE_SURGEON`, mêmes scoping/filtres que `GET /api/me/available-rooms`
(`siteId?`, `dateFrom?`, `dateTo?`, `period?`, jamais `includePast`). Compteur seul, jamais la
liste — utilisé par le badge CTA « Salles disponibles (N) » du planning chirurgien, pour
éviter de charger toute la liste seulement pour afficher un nombre (revue intégration agenda,
2026-09-07, §12/§13).

**Réponse — 200 :**

```json
{ "count": 4 }
```

**Réponse — 200 (liste, commune aux deux endpoints de liste) :**

```json
{
  "items": [{
    "id": 42,
    "site": { "id": 3, "name": "Clinique Saint-Luc" },
    "occurrenceDate": "2026-09-14",
    "period": "MATIN",
    "startTime": "08:00",
    "endTime": "13:00",
    "surgeon": { "id": 7, "name": "Dr Étienne Dupont" },
    "status": "AVAILABLE",
    "createdAt": "2026-09-07T09:00:00+00:00"
  }],
  "page": 1,
  "limit": 25,
  "total": 1
}
```

`site`/`surgeon` peuvent être `null` (établissement/utilisateur supprimé après coup —
`ON DELETE SET NULL`, jamais un crash). `startTime`/`endTime` peuvent être `null` (aucun
`ShiftPeriodConfig` actif au moment de la création du slot) : afficher la période seule dans
ce cas.

L'email « Libération de salle » (Lot A) inclut désormais un lien direct vers
`/app/s/planning/salles-disponibles` dans son corps (HTML et texte brut).

### 26.3a-E Reprendre une salle libérée (D-124)

Un chirurgien affilié au site reprend une salle libérée par l'absence d'un confrère. **Une seule
action métier** : réservation du créneau + création d'une nouvelle `Mission` OPEN pour lui,
atomiquement côté serveur. Voir `docs/decisions.md` D-124.

**Champs ajoutés à chaque élément de liste** (`GET /api/planning/available-rooms`,
`GET /api/me/available-rooms`) et à la réponse des deux actions ci-dessous :

```json
{
  "status": "CLAIMED",
  "claimedBy": { "id": 12, "name": "Dr Bruno Martin" },
  "claimedAt": "2026-09-25T10:04:11+02:00",
  "claimedByMe": true,
  "takeoverMission": { "id": 981, "status": "OPEN", "instrumentist": null },
  "allowedActions": { "takeOver": false, "release": true }
}
```

- `status` : `AVAILABLE` | `CLAIMED`. `claimedBy`/`claimedAt`/`takeoverMission` sont `null` tant
  que le créneau est `AVAILABLE`.
- `takeoverMission.instrumentist` : `null` tant que la Mission est à pourvoir.
- `allowedActions` : **seule source des CTA côté frontend** (droit du Voter + état courant).

**Visibilité chirurgien (`GET /api/me/available-rooms`)** : créneaux `AVAILABLE` des sites
auxquels il est affilié + ceux que l'utilisateur courant a lui-même repris. Un créneau repris par
un confrère n'est jamais listé. **BL-138** : une salle qu'il a reprise ou réservée reste listée (et
lisible par `GET /api/me/available-rooms/{id}`) même après le retrait de son affiliation au site,
pour qu'il voie son engagement et puisse en demander l'annulation (D-2) ; les salles encore
libres de ce site ne lui sont plus servies, et rien d'autre du site.
`GET /api/me/available-rooms/count` ne compte que les `AVAILABLE` (sauf `status` explicite).
Le manager voit tous les statuts (« Dr A absent → reprise par Dr B »).

#### `POST /api/available-rooms/{id}/take-over`

**AuthZ :** `ReleasedRoomSlotVoter::TAKE_OVER` — `ROLE_SURGEON` actif, affilié
(`SiteMembership`) au site du créneau, créneau non passé, jamais le chirurgien absent lui-même.
Manager/instrumentiste/non-affilié → 403. Pas de corps.

**Effet (une transaction, verrou pessimiste sur la ligne du créneau) :** `AVAILABLE → CLAIMED`
+ nouvelle `Mission` (`surgeon` = repreneur, même site/date/horaires, `OPEN`, sans
instrumentiste, `planningVersion` = celle de la Mission d'origine si elle existe, sinon `null`).
Audit `MISSION_ADDED_POST_DEPLOY` + `ROOM_SLOT_TAKEN_OVER`. Après commit :
`MissionLifecycleChangedMessage(ROOM_TAKEN_OVER)` (async).

**Réponse — 200 :** l'élément de liste ci-dessus (état après reprise).

**Erreurs — 409** (`error.code`) :

| Code | Cas |
|---|---|
| `ROOM_SLOT_ALREADY_TAKEN` | Un autre chirurgien l'a reprise (course perdue ou page périmée). `error.takenBy = { id, name }`, message « Cette salle vient d'être reprise par Dr X. » |
| `ROOM_SLOT_NOT_AVAILABLE` | Créneau passé, ou chirurgien absent redevenu présent (absence supprimée/réduite). |
| `ROOM_SLOT_SURGEON_CONFLICT` | Le repreneur a déjà une Mission active qui chevauche (hors « double salle » du même site, D-119). `error.conflictMissionId`. |
| `ROOM_SLOT_SURGEON_ABSENT` | Le repreneur est lui-même absent ce jour-là. |
| `ROOM_SLOT_SCHEDULE_UNKNOWN` | Aucun horaire connu (ni snapshot, ni Mission d'origine, ni `ShiftPeriodConfig` actif). |

#### `POST /api/available-rooms/{id}/release`

**AuthZ :** `ReleasedRoomSlotVoter::RELEASE` — créneau `CLAIMED`, non passé, Mission de reprise
`OPEN`/`ASSIGNED`/`CANCELLED` ; le repreneur lui-même ou un manager/admin. Pas de corps.

**Effet :** Mission de reprise annulée via `MissionPostDeployService::cancel()` si
`OPEN`/`ASSIGNED` (instrumentiste détachée, prévenue via `PLANNING_MISSION_CANCELLED`) ;
créneau `CLAIMED → AVAILABLE` ; audit `ROOM_SLOT_REOPENED` (`reason: TAKER_RELEASED`).

**Réponse — 200 :** l'élément de liste (état `AVAILABLE`). **409 `ROOM_SLOT_NOT_RELEASABLE`** si
le créneau n'est plus repris, est passé, ou si sa Mission a déjà démarré.

**Notification `ROOM_TAKEOVER_MISSION_OFFER`** (D-177 : in-app + push + e-mail par défaut, selon
préférences ; e-mail `WHEN_ENABLED`, en complément du push, gabarit
`emails/room_takeover_priority_offer.html.twig` avec l'échéance) : envoyée à l'instrumentiste initialement prévue **seulement si**
`MissionEligibilityService::evaluate()` la juge éligible au moment de l'envoi. Payload :
`{ missionId, roomSlotId, dayLabel, missionDate, startTime, endTime, siteName, periodLabel,
takenByName, originalSurgeonName }` — aucune donnée patient. Deep link : `/app/i/offers`
(claim existant). Les autres instrumentistes éligibles reçoivent `OPEN_MISSION_AVAILABLE` via
`OpenMissionPoolNotifier` (H3, D-129) ; celle qui a reçu l'offre contextuelle en est exclue pour
cet épisode (`PERSONAL_OFFER_SENT`, tracé) — jamais les deux offres à la même personne.

### 26.3a-F Priorité de reprise, historique, demande = reprise (D-177)

Voir `docs/decisions.md` D-177. **Changement de comportement de `take-over`** : la mission de
reprise est publiée dans la même transaction — soit une proposition **exclusive de 48 h** à
l'instrumentiste habituelle (publication `TARGETED` avec `expiresAt`), soit le pool éligible
(publication `POOL`, motif tracé). Le pool n'est plus sollicité immédiatement quand une priorité
court. Audit supplémentaire : `ROOM_TAKEOVER_PRIORITY_OFFERED` ou `ROOM_TAKEOVER_PRIORITY_BYPASSED`
(+ `MISSION_PUBLISHED_TO_POOL.poolOpenedReason`).

**Champ ajouté à chaque élément de `GET /api/planning/available-rooms`** (manager) :

```jsonc
"operational": {
  "state": "PRIORITY_PENDING",          // AVAILABLE | PRIORITY_PENDING | POOL_OPEN | INSTRUMENTIST_CONFIRMED | IN_PROGRESS_OR_DONE | MISSION_CANCELLED | DRAFT
  "priority": {                          // null hors PRIORITY_PENDING
    "publicationId": 99,
    "instrumentist": { "id": 18, "name": "Marie Dupont" },
    "offeredAt": "2026-10-30T09:00:00+00:00",
    "expiresAt": "2026-11-01T09:00:00+00:00",
    "startsBeforeExpiry": false          // Cas D : la mission commence avant l'échéance
  },
  "nextAutomaticAction": { "type": "PRIORITY_EXPIRY", "at": "2026-11-01T09:00:00+00:00" }
}
```

**`targetedOffer` (`MissionListDto` / `MissionDetailDto`)** gagne `priority` (bool), `expiresAt`,
`startsBeforeExpiry`. `allowedActions` manager gagne `lift_priority` quand une priorité court.
Une priorité refusée n'apparaît plus comme `DECLINED` (« à rediffuser ») : la mission est au pool.

#### `GET /api/planning/available-rooms/{id}/history` — nouveau

**AuthZ :** `PlanningVoter::PLANNING_MANAGE` (managers). **Réponse — 200 :**

```jsonc
{ "slotId": 14,
  "current": { /* même forme que operational */ },
  "events": [
    { "key": "absence-64", "at": "…", "type": "ABSENCE_DECLARED", "actor": { "id": 8, "name": "…", "system": false }, "missionId": null, "details": { … } },
    { "key": "audit-1345", "at": "…", "type": "ROOM_TAKEOVER_PRIORITY_OFFERED", "actor": { … }, "missionId": 1300, "details": { /* payload d'audit */ } },
    { "key": "notif-offer-1300-18", "at": "…", "type": "PRIORITY_OFFER_DELIVERY", "details": { "recipientName": "…", "channels": [{ "channel": "PUSH", "status": "SKIPPED", "skipReason": "NO_PUSH_SUBSCRIPTION" }] } },
    { "key": "notif-pool-…", "type": "POOL_SOLICITED", "details": { "recipientCount": 6, "recipients": ["…"] } }
  ] }
```

Chronologique, permanent : absence source, `ROOM_SLOT_*` du créneau, toutes les missions qui lui
ont été rattachées (même annulées / après une nouvelle reprise) et leurs événements (hors
encodage/finance), demande chirurgien d'origine, distribution des notifications. `actor.system`
= action automatique.

#### `POST /api/missions/{id}/lift-priority` — nouveau (Cas D)

**AuthZ :** `MissionVoter::LIFT_PRIORITY` — manager/admin, une priorité de reprise en attente
(sinon 403). Corps `{ "justification": "…" }` obligatoire (≤ 500, sinon **422**). Effet :
priorité close `LIFTED_BY_MANAGER` (`ROOM_TAKEOVER_PRIORITY_ENDED`, justification, auteur),
publication POOL, pool sollicité après commit. **200** : `MissionDetailDto`. **409** si la priorité
vient de prendre fin.

#### `POST /api/missions/{id}/decline-offer` — priorité de reprise

Si la demande refusée est une priorité de reprise : `ROOM_TAKEOVER_PRIORITY_ENDED`
(`endReason: DECLINED`, motif) + **publication POOL immédiate de la même mission**, pool sollicité
sans la personne qui a refusé ; aucune notification aux managers. Demande D-125 ordinaire :
inchangé. `POST /api/missions/{id}/claim` par une autre instrumentiste pendant une priorité :
403 (voter) / 409 (relecture sous verrou).

#### `POST /api/missions/{id}/publish` (POOL) — idempotent

Mission déjà OPEN avec une publication POOL active : **204 sans effet** (aucune publication,
aucun audit, aucune notification). Pendant une priorité de reprise : 409.

#### Demandes chirurgien — `releasedRoomMatch`

Ajouté (demandes `PENDING`, sinon `null`) à `POST/GET /api/surgeon/mission-requests` et
`GET /api/manager/surgeon-mission-requests` :

```jsonc
"releasedRoomMatch": {
  "status": "CERTAIN",                  // NONE | CERTAIN | AMBIGUOUS | ALREADY_TAKEN_OVER
  "certainSlotId": 14,
  "candidates": [{ "slotId": 14, "status": "AVAILABLE", "occurrenceDate": "2026-11-04", "period": "JOURNEE",
                   "startTime": "07:45", "endTime": "18:00", "originalSurgeon": { "id": 8, "name": "Dr Alain Martin" },
                   "coversRequest": true }],
  "takenOver": null                      // la salle déjà reprise par ce chirurgien (ALREADY_TAKEN_OVER)
}
```

#### `POST /api/manager/surgeon-mission-requests/{id}/accept` — `roomSlot`

Corps : `roomSlot` optionnel `{ "decision": "TAKE_OVER", "slotId": 14 }` ou `{ "decision": "NONE",
"justification": "…" }`. La correspondance est relue à l'acceptation :

| Correspondance | Sans `roomSlot` | `TAKE_OVER` | `NONE` |
|---|---|---|---|
| `NONE` | acceptation normale | 409 `ROOM_SLOT_NOT_MATCHING` | acceptation normale |
| `CERTAIN` | **reprise** de la salle certaine | reprise de la salle choisie (candidate) | 409 `ROOM_SLOT_TAKEOVER_REQUIRED` |
| `AMBIGUOUS` | 409 `ROOM_SLOT_DECISION_REQUIRED` | reprise de la salle choisie (candidate) | acceptation normale, justification obligatoire (422), tracée (`roomSlotDecision`) |
| `ALREADY_TAKEN_OVER` | 409 `ROOM_SLOT_REQUEST_ALREADY_TAKEN_OVER` | idem | idem |

Une reprise refuse `dispatch` (409 `ROOM_SLOT_DISPATCH_NOT_ALLOWED`). Reprise : une transaction
(demande puis salle verrouillées) — salle `CLAIMED`, mission aux horaires/type de la demande,
publiée (priorité ou pool), demande `ACCEPTED` + `createdMissionId`,
`SURGEON_MISSION_REQUEST_ACCEPTED.acceptedAsTakeover = true`, `ROOM_SLOT_TAKEN_OVER.surgeonMissionRequestId`.
Course perdue contre une autre reprise : 409 `ROOM_SLOT_ALREADY_TAKEN`, demande toujours `PENDING`.
`extra.releasedRoomMatch` accompagne les 409 de correspondance.

#### Commandes (D-177)

- `app:room-takeover:expire-priorities [--dry-run]` — priorités échues → `EXPIRED` + pool ;
  priorités dont la destinataire est absente → `RECIPIENT_UNAVAILABLE` + pool. Idempotente (cron).
- `app:released-rooms:regularize-takeover --slot=ID --mission=ID [--request=ID] [--execute]` (dry-run sans `--execute`) ; retour arrière : `--rollback` (dry-run) puis `--rollback --execute`
  — régularisation administrative d'une reprise antérieure (dry-run par défaut).

---

### 26.3b Relances congés manager (D-051)

Cible : instrumentistes + chirurgiens actifs uniquement. **Les deux actions envoient
désormais un email individuel par personne sélectionnée, à sa propre adresse — jamais à une
adresse fixe.** Le message de `request-missing` invite le destinataire à encoder lui-même ses
absences dans SurgicalHub (D-051, 4e amendement : l'ancienne procédure de réponse par email est
supprimée).

Chaque email commence par une salutation personnalisée (rendue par le template, jamais par le
texte éditable) : « Bonjour Dr {nom} » pour un chirurgien, « Bonjour {prénom} » pour un
instrumentiste.

**Périodes — différentes selon l'action, calculées côté backend uniquement :**
- `request-missing` → sélection bornée à aujourd'hui → aujourd'hui + 3 mois (qui n'a *rien*
  d'encodé sur cette fenêtre).
- `confirm-encoded` → **tous les congés futurs, sans plafond de 3 mois** (`dateEnd >=
  aujourd'hui` uniquement).

Les deux endpoints `POST` acceptent un `userIds: number[]` optionnel dans le body pour
restreindre l'envoi à une sélection (absent = tout le monde dans le périmètre).

#### `GET /api/planning/absences/missing-preview`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 200 :**

```json
{
  "count": 3,
  "people": [{ "id": 12, "name": "Jean Martin", "email": "...", "role": "SURGEON" }],
  "defaultMessage": "Nous n'avons actuellement aucun congé ou indisponibilité enregistré pour vous…"
}
```

`defaultMessage` (D-051, 4e amendement) : le message par défaut de `request-missing`, source
unique du texte pré-rempli (et modifiable) dans la fenêtre « Demander les congés ». Sans
salutation : celle-ci est rendue par le gabarit, personnalisée par destinataire.

#### `GET /api/planning/absences/encoded-preview`

**AuthZ :** `MANAGER` / `ADMIN`

**Réponse — 200 :**

```json
{
  "count": 2,
  "groups": [{
    "user": { "id": 12, "name": "Jean Martin", "email": "...", "role": "SURGEON" },
    "absences": [{ "dateStart": "2026-09-10", "dateEnd": "2026-09-15", "reason": null }]
  }],
  "defaultMessage": "Voici les congés et indisponibilités actuellement enregistrés pour vous dans SurgicalHub.…"
}
```

`defaultMessage` (D-051, 5e amendement) : le message par défaut de `confirm-encoded`, source
unique du texte pré-rempli (et modifiable) dans la fenêtre « Confirmer les congés encodés ».
Sans salutation ni dates : le gabarit rend la salutation personnalisée et liste les dates sous
le message.

#### `POST /api/planning/absences/request-missing`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON (optionnel) :** `{ "message": "Texte personnalisé", "userIds": [12, 18], "batchId": "uuid" }` — `message` absent ou vide → message par défaut backend, identique au `defaultMessage` de `missing-preview` (aucun congé enregistré sur les trois prochains mois, invitation à encoder ses absences dans l'application, tutoriel en 5 étapes, lien `https://surgicalhub.be`). Le gabarit HTML rend le message en paragraphes, avec les URL cliquables ; la partie texte brut garde les retours à la ligne. `userIds` absent (champ non présent dans un JSON valide) → toutes les personnes sans absence sur la période. `batchId` (H5a, optionnel, 8–64 caractères `[A-Za-z0-9-]`) : identifiant du lot de rappel — une requête rejouée avec le même `batchId` n'envoie rien une seconde fois ; absent → la corrélation de la requête. **Si le body n'est pas un JSON valide → 400**, jamais de fallback silencieux vers "tout le monde".

**Effet (H5a, D-131) :** **un dispatch `ABSENCE_REQUEST_MISSING` par personne sélectionnée**
via `NotificationDispatcher` — un email individuel à sa propre adresse (jamais vers une
adresse fixe), email obligatoire (indépendant des
préférences), sans in-app ni push, tracé (`notification_dispatch`, `outbound_notification`
QUEUED → SENT / FAILED). Enregistre un `UserAuditEvent` (`ABSENCES_REQUEST_SENT`, `targetUser`
null, `payload.count` = nombre d'emails réellement mis en file).

**Réponse — 200 :**

```json
{ "sent": true, "batchId": "…", "count": 3, "notSent": [{ "id": 18, "name": "Jean Martin", "reason": "NO_EMAIL_ADDRESS" }] }
```

`count` = emails mis en file d'envoi (pas « reçus ») ; `notSent` = personnes sélectionnées
dont l'email n'a pas pu être mis en file, avec la raison (`NO_EMAIL_ADDRESS`, `FAILED`).

#### `POST /api/planning/absences/confirm-encoded`

**AuthZ :** `MANAGER` / `ADMIN`

**Body JSON (optionnel) :** `{ "message": "Texte personnalisé", "userIds": [12, 18], "batchId": "uuid" }` — `userIds` absent (champ non présent dans un JSON valide) → toutes les personnes avec au moins une absence future. `message` absent ou vide → message par défaut backend, identique au `defaultMessage` de `encoded-preview` (vérifier les dates, les mettre à jour dans l'application, tutoriel en 4 étapes, lien `https://surgicalhub.be`), rendu en paragraphes avec URL cliquables, suivi de la liste « Vos absences enregistrées ». `batchId` : comme ci-dessus. **Si le body n'est pas un JSON valide → 400**, jamais de fallback silencieux vers "tout le monde".

**Effet (H5a, D-131) :** **un dispatch `ABSENCE_ENCODED_RECAP` par personne sélectionnée**, un
email individuel à sa propre adresse, contenant **les dates de tous ses congés futurs**
(`dateEnd >= aujourd'hui`, sans plafond de 3 mois) — **jamais le motif libre** (D-130 A.5) —
mêmes garanties que `request-missing`. Enregistre un `UserAuditEvent`
(`ABSENCES_CONFIRMATION_SENT`, `payload.count` = nombre d'emails réellement mis en file).

**Réponse — 200 :**

```json
{ "sent": true, "batchId": "…", "count": 2, "notSent": [] }
```

Aucune des deux réponses n'a de champ `recipient` — il y a toujours N destinataires
individuels, jamais une adresse unique.

---

### 26.4 Preview planning

#### `POST /api/planning/preview`

**AuthZ :** `MANAGER` / `ADMIN`

Simule la génération d'un planning sur une plage de dates sans créer de missions.

**Body JSON :**

```json
{
  "from": "2026-03-23",
  "to": "2026-03-27",
  "siteId": 2,
  "surgeonId": null
}
```

| Champ | Requis | Description |
|---|---|---|
| `from` | ✓ | Date de début (`YYYY-MM-DD`) |
| `to` | ✓ | Date de fin (`YYYY-MM-DD`) |
| `siteId` | — | Filtre par site |
| `surgeonId` | — | Filtre par chirurgien |

**Réponse — 200 :** Tableau de `PreviewLine`

```json
[
  {
    "date": "2026-03-23",
    "slotId": 1,
    "surgeonId": 7,
    "surgeonName": "Jean Martin",
    "missionType": "BLOCK",
    "startTime": "08:00:00",
    "endTime": "13:00:00",
    "siteId": 2,
    "siteName": "Delta",
    "instrumentistId": 12,
    "instrumentistName": "Ole Salve",
    "status": "COVERED",
    "existingMissionId": null,
    "existingInstrumentistId": null,
    "existingInstrumentistName": null,
    "freedFrom": false
  }
]
```

**Champs `PreviewLine` :**

| Champ | Type | Description |
|---|---|---|
| `instrumentistId` | `int\|null` | Instrumentiste suggéré (gabarit ou libéré auto) |
| `existingMissionId` | `int\|null` | ID de la mission existante en base (si COVERED/MODIFIED) |
| `existingInstrumentistId` | `int\|null` | Instrumentiste actuellement dans la mission existante (MODIFIED uniquement) |
| `existingInstrumentistName` | `string\|null` | Nom de l'instrumentiste actuel de la mission existante (MODIFIED uniquement) |
| `freedFrom` | `bool` | `true` si l'instrumentiste a été auto-assigné depuis un slot SKIPPED (chirurgien absent) |

**Valeurs `status` :**

| Valeur | Description |
|---|---|
| `COVERED` | Créneau couvert — instrumentiste assigné (gabarit ou libéré auto via `freedFrom`) |
| `UNCOVERED` | Aucun instrumentiste disponible après application des absences et des libérés |
| `MODIFIED` | Mission existante avec un instrumentiste différent du gabarit — `existingInstrumentistName` indique qui est actuellement là |
| `CONFLICT` | Instrumentiste en double-booking détecté (DB ou intra-preview) |
| `SKIPPED` | Chirurgien absent — slot ignoré, instrumentiste marqué comme libéré |

**Règle `freedFrom` :** un instrumentiste est dit "libéré" quand **tous** ses slots du jour sont `SKIPPED`. Il peut alors être auto-assigné à plusieurs créneaux non-chevauchants sur le même jour (ex : AM chez Jérôme + PM chez Samy si son chirurgien est absent toute la journée).

---

### 26.5 Générer le planning

#### `POST /api/planning/generate`

**AuthZ :** `MANAGER` / `ADMIN`

Génère effectivement les missions à partir des templates et de la plage de dates.

**Body JSON :** Même format que `/api/planning/preview`

**Effets backend :**
- Pour chaque slot actif sur la plage : crée ou met à jour une `Mission` (`DRAFT`)
- Applique les absences pour exclure les instrumentistes indisponibles
- Sélectionne l'instrumentiste selon l'algorithme de scoring (historique + spécialité)

**Réponse — 200 :**

```json
{
  "versionId": 2,
  "created": 8,
  "updated": 2,
  "skipped": 1
}
```

**Sémantique de `skipped` :**

| Cas | Comptabilisé dans `skipped` |
|---|---|
| Chirurgien absent (slot SKIPPED) | ✓ |
| Slot avec mission existante déjà couverte (préservée) | ✓ |

> `skipped` ne signifie **pas** que les missions ont été supprimées ou ignorées — les missions existantes sont **préservées**. Le frontend affiche "X mission(s) existantes préservées" si `created === 0 && updated === 0`.

---

### 26.5b Résumé de version

#### `GET /api/planning/versions/{id}`

**AuthZ :** `MANAGER` / `ADMIN`

Retourne l'état courant de toutes les missions de la période+site de la version.

> Important : ce endpoint requête **toutes les missions de la période** (pas seulement celles liées à cette version par FK). Cela évite d'afficher 0 lorsque la génération n'a rien créé car tout était déjà couvert.

**Réponse — 200 :**

```json
{
  "id": 2,
  "versionNumber": 2,
  "status": "DRAFT",
  "periodStart": "2026-04-28",
  "periodEnd": "2026-06-28",
  "generatedAt": "2026-04-29T10:00:00+02:00",
  "deployedAt": null,
  "archivedAt": null,
  "site": { "id": 1, "name": "CHIREC - Hôpital Delta" },
  "generatedBy": { "id": 5, "email": "manager@example.com" },
  "summary": {
    "total": 205,
    "draft": 195,
    "open": 0,
    "assigned": 10,
    "withoutInstrumentist": 12,
    "surgeonCount": 8,
    "instrumentistCount": 6
  }
}
```

**Champs `summary` :**

| Champ | Description |
|---|---|
| `total` | Toutes les missions non-rejetées de la période |
| `draft` | Statut DRAFT — créées, pas encore publiées |
| `open` | Statut OPEN — publiées, disponibles au pool |
| `assigned` | ASSIGNED, SUBMITTED, VALIDATED, CLOSED — avec instrumentiste confirmé |
| `withoutInstrumentist` | DRAFT ou OPEN sans instrumentiste attribué |
| `surgeonCount` | Nombre de chirurgiens distincts |
| `instrumentistCount` | Nombre d'instrumentistes distincts assignés |

---

### 26.6 Déployer le planning

#### `POST /api/planning/deploy`

**AuthZ :** `MANAGER` / `ADMIN`

Publie les missions `DRAFT` de la version selon les règles ci-dessous, puis dispatche la génération des PDFs, les emails et les notifications **de façon asynchrone** via Symfony Messenger.

**Règles de publication des statuts :**

| Mission DRAFT | Condition | Nouveau statut |
|---|---|---|
| Avec instrumentiste assigné | Toujours | `ASSIGNED` |
| Sans instrumentiste + ID dans `selectedUncoveredMissionIds` | Manager a coché | `OPEN` (pool) |
| Sans instrumentiste + ID absent de `selectedUncoveredMissionIds` | Manager a décoché | reste `DRAFT` |

**Body JSON :**

```json
{
  "from": "2026-03-23",
  "to": "2026-03-27",
  "siteId": 2,
  "versionId": 5,
  "selectedUncoveredMissionIds": [101, 102, 103]
}
```

| Champ | Type | Requis | Description |
|---|---|---|---|
| `from` | string (date) | ✓ | Début de période |
| `to` | string (date) | ✓ | Fin de période |
| `siteId` | int \| null | — | Filtre par site (null = tous) |
| `versionId` | int \| null | — | ID de la `PlanningVersion` DRAFT à déployer |
| `selectedUncoveredMissionIds` | int[] | — | IDs des missions sans instrumentiste à publier en pool (défaut `[]`) |

> **Historique** : `sendChangeSummary` a été retiré de cet endpoint (email policy redesign, voir D-058). Le déploiement initial n'envoie plus jamais l'email de récapitulatif de changements — voir "Emails envoyés" ci-dessous.

**Réponse — 200 (immédiate, avant la fin des PDFs) :**

```json
{
  "deploymentId": 7,
  "missionCount": 45,
  "openPoolCount": 3
}
```

| Champ | Description |
|---|---|
| `deploymentId` | ID du `PlanningDeployment` créé (status `PENDING`, puis `DONE`/`FAILED` par le worker) |
| `missionCount` | Total de missions publiées (ASSIGNED + OPEN) |
| `openPoolCount` | Missions publiées en pool (sans instrumentiste, cochées par le manager) |

> **Async** : PDFs, emails, notifications s'exécutent dans le worker Messenger (`PlanningDeployPdfsMessageHandler`). La réponse HTTP retourne immédiatement après le flush DB.
>
> **Idempotence** : si le worker reçoit le même message deux fois (retry Messenger), il vérifie `PlanningDeployment.status == DONE` avant d'agir — aucun double envoi dans ce cas.
>
> **Worker requis** : `php bin/console messenger:consume async`

**Emails envoyés (email policy redesign, D-058) — exactement UN email de déploiement par destinataire :**

| Destinataire | Email | Contenu | Pièce jointe |
|---|---|---|---|
| Instrumentiste | `Planning du {from} au {to}` | Salutation, période, nombre de missions assignées | PDF personnel uniquement |
| Chirurgien | `Planning du {from} au {to}` | Salutation, période, total/couvertes/non couvertes ; si non couvertes > 0, explication non technique | PDF personnel uniquement (**pas** le PDF global) |
| Manager (déployeur) | `Déploiement confirmé — planning {from} au {to}` | Confirmation, missions/assignées/ouvertes | PDF global (site complet) |

Aucun email "récapitulatif de changements" (`planning_change_summary_*`) n'est envoyé lors du déploiement initial — voir §26.6c.

Depuis H3 (D-129), l'email de planning de l'instrumentiste ne contient plus de section « missions
disponibles » (`availableMissions` toujours vide) : les missions publiées en pool sont proposées par
**l'email pool** ci-dessous, une seule fois.

**Pool (H3, D-129) — missions cochées `openUncoveredIds` :** `OpenMissionPoolNotifier` en mode lot
(clé `deployment:{deploymentId}`). Seules les instrumentistes réellement éligibles à **chaque**
mission sont sollicitées ; chacune reçoit **un seul** email (« SurgicalHub — N missions
disponibles » / « Mission disponible le jj/mm/aaaa », template
`emails/open_missions_available.html.twig`) et **un seul** push pour tout le déploiement, listant
uniquement ses missions, plus un élément in-app par mission. Canaux selon préférences
(`OPEN_MISSION_AVAILABLE` : in-app, email et push activés par défaut). Contenu : date, horaires,
période, site, chirurgien, type, lien vers les offres — jamais de donnée patient ni financière.

**Notifications in-app créées par le worker (Batch 15C) :**

Toutes les notifications in-app sont créées via `NotificationEvent` (channel `IN_APP`) et gérées par `NotificationPreferenceResolver`. Les emails et les notifications in-app sont désactivables par préférence utilisateur.

| `eventType` | Destinataire | Payload |
|---|---|---|
| `PLANNING_DEPLOYED_INSTRUMENTIST` | Chaque instrumentiste avec au moins 1 mission | `{ periodLabel, missionCount, deployedAt }` |
| `PLANNING_DEPLOYED_SURGEON` | Chaque chirurgien avec au moins 1 poste | `{ periodLabel, posts[] }` |
| `PLANNING_DEPLOYED_MANAGER` | Le manager qui a déclenché le déploiement | `{ missionCount, assignedCount, openPoolCount, periodLabel }` |
| `OPEN_MISSION_AVAILABLE` | Chaque instrumentiste **éligible à la mission** (H3 : une par mission) | `{ missionId, openMissionIds: [missionId], missionCount: 1, missionDate, startTime, endTime, periodLabel, siteName, surgeonName, cause }` |

**Format d'un élément `posts[]` (payload `PLANNING_DEPLOYED_SURGEON`) :**

```json
{
  "missionId": 101,
  "date": "2026-03-24",
  "dayLabel": "Monday",
  "siteName": "Clinique Alpha",
  "periodLabel": "Matin",
  "covered": false,
  "instrumentistName": null,
  "uncoveredReasonLabel": "Tous les instrumentistes sont absents"
}
```

| Champ | Description |
|---|---|
| `missionId` | ID de la mission |
| `date` | Date au format `Y-m-d` |
| `dayLabel` | Jour en anglais (p. ex. `Monday`) |
| `siteName` | Nom du site opératoire |
| `periodLabel` | `Matin` ou `Après-midi` |
| `covered` | `true` si la mission est `ASSIGNED`, `false` si `OPEN` |
| `instrumentistName` | Nom de l'instrumentiste (null si non couvert) |
| `uncoveredReasonLabel` | Raison heuristique (null si couvert). Valeurs : `Aucun instrumentiste affilié au site`, `Tous les instrumentistes sont absents`, `Tous les instrumentistes ont un conflit`, `Recherche en cours` |

> Ce payload `posts[]` reste **in-app uniquement** depuis le redesign D-058 — l'email chirurgien (`planning_surgeon.html.twig`) n'affiche plus le détail par poste, seulement des compteurs agrégés (total/couvertes/non couvertes). Voir D-058, qui remplace D-053 sur ce point.

---

### 26.6b Diff de version (pré-déploiement)

#### `GET /api/planning/versions/{id}/diff`

**AuthZ :** `MANAGER` / `ADMIN`

Calcule le diff "planning visible" entre la version `{id}` et la version ACTIVE/ARCHIVED la plus récente pour la même période+site. À appeler **avant déploiement** pour prévisualiser ce qui va changer.

**Réponse — 200 :**

```json
{
  "added": [
    {
      "date": "2026-03-24",
      "period": "AM",
      "startAt": "08:00",
      "endAt": "13:00",
      "missionType": "BLOCK",
      "surgeonId": 10,
      "surgeonName": "Jean Dupont",
      "instrumentistId": 20,
      "instrumentistName": "Marie Martin",
      "siteName": "Alpha"
    }
  ],
  "removed": [ ... ],
  "modified": [
    {
      "mission": { ... },
      "changes": {
        "instrumentist": {
          "from": { "id": 20, "name": "Marie Martin" },
          "to":   { "id": 21, "name": "Sophie Bernard" }
        },
        "schedule": {
          "from": { "startAt": "08:00", "endAt": "13:00" },
          "to":   { "startAt": "08:00", "endAt": "12:30" }
        }
      }
    }
  ]
}
```

**Champs comparés (planning visible uniquement) :**
`startAt`, `endAt`, `surgeon`, `site`, `instrumentist`

**Exclus du diff :** statut, notes, champs financiers, metadata.

**Clé de matching** : `siteId_surgeonId_missionType_date_startAt(arrondi 15 min)`.
L'arrondi de 15 min absorbe les micro-décalages (08:00 ↔ 08:07 → même slot) sans masquer les vrais changements (08:00 ↔ 08:30 → clés distinctes → add + remove).

**Si diff vide :** `{ "added": [], "removed": [], "modified": [] }` — premier déploiement ou planning identique.

---

#### `GET /api/planning/versions/{id}/coverage-summary`

**AuthZ :** `MANAGER` / `ADMIN`

Retourne les KPI de couverture de la version (lecture seule, aucune persistance).

**Réponse — 200 :**

```json
{
  "versionId": 12,
  "total": 40,
  "covered": 30,
  "open": 10,
  "cancelled": 2,
  "coveragePercent": 75.0
}
```

**Sémantique :**
- `total` = missions `OPEN + ASSIGNED + SUBMITTED + VALIDATED + CLOSED + IN_PROGRESS`
- `covered` = missions `ASSIGNED + SUBMITTED + VALIDATED + CLOSED + IN_PROGRESS`
- `open` = missions `OPEN` (pool, en attente de prise en charge)
- `cancelled` = missions `CANCELLED` (informatif, exclus de `total`)
- `coveragePercent` = `covered / total × 100` (arrondi 1 décimale) — `null` si `total = 0`

**Réponse — 404 :** version inexistante.

**Notes :**
- Exécute 1 requête `GROUP BY` — aucun `flush`, aucune persistance
- Ajouté en Batch 15F

---

#### `GET /api/planning/versions/{id}/history`

**AuthZ :** `MANAGER` / `ADMIN`

Retourne la timeline chronologique (ASC) de tous les événements d'une version déployée.

**Réponse — 200 :**

```json
[
  {
    "type": "DEPLOYED",
    "occurredAt": "2026-06-01T08:00:00+00:00",
    "deployedById": 5,
    "deployedByName": "Alice Martin",
    "missionCount": 40,
    "openPoolCount": 10
  },
  {
    "type": "MISSION_CLAIMED_FROM_POOL",
    "occurredAt": "2026-06-05T10:30:00+00:00",
    "missionId": 55,
    "actorId": 7,
    "actorName": "Bob Dupont",
    "payload": {}
  }
]
```

**Structure :**
1. Entrée `DEPLOYED` (si `deployedAt` non nul) — dérivée de `PlanningVersion.deployedAt + generatedBy + summaryJson`
2. Entrées `AuditEvent` liées aux missions de la version — triées `createdAt ASC`

**Réponse — 404 :** version inexistante.

**Notes :**
- `PlanningDeployment` n'a pas de FK vers `PlanningVersion` — le déploiement est reconstitué depuis la version elle-même
- 2 requêtes DB au total (find + DQL JOIN)
- Lecture seule — aucun `flush`, aucune persistance
- Ajouté en Batch 15F

---

### 26.6c Mode Modification — édition d'un planning déjà déployé (Batch 15K)

#### `POST /api/planning/versions/{id}/apply-modifications`

**AuthZ :** `MANAGER` / `ADMIN`

> **D-196 Révision 1 (2026-12-08)** — une ligne qui donnerait à un instrumentiste un
> engagement futur en chevauchement (affectation, réaffectation, ajout, changement d'heure ou
> de date) fait échouer tout le lot : `409 INSTRUMENTIST_INCOMPATIBLE`, violation
> `SCHEDULE_CONFLICT`, rien n'est écrit. Auparavant (D-091/D-052) le lot passait et le conflit
> n'était que signalé.

Applique en un seul lot des changements édités (réassignation, libération, annulation,
changement d'horaire/site/type, nouvelle mission) à une `PlanningVersion` **déjà
déployée** — jamais un nouveau cycle `generate`/`deploy`. Mute directement les `Mission`
existantes via `MissionPostDeployService` (D-052/D-056), chaque appel avec `notify:
false` — les notifications unitaires `PLANNING_MISSION_*` (§26.4, L4) ne sont **pas**
déclenchées ligne par ligne ; voir "Notifications" ci-dessous.

**Atomicité (H3, D-129) :** le lot entier s'exécute dans **une seule transaction** — toutes
les lignes, la resynchronisation des alertes de conflit, le diff et la trace
`PLANNING_MODIFICATION_APPLIED` sont validés ensemble ou annulés ensemble. Une ligne refusée
(ex. réassignation à une instrumentiste absente → 4xx) annule **tout** le lot : aucune
mission n'est modifiée, personne n'est notifié, et la trace est un
`PLANNING_MODIFICATION_APPLIED` `FAILED` (`rolledBack: true`). Il n'existe plus d'état
« partiellement appliqué ».

**Body JSON :**

```json
{
  "lines": [
    {
      "date": "2026-09-15",
      "postId": 42,
      "surgeonId": 10,
      "surgeonName": "Jean Dupont",
      "missionType": "BLOCK",
      "startTime": "08:00",
      "endTime": "13:00",
      "siteId": 3,
      "siteName": "CHIREC",
      "instrumentistId": 20,
      "instrumentistName": "Marie Martin",
      "status": "COVERED",
      "existingMissionId": 501,
      "existingInstrumentistId": 19,
      "existingInstrumentistName": "Ancien Instrumentiste",
      "freedFrom": false
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `lines[]` | array | Même forme que `PreviewLineV2` (l'éditeur unifié Génération/Modification, voir `docs/architecture.md` "Éditeur unifié Génération / Modification") |
| `existingMissionId` | int \| null | `null` = nouvelle mission à créer (`MissionPostDeployService::createPostDeploy()`). Sinon, ID de la `Mission` existante à muter. |
| `status` | string | `"SKIPPED"` = annuler la mission (`release()` si `ASSIGNED`, `cancel()` si `OPEN`). Toute autre valeur = pas d'annulation. |
| `instrumentistId` | int \| null | Comparé à l'instrumentiste courant de la mission — `null`→valeur = `assign()`, valeur→`null` = `release()` **sauf si le chirurgien de cette Mission est actuellement absent** (D-112) : dans ce cas la Mission est réconciliée en `CANCELLED` (jamais `OPEN`) via `AbsenceMissionReactionService::reconcileMissionAgainstCurrentAbsences()`, quel que soit le `status` envoyé par le client. valeur→autre valeur = `reassign()`. |
| `date`/`startTime`/`endTime`/`siteId`/`missionType` | — | Comparés à l'état courant ; tout écart sur une mission `OPEN`/`ASSIGNED` déclenche `updateSchedule()`. D-165 : aussi sur une mission `IN_PROGRESS`, pour ses **seules heures du jour** (début jamais reporté après maintenant). |

**D-165 — refus explicites et ordre d'application.** Un changement que le statut de la mission
n'autorise pas répond `409 CONFLICT` (message nommant la mission, son chirurgien, sa date et son
statut) et annule tout le lot — auparavant il était compté « inchangé » sans rien faire :
changement ou retrait d'instrumentiste et annulation hors `OPEN`/`ASSIGNED` (ex. mission « En
cours ») ; horaire/site/type au-delà d'`IN_PROGRESS` ; sur une mission `IN_PROGRESS`, site, type ou
date ; heure de fin ≤ heure de début (tout statut). Les lignes qui donnent un **nouvel**
instrumentiste à une mission existante sont appliquées **après** toutes les autres
(annulations, retraits, horaires), et dans une ligne l'horaire est appliqué avant la nouvelle
affectation : l'éligibilité est toujours évaluée sur les horaires finaux du lot (Dr A raccourci
à 14:00 avant qu'elle soit affectée au Dr B à 14:45).

Une ligne dont l'`existingMissionId` référence une mission déjà mutée ailleurs (ou étrangère à cette version) est **silencieusement ignorée** (pas d'échec du lot entier).

**Réponse — 200 :**

```json
{
  "created": 1, "updated": 2, "cancelled": 1, "released": 0, "unchanged": 3,
  "functionalChanges": 3, "usersNotified": 2, "emailsSent": 2
}
```

`created`/`updated`/`cancelled`/`released`/`unchanged` restent le comptage technique
des mutations (inchangé). `functionalChanges`/`usersNotified`/`emailsSent` (D-090, audit
Planning V2) sont dérivés du diff — le nombre à afficher au manager, jamais le comptage
de mutations : `functionalChanges` = missions ajoutées + supprimées + modifiées dans le
diff (jamais `updatedAt`, l'ordre des tableaux, ou une ligne renvoyée inchangée par le
frontend — le frontend envoie systématiquement **toutes** les lignes du mois, pas
seulement celles éditées). `usersNotified`/`emailsSent` sont toujours égaux : depuis H3
(D-129), ils valent le nombre de personnes **qui recevront** le récapitulatif — l'envoi est
asynchrone, après validation du lot, et ses canaux suivent les préférences de chacun ; le
détail réel par canal se lit dans l'historique des notifications. Le pool sollicité pour les
missions ouvertes par le lot n'est pas compté ici (trace `OPEN_POOL_EVALUATED`).

> **Correctif D-090** : le frontend envoyant toutes les lignes du mois, un bug de fuseau
> horaire (`combineDateTime()` sans Europe/Brussels explicite, voir D-090) faisait
> comparer chaque ligne non éditée dans deux fuseaux différents — `functionalChanges`
> valait alors ~le nombre total de missions du mois, jamais le nombre réel d'éditions
> (symptôme rapporté : "32 modifications" pour 3 éditions). Corrigé ; voir aussi le
> changement de `date`/`startTime`/`endTime` ci-dessus, désormais interprété comme heure
> métier Europe/Brussels de façon garantie, jamais implicitement UTC.

**Réponse — 404 :** `PlanningVersion` inexistante.

**Notifications — après validation du lot uniquement (H3, D-129) :**

Une fois la transaction validée, le service publie **un** message
`PlanningModificationAppliedMessage` (même `correlationId` que la requête). Le worker produit :

1. **Le récapitulatif par personne réellement affectée** — type `PLANNING_CHANGE_SUMMARY`,
   envoyé par `NotificationDispatcher` (in-app / email / push selon les préférences ; email
   activé par défaut), idempotent par lot. Le diff avant/après est indexé par `missionId`
   (`PlanningDiffService::computeDiffByMissionId()`, D-090 — pas la clé composite réservée à
   la comparaison de deux versions différentes, qui ferait apparaître un changement d'horaire
   comme « suppression + ajout »).

   | Destinataire | Condition | Template email |
   |---|---|---|
   | Instrumentiste | Au moins une mission la concernant dans le diff (ajoutée, modifiée, ou dont elle a perdu/gagné l'affectation — y compris la personne retirée d'une mission) | `emails/planning_change_summary_instrumentist.html.twig` |
   | Chirurgien | Au moins une de ses propres interventions dans le diff | `emails/planning_change_summary_surgeon.html.twig` |

   Chaque email liste « Modifications (N) » et joint le PDF planning personnel à jour (§26.6).
   **Jamais de renvoi global** aux personnes non concernées. Diff vide → aucun récapitulatif.
   Le récapitulatif est l'information de la personne retirée d'une mission : elle ne reçoit pas
   en plus un `PLANNING_MISSION_RELEASED` pour le même lot.

2. **Le pool pour les missions que le lot a ouvertes** (instrumentiste retirée par le manager,
   ou nouvelle mission sans instrumentiste) — `OpenMissionPoolNotifier` en mode lot : seules
   les instrumentistes réellement éligibles à **chaque** mission (affiliation ou freelance, pas
   absente, pas de mission qui chevauche), **un seul email et un seul push par personne** pour
   tout le lot, listant uniquement ses missions. La personne retirée d'une mission n'est pas
   sollicitée pour cette mission-là (exclusion de l'épisode, tracée), mais peut l'être pour une
   autre mission du lot.

**Notes :**
- Aucune notification `PLANNING_MISSION_*` unitaire (réservées aux actions post-déploiement
  hors mode Modification, §26.4).
- Lot refusé → rien n'est publié : ni récapitulatif, ni pool.
- Un échec d'envoi pour un destinataire est tracé (historique des notifications,
  `activity_event`) et n'empêche ni les autres destinataires, ni l'autre étape.
- Aucune nouvelle migration.
- Voir D-058 (politique email de déploiement initial), D-129 (pool et atomicité) ;
  `docs/planning-v2-architecture-freeze.md` §L9 pour l'éditeur unifié.

---

### 26.6d Suppression d'un mois généré (Batch 16B)

#### `POST /api/planning/versions/{id}/cancel-all`

**AuthZ :** `MANAGER` / `ADMIN`

"Supprimer ce mois" côté UI — annule en un seul lot toutes les missions annulables
(`ASSIGNED`/`OPEN`) d'une `PlanningVersion` **déjà déployée** (`ACTIVE`). **Jamais une
suppression physique** : l'historique (`AuditEvent`, D-055) et la `PlanningVersion`
elle-même sont conservés — chaque mission passe par la même chaîne post-déploiement
`release()`→`cancel()` qu'une ligne individuelle marquée `SKIPPED` dans
`apply-modifications` (§26.6c). Une version "vidée" (toutes ses missions `CANCELLED`)
reste `ACTIVE` et consultable — ce n'est pas un statut spécial.

Les missions déjà au-delà de `ASSIGNED`/`OPEN` (`SUBMITTED`, `VALIDATED`, `CLOSED`,
`IN_PROGRESS`) ne sont **pas** annulables par cet endpoint — elles ne sont même pas
tentées (évite un comptage trompeur d'une "annulation" qui ne mute rien).

**Body :** aucun (POST sans payload).

**Réponse — 200 :** même forme que `apply-modifications` :
```json
{ "created": 0, "updated": 0, "cancelled": 12, "released": 0, "unchanged": 0 }
```

**Réponse — 400 :** version non `ACTIVE`. Une `DRAFT` a son propre endpoint de
suppression physique (`DELETE /api/planning/versions/{id}`, §26.6 ci-dessus) ; une
`ARCHIVED` est déjà remplacée par une version plus récente, rien à annuler dessus dans
ce flux.

**Réponse — 404 :** version inexistante.

**Notifications :** identiques à `apply-modifications` (même transaction unique, même
message post-commit) — un seul récapitulatif ciblé par personne réellement affectée, calculé
via le même diff avant/après ; aucune mission n'étant ouverte, le pool n'est pas sollicité. Une mission `OPEN`
sans instrumentiste qui est annulée ne produit **aucune entrée de diff** (son
instrumentiste reste `null` avant/après — `PlanningDiffService::detectChanges()` ignore
le statut) : son chirurgien ne reçoit donc rien pour cette mission-là spécifiquement.

---

### 26.6e Renvoi manuel du planning à un utilisateur (D-090, audit Planning V2)

#### `POST /api/planning/versions/{id}/resend/{userId}`

**AuthZ :** `MANAGER` / `ADMIN`

Renvoie à **un seul** utilisateur son planning tel qu'actuellement publié dans cette
version — action manuelle explicite, jamais déclenchée par un redéploiement, **ne
dépend d'aucun diff**. Réutilise exactement le même format que l'email de déploiement
initial (mêmes templates PDF/email, même sujet `Planning du {from} au {to}`, §26.6) —
jamais un format divergent.

**Body :** aucun (POST sans payload).

**Réponse — 200 :**
```json
{ "missionCount": 4, "email": "instrumentiste@example.com", "status": "QUEUED" }
```

`status` (H5a) : statut honnête de l'email au moment de la réponse — `QUEUED` (mis en file ;
l'historique des envois passe à `SENT` quand le relais l'accepte, jamais « reçu »).

**Réponse — 409 :** la version ciblée n'est pas `ACTIVE` — **exclusivement le planning
publié, jamais un brouillon**, refusé structurellement (pas seulement par convention).

**Réponse — 404 :** version ou utilisateur introuvable, ou utilisateur sans rôle
chirurgien/instrumentiste, ou sans email, ou sans mission publiée dans cette version
pour ce rôle.

**Réponse — 502 :** l'email n'a pas pu être mis en file (message contrôlé, jamais un détail
de transport ; la livraison `FAILED` reste consultable dans l'historique des envois).

**Missions incluses :** `ASSIGNED` pour un instrumentiste ; `OPEN` + `ASSIGNED` pour un
chirurgien (même périmètre que l'email de déploiement initial).

**Historique des notifications (H5a, D-131) :** un dispatch `PLANNING_RESENT_MANUAL` via
`NotificationDispatcher` pour le destinataire uniquement — jamais pour personne d'autre :
email **obligatoire** (une action explicite du manager ne dépend pas des préférences), PDF
attaché par référence (`GeneratedDocument`, sha256 dans `outbound_notification.payload
.attachments`), élément in-app (`eventType: "PLANNING_RESENT_MANUAL"`, canal `IN_APP`, payload
`planningVersionId`, `periodFrom`, `periodTo`, `missionCount`, `actorId`, `actorName`) selon ses
préférences, visible dans `GET /api/notifications` (§41.1). Les missions renvoyées sont
enregistrées comme communiquées (`mission_communication`, source `RESEND`) dès qu'un canal l'a
réellement atteinte — jamais si tous les canaux échouent. L'ancien `payload.status` /
`payload.error` du `NotificationEvent` canal EMAIL n'existe plus (le statut vit sur la
livraison).

---

### 26.6f Vérification manuelle des conflits (Lot 6, D-106)

#### `POST /api/planning/versions/{id}/verify-conflicts`

**AuthZ :** `MANAGER` / `ADMIN`

Filet de sécurité manuel, **jamais une régénération** — re-audite l'état courant d'un
`PlanningVersion` déjà `ACTIVE` : instrumentiste/chirurgien actuellement absent mais
toujours affecté, conflit d'horaire (`SCHEDULE_CONFLICT`, même moteur que D-091,
same-site/cross-site/cross-PlanningVersion), instrumentiste devenu inactif, restauration
Lot 4 jamais appliquée. Réutilise exclusivement les services métier existants — voir
docs/architecture.md "Vérification manuelle des conflits" et docs/decisions.md D-106.

Deux catégories de résultat, jamais confondues :
- **fait objectif** (absence en cours, restauration due) → corrigé automatiquement, avec
  les mêmes `AuditEvent`/notifications que le déclenchement normal ;
- **jugement manager** (conflit d'horaire, instrumentiste inactif) → jamais de mutation,
  uniquement une `PlanningAlert` créée/résolue.

**Body :** aucun (POST sans payload).

**Réponse — 200 :**
```json
{
  "checkedMissions": 42,
  "issuesFound": 3,
  "automaticCorrections": 1,
  "alertsCreated": 2,
  "alertsResolved": 1,
  "issues": [
    { "type": "INSTRUMENTIST_ABSENCE", "missionId": 398, "action": "RELEASED_TO_POOL" },
    { "type": "INSTRUMENTIST_CONFLICT", "missionId": 410, "conflictingMissionId": 411, "action": "ALERT_CREATED" }
  ]
}
```

`issues[].type` : `SURGEON_ABSENCE` | `INSTRUMENTIST_ABSENCE` | `FORGOTTEN_RESTORATION` |
`FORGOTTEN_OCCURRENCE_RESTORATION` | `INSTRUMENTIST_INACTIVE` | `SURGEON_CONFLICT` |
`INSTRUMENTIST_CONFLICT`. `issues[].action` : `CANCELLED` | `RELEASED_TO_POOL` |
`RESTORED_ASSIGNED` | `RESTORED_OPEN` | `RESTORED` | `ALERT_CREATED`.

**Idempotent** : un second appel sans mutation entre-temps retourne `issuesFound: 0`.

**Réconciliation des alertes de conflit (D-167)** : en plus de la détection, le scan
réévalue toutes les alertes `SURGEON_CONFLICT` / `INSTRUMENTIST_CONFLICT` actives
(`OPEN`/`ACKNOWLEDGED`) impliquant une mission du périmètre opérationnel de la version
(D-125), quel que soit le statut de la mission (y compris `IN_PROGRESS`) et quel que soit
son côté de la paire. Une alerte dont le conflit a disparu passe à `RESOLVED` (jamais
supprimée) et est comptée dans `alertsResolved`. Deux scans sans changement : `alertsCreated`
et `alertsResolved` à 0, aucune alerte modifiée.

**Réponse — 400 :** la version n'est pas `ACTIVE` (`DRAFT` a son propre chemin de
revalidation au déploiement ; `ARCHIVED` est superseded).

**Réponse — 404 :** version introuvable.

**Notifications/AuditEvent :** aucun événement propre au scan lui-même (pas de
`VERIFY_CONFLICTS_CLICKED`) — chaque mutation réelle qu'il déclenche conserve
exactement les `AuditEvent`/notifications que sa cause normale (absence, restauration)
produit déjà ; un scan sans changement réel ne notifie personne.

---

### 26.7 Instrumentistes suggérés

#### `GET /api/missions/{missionId}/suggested-instrumentists`

**AuthZ :** `MANAGER` / `ADMIN`

Retourne une liste ordonnée d'instrumentistes adaptés à la mission, basée sur l'algorithme de scoring.

**Réponse — 200 :**

```json
[
  {
    "id": 12,
    "name": "Ole Salve",
    "email": "ole@example.com",
    "score": 85,
    "hasHistory": true,
    "specialtyMatch": true
  }
]
```

**Algorithme de scoring :**
- `hasHistory` : l'instrumentiste a déjà travaillé avec ce chirurgien
- `specialtyMatch` : spécialité de l'instrumentiste correspond au type de mission
- `score` : combinaison pondérée des facteurs ci-dessus

---

### 26.8 Spécialités utilisateur

#### `PATCH /api/users/{id}/specialties`

**AuthZ :** `MANAGER` / `ADMIN`

Met à jour les spécialités d'un utilisateur (instrumentiste ou chirurgien).

**Body JSON :**

```json
{ "specialties": ["GENOU", "EPAULE", "RACHIS"] }
```

**Réponse — 204 :** Pas de corps

**Erreurs :** `404` si utilisateur introuvable, `422` si valeurs invalides

---

### 26.8b Email utilisateur (D-063)

#### `PATCH /api/users/{id}/email`

**AuthZ :** `MANAGER` / `ADMIN` (`UserAdministrationVoter::UPDATE_EMAIL` — distinct de
`UserAdministrationVoter::UPDATE`, réservé `ADMIN` seul sur `/api/admin/users/{id}`)

Modifie l'adresse email de connexion d'un instrumentiste ou d'un chirurgien (utilisé
depuis les drawers `/app/m/instrumentists` et `/app/m/surgeons`, endpoint générique
partagé, jamais dupliqué par rôle). Envoie systématiquement deux emails transactionnels
(ancienne et nouvelle adresse), y compris si le compte est suspendu — voir D-063 pour le
détail complet (session JWT, refresh token, risque Google OAuth documentés).

**Body JSON :**

```json
{ "email": "nouvelle.adresse@example.com" }
```

**Réponse — 200 :**

```json
{
  "user": {
    "id": 123,
    "email": "nouvelle.adresse@example.com",
    "firstname": "Prénom",
    "lastname": "Nom",
    "displayName": "Prénom Nom",
    "profilePicturePath": "/uploads/profile-pictures/user-123.jpg"
  },
  "warnings": []
}
```

**Réponse avec échec de mise en file d'un email — 200 :**

```json
{
  "user": { "id": 123, "email": "nouvelle.adresse@example.com" },
  "warnings": [
    {
      "code": "EMAIL_CHANGE_NOTIFICATION_NOT_QUEUED",
      "recipient": "old",
      "message": "The email address was changed, but the notification to the previous address could not be queued."
    }
  ]
}
```

**Erreurs :**

| Code | Cas |
|---|---|
| `400` | `email` manquant/non-string, vide après trim, ou identique à l'adresse actuelle |
| `403` | rôle non autorisé |
| `404` | utilisateur introuvable |
| `409` | adresse déjà utilisée par un autre compte (comparaison insensible à la casse) |
| `422` | format d'adresse invalide (`Assert\Email`) |

Format d'erreur normalisé (§13) — `error.code` parmi `BAD_REQUEST`/`NOT_FOUND`/
`CONFLICT`/`VALIDATION_FAILED`.

**Notes :**
- Un échec de mise en file d'email (Messenger) ne fait jamais échouer la requête —
  la mutation est déjà persistée avant tout dispatch, remontée via `warnings[]`.
- Aucune donnée patient, aucun token ni secret dans les emails envoyés.

---

### 26.9 Sites

#### `GET /api/sites`

**AuthZ :** Tout utilisateur authentifié

Retourne la liste de tous les sites (hôpitaux).

**Réponse — 200 :**

```json
[
  { "id": 1, "name": "Alpha" },
  { "id": 2, "name": "Delta" }
]
```

---

### 26.10 Module Planning V2 — Postes récurrents (Batches 1–9, UI lancée Batch 13)

> **V2 est désormais l'interface planning officielle des managers** (cutover UI, voir
> `docs/decisions.md` D-048) — le menu latéral "Planning" et `/app/m/planning` pointent
> vers V2. **Les endpoints V1 (sections 26.1–26.9 ci-dessus) restent actifs et inchangés**
> — aucune route supprimée, aucun comportement modifié ; seule la navigation manager a
> changé. V2 utilise un modèle centré sur des **postes récurrents de chirurgien**
> (`SurgeonSchedulePost` + `RecurrenceRule`) au lieu de gabarits par parité de semaine.
> Voir `docs/planning-v2-architecture-freeze.md` pour l'architecture complète et la
> stratégie de suppression définitive de V1 (flag par site, critère de sortie — toujours
> non implémentée).
>
> **Récurrences mensuelles non exposées côté UI** (Batch 13) : `monthlyNthWeekday` reste
> un champ valide sur l'API (voir ci-dessous) mais le formulaire de création/édition de
> poste ne propose plus les presets "1ère/2e/3e/4e semaine du mois" — la branche
> d'expansion de récurrence correspondante n'a pas de couverture de test. Toujours
> appelable directement via l'API.

**AuthZ : `MANAGER` / `ADMIN` sur tous les endpoints V2, sans exception.**

#### Entités de configuration (CRUD — Batch 6)

| Ressource | Endpoints |
|---|---|
| Groupes de sites | `GET/POST /api/planning/site-groups`, `GET/PATCH/DELETE /api/planning/site-groups/{id}`, `POST /api/planning/site-groups/{id}/sites`, `DELETE /api/planning/site-groups/{id}/sites/{siteId}` |
| Périodes horaires par site | `GET/POST /api/planning/shift-periods`, `PATCH/DELETE /api/planning/shift-periods/{id}` — `DELETE` désactive (`active=false`), ne supprime jamais |
| Postes chirurgien | `GET/POST /api/planning/surgeon-posts`, `GET/PATCH/DELETE /api/planning/surgeon-posts/{id}` — `DELETE` désactive, ne supprime jamais ; `POST /api/planning/surgeon-posts/recurrence-preview` — aperçu des six prochaines occurrences (D-197) |
| Exceptions d'occurrence | `GET/POST /api/planning/surgeon-posts/{postId}/exceptions`, `PATCH/DELETE /api/planning/exceptions/{id}` — `DELETE` ici est une vraie suppression (métadonnée de planification pure, pas de donnée historique/auditée) |

**D-103 (Lot 3) — `source`/`sourceAbsenceId` sur chaque exception.** `source` :
`"MANAGER"` (défaut, toute exception créée via ces endpoints) ou `"SURGEON_ABSENCE"`
(créée automatiquement par `SurgeonAbsenceOccurrenceImpactService`, jamais via ces
endpoints REST). `sourceAbsenceId` : id de l'`Absence` à l'origine, ou `null`. Ces deux
champs sont en lecture seule ici — les endpoints manager ne permettent jamais de
créer/modifier une exception avec `source = SURGEON_ABSENCE`.

`SurgeonSchedulePost.recurrence` (objet `RecurrenceRule`) :

```json
{ "frequency": "WEEKLY", "interval": 2, "weekdays": [4], "anchorDate": "2024-01-01", "monthWeeks": [],
  "weekPattern": "ALTERNATING", "effectiveWeekPattern": "ALTERNATING",
  "effectiveAnchorDate": "2024-01-01", "effectiveInterval": 2, "referenceDate": "2026-12-24" }
```

Le poste porte aussi `nextOccurrence` (`YYYY-MM-DD` ou `null`) : prochaine occurrence **effective**
à partir d'aujourd'hui (heure de Bruxelles), dans la validité, calculée par `RecurrenceExpander`,
exceptions appliquées (une date annulée est sautée, une date déplacée compte à sa nouvelle date) ;
la liste lit les exceptions de tous les postes en une requête (D-197, Décision 6).

> *Errata (D-195, 2026-12-07)* : le champ `monthlyNthWeekday` n'existe plus depuis
> `Version20260623120000` ; le mensuel utilise `weekdays` + `monthWeeks` (1-5).

**D-197 — `weekPattern` (WEEKLY uniquement)** (remplace la lecture ISO de D-195, BL-123) :

| `weekPattern` | Sens | `interval` / `anchorDate` |
|---|---|---|
| `EVERY_WEEK` | chaque semaine | `interval` = 1 |
| `ALTERNATING` | une semaine sur `interval` (≥ 2), **continue** depuis `anchorDate`, sans rupture au changement d'année | utilisés ; jamais recalés sur la parité ISO |
| `ISO_ODD` / `ISO_EVEN` | lecture seule : lignes encore stockées par D-195 ; appliquées comme `ALTERNATING`, `interval` 2, ancre `2024-01-01` / `2024-01-08` | ancre stockée ignorée |

- Écriture (`POST`/`PATCH .../surgeon-posts`) : `recurrence.weekPattern` est facultatif. Absent
  ou `null` : `interval` 1 → `EVERY_WEEK`, `interval` ≥ 2 → `ALTERNATING` avec l'ancre envoyée
  (un ancien client garde donc son alternance). Toute règle WEEKLY écrite a un mode explicite.
- `400` : `weekPattern` inconnu, `ISO_EVEN` / `ISO_ODD` (refusés depuis D-197), `weekPattern`
  sur une règle `MONTHLY`, `ALTERNATING` avec `interval` < 2, `EVERY_WEEK` avec `interval` ≠ 1.
- Lecture : `weekPattern` = valeur stockée (`null` = poste non classé, alternance depuis
  l'ancre) ; `effectiveWeekPattern` = comportement appliqué (`null` pour `MONTHLY`, jamais ISO) ;
  `effectiveAnchorDate` / `effectiveInterval` = ancre et intervalle réellement appliqués (pour une
  ligne ISO héritée : ceux du preset historique). `referenceDate` (D-197, Décision 6) = date de
  référence de la rotation telle que le manager la lit : l'ancre si elle tombe un jour du poste,
  sinon la prochaine occurrence prévue (même phase, hors date annulée ou déplacée par une
  exception) ; `null` si ce n'est pas une alternance.
- **D-197, Décision 6 — date de référence.** `ALTERNATING` explicite : `anchorDate` est la « Date
  de référence de la rotation », indépendante de `startDate` (antérieure ou postérieure) ; elle
  doit tomber un des `weekdays` (sinon `400` : « La date de référence de la rotation (jeudi
  14/01/2027) doit être un jour où le poste est prévu (vendredi). »). En `PATCH`, une date dans
  la **même phase** que la règle actuelle conserve l'ancre appliquée (l'ancre historique d'un
  poste restauré comprise) : renvoyer `referenceDate` ne re-phase jamais. Une autre phase change
  la rotation du poste seulement ; aucune mission publiée n'est lue ni modifiée.
- Restauration explicite des lignes héritées : commande `app:recurrence:restore-alternation`
  (D-197), jamais automatique ; `app:recurrence:classify-week-pattern` (D-195) est supprimée.

`weekdays` est requis et non vide pour `WEEKLY` comme pour `MONTHLY`.

**`POST /api/planning/surgeon-posts/recurrence-preview`** (D-197, Décision 6 — `PLANNING_MANAGE`,
n'écrit rien) : aperçu du formulaire des postes.

```json
{ "recurrence": { "frequency": "WEEKLY", "interval": 2, "weekdays": [5], "anchorDate": "2027-01-15",
                  "monthWeeks": [], "weekPattern": "ALTERNATING" },
  "startDate": "2027-01-15", "endDate": null, "postId": 12 }
```

`200` : `occurrences` (six au plus : `date`, `exception` `CANCELLED` / `MOVED` / `null`, `movedTo`)
à partir d'aujourd'hui (heure de Bruxelles) dans la validité ; `referenceDate` ; `phaseChanged`
(`postId` donné et alternance : `true` si la date de référence change la phase de la rotation,
`false` sinon ; `null` autrement). La règle est construite et contrôlée exactement comme à
l'enregistrement (mêmes `400`, même conservation de phase). `postId` (facultatif) : poste
modifié (`404` s'il n'existe pas).

#### Alertes (Batch 3–5)

| Endpoint | Description |
|---|---|
| `GET /api/planning/alerts` | Liste filtrable (`status`, `type`, `siteId`, `surgeonId`, `instrumentistId`, `missionStatus`, `from`, `to`) |
| `GET /api/planning/alerts/{id}` | Détail + bloc `actions` (`canAcknowledge`, `canResolve`, `canIgnore`, `canReassign`, `canOpenAsAvailable`, `recommendedAction`) |
| `POST /api/planning/alerts/{id}/acknowledge` | OPEN → ACKNOWLEDGED |
| `POST /api/planning/alerts/{id}/resolve` | OPEN/ACKNOWLEDGED → RESOLVED |
| `POST /api/planning/alerts/{id}/ignore` | OPEN/ACKNOWLEDGED → IGNORED |
| `POST /api/planning/alerts/{id}/reassign` | `{instrumentistId, note?}` — change l'instrumentiste de la mission, résout l'alerte. D-181 : une mission qui a déjà une instrumentiste (`ASSIGNED`, `IN_PROGRESS`, `ENCODING_IN_PROGRESS`) passe par la même opération que `POST /api/missions/reassignments` (statut conservé, encodage protégé, audit, e-mails aux trois personnes ; `note` = commentaire interne) |
| `POST /api/planning/alerts/{id}/open-as-available` | Vide l'instrumentiste, mission → `OPEN`, résout l'alerte |
| `GET /api/planning/alerts/{id}/eligible-instrumentists` | D-102 (Lot 2) — roster complet du site, annoté d'éligibilité (jamais filtré) : `{missionId, policy, candidates: CandidateEligibility[]}`, chaque candidat portant `sites: string[]` en plus (ajouté Batch 12, conservé). Toujours `STRICT_ASSIGNMENT`. Délègue à `evaluateAllCandidates()`/`serializeCandidate()`, plus de logique dupliquée dans `PlanningAlertActionService` |
| `GET /api/planning/v2/eligible-instrumentists` | D-102 (Lot 2, nouveau) — roster éligibilité pour un créneau hypothétique/sans mission persistée (Preview Editor : ligne éditée, bulk-assign, création de mission en Mode Modification). Query : `siteId?`, `date`, `startTime`, `endTime` (requis), `excludeMissionId?`, `policy?`. Réponse : `{policy, candidates: CandidateEligibility[]}`. Délègue à `evaluateRoster()` (4 requêtes DB) |
| `POST /api/planning/v2/eligible-instrumentists` | D-165 — même roster, évalué contre la journée **en cours d'édition**. Body JSON : mêmes champs que la query GET + `proposals[]` (≤ 200) : `{missionId: int\|null, instrumentistId: int\|null, startTime, endTime, date?, surgeonId?, siteId?, cancelled?}` — les autres lignes non enregistrées de l'éditeur ce jour-là. Une mission existante proposée est évaluée à son créneau/instrumentiste **proposé** (sa ligne enregistrée ne compte plus ; `cancelled: true` → ne compte plus du tout) ; une nouvelle ligne avec instrumentiste compte comme une mission. Règle de chevauchement `[début, fin)` : `A.start < B.end && B.start < A.end` (07:45–14:00 et 14:00–18:00 ne se chevauchent pas). Rien n'est écrit ; chaque enregistrement revalide (D-101). |

Chaque alerte porte aussi `autoActionBlockedReason` (D-158) : pour une alerte d'absence
(`SURGEON_ABSENCE`, `REASSIGNMENT_REQUIRED`, `INSTRUMENTIST_ABSENCE`), `MISSION_STARTED`
(mission déjà commencée au moment où l'absence est enregistrée) ou `ACTIVITY_ENCODED`
(interventions, matériel, heures réelles ou activité déclarée sans instrumentiste) explique
pourquoi la mission publiée n'a été ni annulée (chirurgien absent) ni remise au pool
(instrumentiste absente) automatiquement ; `null` sinon. `relatedAbsenceIds` (D-158) liste les
autres absences qui couvrent le même problème : une seule alerte active par (mission, type),
`absence` restant l'absence de référence (ré-attribuée à une absence encore couvrante si la
première est modifiée ou supprimée).

`CandidateEligibility` (forme partagée par les 3 endpoints ci-dessus, D-102) :
`{ id, name, email, eligible, selectable, reasons: string[], unavailability: {type: "ABSENCE", dateStart, dateEnd} | null, conflict: {missionId, siteName, startAt, endAt} | null, sites?: string[] }`
— `eligible` est le fait brut (raisons vides) ; `selectable` est déjà contextualisé sous
la `policy` de la réponse et c'est le seul champ que le frontend doit lire pour
désactiver une option (jamais recalculé côté client).

Statuts : `OPEN`/`ACKNOWLEDGED`/`RESOLVED`/`IGNORED`. Répéter la même transition est
idempotent (200, pas d'erreur — la première résolution gagne). Croiser les deux états
terminaux (`RESOLVED`↔`IGNORED`) ou agir sur un état terminal → `409 CONFLICT`.
Types : `SURGEON_ABSENCE`, `INSTRUMENTIST_ABSENCE`, `REASSIGNMENT_REQUIRED`,
`OCCURRENCE_CANCELLED`, `SURGEON_CONFLICT`, `INSTRUMENTIST_CONFLICT` (déclenchés depuis
D-091 ; ainsi que `INSTRUMENTIST_INACTIVE` (D-106) et `SURGEON_INCOMPATIBILITY` (D-152)).
**D-196 (B01-2)** : `SITE_AFFILIATION_REMOVED` — mission future (non terminée, statut bloquant)
d'une instrumentiste dont l'affiliation au site vient d'être retirée ; `INSTRUMENTIST_INACTIVE`
est aussi levée, pour chacune de ses missions futures, au moment de la suspension du compte
(`POST /api/instrumentists/{id}/suspend`, suspension admin). Jamais d'annulation ni de
désaffectation automatique ; actions `reassign` / `open-as-available` ; notifiées aux managers
opérationnels (`PLANNING_ALERT`). Toute nouvelle affectation sur ce site est refusée
(`NO_SITE_MEMBERSHIP`).
**BL-138** : `SURGEON_UNAFFILIATED` — mission future (non terminée, statut bloquant ; salle réservée
comprise) d'un **chirurgien** dont l'affiliation au site vient d'être retirée
(`DELETE /api/surgeons/{id}/site-memberships/{membershipId}` ou
`DELETE /api/admin/users/{id}/site-memberships/{membershipId}`). Même circuit que
`SITE_AFFILIATION_REMOVED` : une alerte par mission, jamais dupliquée tant qu'elle est ouverte ;
jamais d'annulation ni de désaffectation ; `PLANNING_ALERT` aux managers opérationnels. Actions :
`recommendedAction = REVIEW`, `canReassign` et `canOpenAsAvailable` à `false`, `canResolve` et
`canIgnore` à `true`. `snapshotJson` : `missionId`, `surgeonId`, `surgeonName`, `instrumentistId`,
`siteId`, `siteName`. Toute nouvelle réservation du chirurgien sur ce site est refusée (403).

**Alertes de conflit (D-167)** : une alerte par paire en conflit (mission d'id inférieur qui
porte l'alerte, `conflict.conflictingMissionId`, personne, type) ; une mission en conflit avec
deux autres porte deux alertes. Après chaque enregistrement (`apply-modifications`), chaque
alerte de conflit active impliquant une mission touchée, de l'un ou l'autre côté, est
réévaluée sur l'état enregistré : conflit disparu → `RESOLVED` automatiquement
(`resolvedBy` `null`, `resolutionNote` « Conflit horaire résolu automatiquement après
modification du planning : … ») ; conflit toujours présent, même réduit → l'alerte reste
active et `conflict` reflète les horaires courants. Une alerte `IGNORED` n'est pas recréée tant
que les horaires des deux missions sont inchangés ; une alerte `RESOLVED` n'est jamais
rouverte (un conflit qui réapparaît crée une nouvelle alerte).

#### Génération de planning V2 (Batch 9)

Parallèle complet de `/api/planning/preview|generate` (26.1) et `/api/planning/deploy`
(26.6/26.6b) ci-dessus, mais piloté par mois calendaire + `SurgeonSchedulePost` au lieu
de plage de dates + `PlanningTemplate`.

##### `POST /api/planning/v2/preview`

**Body :**

```json
{ "siteId": 1, "siteGroupId": null, "year": 2026, "month": 9 }
```

Exactement un de `siteId` / `siteGroupId` requis (`400` sinon, dans les deux sens).
`year`/`month` requis. Aucune écriture en base.

**Réponse — 200 :**

```json
{
  "lines": [{
    "date": "2026-09-07", "postId": 12, "surgeonId": 3, "surgeonName": "Dr X",
    "missionType": "BLOCK", "startTime": "08:00", "endTime": "13:00",
    "siteId": 1, "siteName": "Alpha", "instrumentistId": 5, "instrumentistName": "Y",
    "status": "COVERED",
    "existingMissionId": null, "existingInstrumentistId": null, "existingInstrumentistName": null,
    "freedFrom": false,
    "surgeonPhotoPath": "/uploads/profile-pictures/x.jpg", "instrumentistPhotoPath": null
  }],
  "summary": { "total": 8, "covered": 6, "uncovered": 1, "skipped": 1, "conflict": 0, "modified": 0 }
}
```

`status` : `SKIPPED` (chirurgien absent) | `UNCOVERED` | `COVERED` | `MODIFIED` | `CONFLICT`.

`surgeonPhotoPath`/`instrumentistPhotoPath` (D-112) : `User.profilePicturePath` brut
(`null` si aucune photo), à préfixer côté client par `VITE_API_BASE_URL` — même
convention que partout ailleurs (`resolveApiAssetUrl`), jamais résolu côté serveur.
Une ligne `SKIPPED` (chirurgien absent) n'est **jamais** présentée comme affectée dans
le Planning manager (`/`, jamais l'ancienne instrumentiste, jamais "À pourvoir") et
aucune action de libération ne peut la faire repasser en mission OPEN — voir D-112 dans
`docs/decisions.md`.

##### `POST /api/planning/v2/generate`

Même body que preview. Crée une `PlanningVersion` (`DRAFT`) + des `Mission` (`DRAFT`) —
réutilise intégralement le cycle de vie `PlanningVersion`/`Mission` existant, aucune
table V2-spécifique pour les missions. Ne déploie pas, n'envoie aucun PDF.

**Rejet explicite des doublons (`409`)** : si un brouillon (`DRAFT`) non déployé
existe déjà pour exactement le même site/groupe + période, le second appel est rejeté
plutôt que de créer un second brouillon silencieusement. Une fois la version
déployée/archivée, regénérer la même période est autorisé (nouvelle version, numéro
incrémenté — comportement V1 inchangé).

> **CAS D (D-115)** : ce 409 porte désormais l'id du brouillon existant plutôt qu'un
> `{error:{code:'CONFLICT'}}` générique, pour que le frontend propose directement
> « Ouvrir le brouillon » :
> ```json
> { "code": "PLANNING_DRAFT_ALREADY_EXISTS", "message": "...", "versionId": 7 }
> ```
> Chemin de repli uniquement — le parcours normal montre déjà « Brouillon existant »
> avant que le manager n'atteigne `generate()` une seconde fois (voir §26.10bis).

> **Limite connue** : pour une génération par groupe de sites, `PlanningVersion.site`
> vaut `null` (pas de colonne `siteGroupId` sur `PlanningVersion`) — deux groupes
> différents générés pour le même mois partagent le même "bucket" de détection de
> doublon que le cas "tous sites" de V1. Documenté dans le freeze §B/§I, non corrigé.

**Réponse — 200 :**

```json
{ "versionId": 7, "created": 8, "updated": 0, "skipped": 1, "rejectedAssignments": [] }
```

**`rejectedAssignments` (D-101, Batch 15L)** — jamais silencieux : chaque instrumentiste
que le backend a refusé de conserver (envoyé dans `lines[].instrumentistId`, mais
`ABSENT`/`SCHEDULE_CONFLICT`/`INACTIVE`) apparaît ici au lieu de
faire échouer tout l'appel — la ligne correspondante est générée sans instrumentiste
(`UNCOVERED`) :

```json
{
  "versionId": 7, "created": 8, "updated": 0, "skipped": 1,
  "rejectedAssignments": [{
    "missionId": 398, "date": "2026-08-14",
    "requestedInstrumentistId": 19, "requestedInstrumentistName": "Sophie Collette",
    "reasons": ["ABSENT"]
  }]
}
```

Ceci corrige un incident réel : la branche `overrideLines` de
`PlanningGeneratorServiceV2::generate()` réutilisait `instrumentistId` envoyé par le
client sans jamais le revalider côté serveur — un instrumentiste déjà absent au moment
de la génération pouvait ainsi être affecté à une mission sur son propre jour d'absence,
sans qu'aucune `PlanningAlert` ne soit jamais créée. Voir D-101 dans
`docs/decisions.md`.

##### `POST /api/planning/v2/deploy`

**Body :**

```json
{ "planningVersionId": 7 }
```

Réutilise **sans aucune logique V2-spécifique** `PlanningDeploymentService::deploy()` —
le même service que V1 (section 26.6). `from`/`to`/`siteId` sont dérivés automatiquement
de la `PlanningVersion` ciblée.

> **Historique (D-058)** : ce endpoint acceptait auparavant un champ `sendPdf`, transmis
> au paramètre `sendChangeSummary` de `PlanningDeploymentService::deploy()` — en pratique
> toujours `true` par défaut, donc l'email de récapitulatif de changements partait à
> **chaque** déploiement V2. `sendChangeSummary` a été retiré du service partagé ; ce
> comportement n'existe plus. Les PDFs standard par destinataire sont toujours envoyés
> inconditionnellement (un seul email par destinataire, voir §26.6).

**Réponse — 200 :** identique à 26.6 (`deploymentId`, `missionCount`, `openPoolCount`).

> **Correctif appliqué dans ce batch** (affecte V1 et V2 — service partagé) :
> `PlanningDeploymentService::deploy()` appelait `$em->clear(Mission::class)`, mais
> Doctrine ORM 3.x ignore l'argument et vide **tout** l'identity map — la `PlanningVersion`
> activée était détachée avant le `flush()` final et son statut `ACTIVE` n'était jamais
> persisté. Corrigé par un `flush()` immédiatement après l'activation. Trouvé par le
> premier test fonctionnel (EntityManager réel) à exercer ce chemin de code — les tests
> unitaires existants mockaient `EntityManager` et ne pouvaient pas révéler ce bug.

**Réponse — 409 `PLANNING_VERSION_NOT_DRAFT`** (D-198) : la version n'est plus un brouillon (déjà
publiée par un double clic ou par un autre manager, ou archivée). La version est verrouillée pendant le
contrôle : rien n'est modifié, aucun PDF ni e-mail ne repart, aucune version archivée n'est réactivée.
Une version publiée se modifie par `POST /api/planning/versions/{id}/apply-modifications`.

**Réponse — 409 `DRAFT_CONFLICTS`** (D-090, audit Planning V2) :

Avant toute publication, `deploy()` revalide chaque mission `DRAFT` de la version contre
les absences **actuelles** (`PlanningDraftRevalidationService`) — un brouillon n'est
jamais supposé encore valide simplement parce qu'il l'était à la génération. Si au moins
un instrumentiste affecté dans le brouillon est désormais absent, le déploiement entier
est bloqué (aucune mutation, y compris sur les missions non concernées) :

```json
{
  "code": "DRAFT_CONFLICTS",
  "message": "Déploiement bloqué : 1 affectation(s) invalidée(s) par une absence détectée depuis la génération.",
  "conflicts": [
    {
      "missionId": 501, "date": "2026-09-15",
      "siteId": 3, "siteName": "CHIREC",
      "surgeonId": 10, "surgeonName": "Jean Dupont",
      "instrumentistId": 19, "instrumentistName": "Ancien Instrumentiste",
      "reason": "Instrumentiste Ancien Instrumentiste absent le 15/09/2026 — déploiement bloqué."
    }
  ]
}
```

Un chirurgien absent, en revanche, neutralise silencieusement (mais de façon auditée et
notifiée) sa propre mission `DRAFT` — statut `CANCELLED` (réutilisé, jamais un nouveau
statut), instrumentiste éventuel retiré et notifié via le pipeline `MissionLifecycleChangedMessage`
existant — sans bloquer le reste du déploiement : ce cas ne produit jamais de réponse
`DRAFT_CONFLICTS`, la mission est simplement absente du `missionCount` publié. Voir
D-090 (`docs/decisions.md`) pour le détail complet et la cause racine de ces deux
anomalies.

**D-196** — deux compléments :
- un instrumentiste qui n'est pas (ou plus) affilié au site d'une mission `DRAFT` bloque aussi
  le déploiement (`type: "NOT_AFFILIATED"`) : le publier l'engagerait sur ce site ;
- les étapes « archiver / activer / publier » forment une seule transaction ouverte **avant**
  l'activation : les instrumentistes des missions `DRAFT` y sont verrouillés (ordre croissant)
  et les conflits bloquants relus sous ces verrous. Si l'un d'eux est en train d'être engagé
  ailleurs (prise, affectation…), le déploiement attend puis répond `409` sans rien activer ;
  un engagement validé entre-temps est vu et bloque (`CROSS_SITE_CONFLICT`).

**Réponse — 409 `MULTI_ROOM_CONFIRMATION_REQUIRED`** (D-156, vérifiée après les conflits) :
le brouillon contient encore des affectations multi-salles proposées par les postes (même
instrumentiste sur plusieurs missions BLOC simultanées du même chirurgien, même site, même
jour) ni confirmées ni réorganisées. Rien n'est publié.

```json
{
  "code": "MULTI_ROOM_CONFIRMATION_REQUIRED",
  "message": "Déploiement bloqué : 1 affectation(s) multi-salles à confirmer ou à réorganiser.",
  "groups": [{
    "date": "2027-02-03", "instrumentistId": 19, "instrumentistName": "Sophie Collette",
    "surgeonId": 8, "surgeonName": "Arnaud Deltour", "siteId": 1, "siteName": "CHIREC - Hôpital Delta",
    "missionIds": [1244, 1243, 1245], "slots": ["07:45–13:00", "07:45–18:00", "13:00–18:00"],
    "groupKey": "8debe8c7…"
  }]
}
```

Résolution : confirmer le groupe (ligne `multiRoomConfirmedKey` = `multiRoomGroupKey` dans
`PATCH /api/planning/v2/drafts/{id}` ou dans `lines` de `generate`), ou le réorganiser
(autre instrumentiste, mission laissée à pourvoir). Une confirmation ne vaut que pour la
composition et les horaires confirmés : toute modification la rend caduque.

**Conflit `CROSS_SITE_CONFLICT` (D-091, corrigé D-119)** — même revalidation, un second
type de `conflicts[]` : même personne (chirurgien ou instrumentiste) sur deux missions
actives qui se chevauchent dans le temps. Champ additionnel `waivable: boolean` sur chaque
entrée (D-091 follow-up). Règle métier (D-119, 2026-09-13) :
- **Chirurgien**, même site, chevauchement → **jamais** dans `conflicts[]` (« double salle »
  autorisée par construction, quels que soient les instrumentistes — D-035). Seul un
  chirurgien sur des sites **différents** produit une entrée, toujours `waivable: false`.
- **D-156** — **Instrumentiste**, missions **BLOC**, même chirurgien, même site, même date
  locale, chevauchement → **jamais** dans `conflicts[]` : prestation multi-salles légitime
  (une seule présence réelle, aucune dérogation nécessaire).
- **Instrumentiste**, autres cas (chirurgien ou site différent, CONSULTATION), chevauchement → toujours dans `conflicts[]`
  (un instrumentiste ne peut pas être dans deux salles à la fois). `waivable: true`
  uniquement dans la forme étroite même chirurgien + même instrumentiste + même site des
  deux côtés (D-091 follow-up) ; sinon `false`.

> **D-196 Révision 1 (2026-12-08)** — dérogation close : `waivable` vaut toujours `false`,
> chaque paire envoyée à `authorize` revient dans `failed` (« il n'est plus dérogeable »), et une
> dérogation accordée avant n'empêche plus un conflit de bloquer `deploy()`. Les lignes
> existantes sont conservées. Contrat de l'endpoint inchangé (200, `authorized` / `failed`).

**`POST /api/planning/v2/conflicts/authorize`** (D-091 follow-up) — dérogation manager pour
une ou plusieurs paires `waivable: true` en un seul appel :

```json
{ "conflicts": [{ "missionId": 601, "conflictingMissionId": 602 }], "reason": "Double salle validée par le chef de bloc." }
```

Chaque paire est traitée indépendamment (une paire non waivable ou déjà résolue n'empêche
jamais les autres) : `{ "authorized": [{missionId, conflictingMissionId, waiverId}], "failed": [{missionId, conflictingMissionId, reason}] }`.
Ré-dérive toujours l'éligibilité et revérifie le chevauchement réel avant de persister
(`MissionConflictWaiverService::authorize()`, jamais une confiance aveugle dans le payload).
La dérogation est figée sur l'état exact des deux missions au moment de l'autorisation ; tout
changement ultérieur (site, chirurgien, instrumentiste, horaires) sur l'une ou l'autre
l'invalide silencieusement — le conflit redevient bloquant au prochain `deploy()`.

### 26.10bis Réouverture / modification / suppression d'un brouillon Planning V2 (CAS D, D-115)

Un brouillon (`PlanningVersion` `DRAFT` + ses `Mission` `DRAFT`) est un objet persistant dès
`generate()` — jamais reconstruit silencieusement à partir d'un nouveau `preview()`. Voir
D-115 dans `docs/decisions.md` pour la décision d'architecture complète (source de vérité,
gestion des occurrences `SKIPPED`, unicité, divergence de modèle).

##### Ajustements de construction (D-198)

`preview`, `generate`, `drafts/{id}/evaluate` et `PATCH drafts/{id}` acceptent `adjustments` (2 000 au plus, un
par ligne) et `multiRoomConfirmedKeys` (clés de lignes dont l'exception multi-salles D-156 est confirmée) :

```json
{
  "adjustments": [
    { "lineKey": "12_2026-09-07", "action": "MODIFY", "base": { "siteId": 1 }, "changes": { "siteId": 2 } },
    { "lineKey": "add:k3f9", "action": "ADD", "values": { "date": "2026-09-08", "siteId": 1, "surgeonId": 3,
      "missionType": "BLOCK", "startTime": "08:00", "endTime": "13:00", "instrumentistId": null } },
    { "lineKey": "12_2026-09-14", "action": "REMOVE" },
    { "lineKey": "12_2026-09-21", "action": "INCLUDE" }
  ],
  "multiRoomConfirmedKeys": []
}
```

- Champs modifiables : `surgeonId`, `siteId`, `instrumentistId` (`null` = à pourvoir), `startTime`, `endTime`.
- `base` : valeur affichée au manager quand il a modifié le champ. Différente de la valeur actuelle → `BASE_CHANGED`.
- `missionType` : `BLOCK` ou `CONSULTATION`. Un corps mal formé donne `400`.

Champs ajoutés à chaque ligne : `lineKey`, `manual`, `modified`, `removed` (avec `status: "SKIPPED"`), `initial`
(valeurs d'origine) et `issues[]` : `{ code, severity, field, message, current?, relatedLineKey?, relatedMissionId? }`.

| `severity` | Codes |
|---|---|
| `BLOCKING` | `BASE_CHANGED`, `DATE_OUT_OF_PERIOD`, `INVALID_HOURS`, `SITE_OUT_OF_SCOPE`, `SURGEON_INVALID`, `SURGEON_ABSENT`, `SURGEON_CONFLICT`, `DUPLICATE_CONSULTATION`, `INSTRUMENTIST_INVALID`, `INSTRUMENTIST_NOT_AFFILIATED`, `INSTRUMENTIST_ABSENT`, `SURGEON_INCOMPATIBILITY`, `INSTRUMENTIST_CONFLICT`, `INSTRUMENTIST_REFUSED`, `ROOM_ALREADY_RELEASED` |
| `WARNING` | `SURGEON_NOT_AFFILIATED`, `HOURS_OUTSIDE_SITE_PERIODS`, `DOUBLE_ROOM` |
| `INFO` | `FREE_ROOM_SAME_DAY` |

La réponse porte aussi `unresolvedAdjustments[]` (`LINE_NOT_FOUND`, `LINE_LOCKED`, `LINE_NOT_IN_PLANNING`) :
ajustements qui n'ont pas pu être appliqués.

**Réponse — 409 `PLANNING_ADJUSTMENTS_INVALID`** (`generate`, `PATCH`) : rien n'est enregistré.

```json
{ "error": { "code": "PLANNING_ADJUSTMENTS_INVALID", "message": "...",
  "lines": [{ "lineKey": "12_2026-09-07", "date": "2026-09-07", "issues": [] }], "unresolvedAdjustments": [] } }
```

**Réponse — 409 `{ "code": "PREVIEW_EXPIRED" }`** (`generate`) : les données ont changé depuis l'aperçu ; relancer
`preview` avec les mêmes ajustements.

##### `POST /api/planning/v2/drafts/{id}/evaluate` (D-198)

**AuthZ :** `PLANNING_MANAGE` (Voter). Body : `adjustments`, `multiRoomConfirmedKeys`. Même réponse que
`GET /api/planning/v2/drafts/{id}`, ajustements appliqués. **Aucune écriture.**

##### `GET /api/planning/v2/drafts/{id}`

Réouvre un brouillon : recharge ses `Mission` `DRAFT` réelles, réaffectations comprises, en
les combinant à un calcul `preview()` frais pour l'information non persistée (occurrences
`SKIPPED` d'un chirurgien actuellement absent, nouveau Post ajouté au scope depuis).

**AuthZ :** `PLANNING_MANAGE` (Voter).

**Réponse — 200 :**

```json
{
  "version": {
    "id": 7, "status": "DRAFT", "periodStart": "2026-09-01", "periodEnd": "2026-09-30",
    "siteId": 3, "siteName": "CHIREC", "generatedAt": "2026-09-08T09:00:00+02:00"
  },
  "lines": [ /* même forme que 26.4 Preview planning */ ],
  "summary": { /* même forme que 26.4 */ },
  "previewVersion": "sha256:...",
  "divergent": false,
  "generatedAt": "2026-09-08T10:30:00+02:00"
}
```

`divergent: true` signifie qu'un `SurgeonSchedulePost`, une absence ou un `ShiftPeriodConfig`
a changé depuis la génération de ce brouillon (comparaison de `previewHash`, colonne ajoutée
par la migration `Version20260908090000`) — **purement informationnel**, ne bloque jamais la
réouverture et ne remplace rien.

`status: "CONFLICT"` (D-156, recette 2026-10-18) sur une ligne liée à une mission du
brouillon signifie que le déploiement la refuserait en l'état : même contrôle que la
revalidation du déploiement (instrumentiste absent, chevauchement réel, dérogations D-091 et
exception multi-salles D-156 comprises). Affichage seulement : `PATCH` ignore le statut d'une
ligne persistée.

**Réponse — 409 `PLANNING_VERSION_NOT_DRAFT`** : la version n'est plus `DRAFT` (déjà
déployée/archivée).

**Réponse — 400** : brouillon de groupe de sites (`site = null`, limite connue — voir 26.5,
« Limite connue »).

##### `PATCH /api/planning/v2/drafts/{id}`

Enregistre des modifications de lignes directement sur les `Mission` réelles de ce brouillon
— jamais un nouveau `generate()`/`PlanningVersion`. Même corps que `lines` en 26.5
(`overrideLines`).

Depuis D-198, l'éditeur envoie `adjustments` (voir « Ajustements de construction ») ; `lines` reste accepté.
Dans `lines` (ici et dans `generate`), une occurrence `SKIPPED` vaut retrait, sauf absence du chirurgien ou
mission publiée ; une occurrence déjà retirée n'est jamais recréée, seul l'ajustement `INCLUDE` la remet.

**Réponse — 200 :**

```json
{ "created": 1, "updated": 1, "removed": 0, "skipped": 0, "rejectedAssignments": [] }
```

Mêmes règles d'éligibilité que 26.5 (`rejectedAssignments`, jamais une réaffectation
silencieusement invalide conservée). Seules les lignes dont l'instrumentiste **change** sont
revalidées (D-156, recette 2026-10-19) : une ligne renvoyée inchangée est conservée telle
quelle, et un vrai conflit déjà présent reste affiché `CONFLICT` à la réouverture et bloque le
déploiement — il n'est jamais résolu implicitement en retirant l'instrumentiste. `removed` compte les lignes marquées `SKIPPED` sur une
occurrence déjà couverte par une `Mission` persistée — celle-ci est supprimée (jamais annulée
: elle n'aurait jamais dû exister pour cette occurrence).

**Réponse — 409 `PLANNING_VERSION_NOT_DRAFT`** : idem `GET`.

##### `DELETE /api/planning/versions/{id}`

Supprime un brouillon entièrement `DRAFT` — la `PlanningVersion` et ses `Mission`. Ne touche
jamais une mission publiée ni un `SurgeonSchedulePost`. Route V1 orpheline (retirée sans
remplacement V2 par D-079, commit `570a551`) réactivée avec la bonne garde.

**Réponse — 204** si toutes les missions de la version sont encore `DRAFT`.

**Réponse — 409 `PLANNING_VERSION_NOT_DRAFT`** dès qu'une seule mission de la version a
quitté `DRAFT` par un autre chemin (déploiement partiel, modification directe) :

```json
{ "error": { "code": "PLANNING_VERSION_NOT_DRAFT", "message": "This planning version contains published missions and cannot be deleted as a draft." } }
```

---

## 27. Synchronisation missions instrumentiste (polling intelligent V1)

### `GET /api/instrumentist/missions/sync?since=ISO_DATE`

**AuthZ :** `ROLE_INSTRUMENTIST`

**Contexte :** V1 "polling intelligent" — synchronise les missions OPEN/ASSIGNED de
l'instrumentiste connecté sans Mercure/WebSocket (compatible hébergement mutualisé).

**Query params :**

| Param | Type | Requis | Description |
|---|---|---|---|
| `since` | string (ISO 8601) | Non | Ne retourne que les missions créées/modifiées depuis cette date. Absent = premier sync (état complet pertinent). |

**Réponse — 200 :**

```json
{
  "serverTime": "2026-06-12T10:00:00+00:00",
  "changed": true,
  "missions": [
    {
      "id": 42,
      "type": "BLOCK",
      "schedulePrecision": "EXACT",
      "startAt": "2026-06-12T08:00:00+00:00",
      "endAt": "2026-06-12T12:00:00+00:00",
      "status": "OPEN",
      "site": { "id": 1, "name": "Alpha" },
      "allowedActions": ["claim"]
    }
  ],
  "removedMissionIds": [123, 124]
}
```

**Contenu de `missions[]` :**
- Missions `OPEN` éligibles (publication POOL/TARGETED + appartenance site, mêmes règles que `eligibleToMe=true`)
- Missions `ASSIGNED` (et autres statuts pertinents) déjà attribuées à l'utilisateur courant
- Toute mission créée/modifiée depuis `since` qui concerne l'utilisateur (changement de statut pertinent)

**`removedMissionIds[]` :** identifiants de missions précédemment visibles (offres) qui ne sont
plus éligibles pour l'utilisateur (ex : claimées par un autre instrumentiste) — le frontend doit
les retirer de la liste "Offres".

**Règles :**
- `serverTime` est l'horloge serveur — le frontend doit dériver son prochain `since` de cette
  valeur, jamais de l'heure locale.
- Aucune donnée patient n'est jamais incluse (`MissionListDto` uniquement).
- `allowedActions[]` reste la seule source de vérité côté frontend pour les droits.
- Le `claim` reste transactionnel côté `POST /api/missions/{id}/claim`, avec `409` si déjà prise —
  cet endpoint de sync ne fait que refléter l'état serveur.

**Erreurs :**
- `422` si `since` est fourni mais n'est pas un ISO 8601 valide

---

## 28. Module Administration (ROLE_ADMIN)

> Tous les endpoints ci-dessous requièrent `ROLE_ADMIN`. Tout autre rôle reçoit `403 Forbidden`.

---

### 28.1 Liste des utilisateurs

```
GET /api/admin/users
```

**Query params :**

| Paramètre | Type    | Description |
|-----------|---------|-------------|
| `search`  | string  | Filtre sur email, prénom, nom (insensible à la casse) |
| `role`    | string  | `ROLE_INSTRUMENTIST` \| `ROLE_SURGEON` \| `ROLE_MANAGER` \| `ROLE_ADMIN` |
| `active`  | bool    | `true` / `false` / absent = tous |
| `siteId`  | integer | ID du site (filtre par appartenance) |

**Réponse 200 :**

```json
{
  "items": [
    {
      "id": 1,
      "email": "alice@example.com",
      "firstname": "Alice",
      "lastname": "Dupont",
      "displayName": "Alice Dupont",
      "role": "INSTRUMENTIST",
      "active": true,
      "invitationStatus": "used",
      "sites": [{ "id": 1, "name": "CHU Liège" }]
    }
  ],
  "total": 1
}
```

**`invitationStatus` possibles :** `used` | `pending` | `expired` | `email_not_sent` | `none`

---

### 28.2 Détail utilisateur

```
GET /api/admin/users/{id}
```

**Réponse 200 :**

```json
{
  "id": 1,
  "email": "alice@example.com",
  "firstname": "Alice",
  "lastname": "Dupont",
  "phone": "+32 470 12 34 56",
  "displayName": "Alice Dupont",
  "role": "INSTRUMENTIST",
  "active": true,
  "invitationStatus": "used",
  "invitationExpiresAt": null,
  "invitationLastSentAt": "2026-06-01T10:00:00+00:00",
  "siteMemberships": [
    { "id": 12, "site": { "id": 1, "name": "CHU Liège" }, "siteRole": "INSTRUMENTIST" }
  ]
}
```

**Erreurs :** `404` si l'utilisateur n'existe pas.

---

### 28.3 Créer un utilisateur

```
POST /api/admin/users
```

**Body :**

```json
{
  "email": "bob@example.com",
  "firstname": "Bob",
  "lastname": "Martin",
  "phone": "+32 470 00 00 00",
  "role": "ROLE_INSTRUMENTIST",
  "siteIds": [1, 2]
}
```

**Champs :** `role` ∈ `ROLE_INSTRUMENTIST` | `ROLE_SURGEON` | `ROLE_MANAGER`.

**Règle d'affiliation aux sites (D-049)** — `siteIds` n'a **pas** de minimum statique : le nombre
de sites obligatoire dépend du rôle choisi, vérifié côté `UserAdministrationService::createUser()` :

| Rôle | Site obligatoire |
|---|---|
| `ROLE_INSTRUMENTIST` | Oui (≥1) |
| `ROLE_SURGEON` | Oui (≥1) |
| `ROLE_MANAGER` | Non (`siteIds` peut être `[]`) |

(`ROLE_ADMIN` n'est pas créable via cet endpoint — uniquement via les commandes console
`app:user:create`/`app:create-dev-user` — mais suit la même règle "non obligatoire" si jamais
exposé ici.)

**Réponse 201 :**

```json
{
  "user": { /* AdminUserDetail */ },
  "warnings": []
}
```

Un `warning` `INVITATION_EMAIL_NOT_SENT` apparaît si l'email n'a pas pu être mis en file.
L'utilisateur est créé dans tous les cas.

**Erreurs :** `409` si l'email est déjà utilisé, `404` si un `siteId` est invalide, `400` si le
rôle requiert un site et qu'aucun `siteId` n'est fourni, `422` si validation échoue.

---

### 28.4 Modifier les champs d'identité

```
PATCH /api/admin/users/{id}
```

**Body (partiel) :**

```json
{ "firstname": "Bobby", "lastname": "Martin", "phone": "" }
```

Seuls `firstname`, `lastname`, `phone` sont modifiables. Une chaîne vide `""` met le champ à null.

**Réponse 200 :** `AdminUserDetail`

---

### 28.5 Suspendre un utilisateur

```
POST /api/admin/users/{id}/suspend
```

Idempotent : si déjà suspendu, retourne simplement l'état actuel sans relancer d'audit.

**Réponse 200 :**

```json
{ "id": 1, "active": false }
```

---

### 28.6 Réactiver un utilisateur

```
POST /api/admin/users/{id}/activate
```

Idempotent : si déjà actif, no-op.

**Réponse 200 :**

```json
{ "id": 1, "active": true }
```

---

### 28.7 Changer le rôle

```
POST /api/admin/users/{id}/change-role
```

**Body :**

```json
{ "newRole": "ROLE_SURGEON" }
```

**Règles :**
- `newRole` ∈ `ROLE_INSTRUMENTIST` | `ROLE_SURGEON` | `ROLE_MANAGER` | `ROLE_ADMIN`
  (`ROLE_ADMIN` accepté depuis le lot audit PWA/mobile/admin du 2026-07-29 — refusé
  auparavant comme "invalid role", sans procédure contrôlée pour promouvoir un compte
  existant en administrateur autrement qu'une édition SQL manuelle).
- L'admin ne peut pas changer son propre rôle (`400`).
- Si `newRole` est `ROLE_INSTRUMENTIST` ou `ROLE_SURGEON` et que l'utilisateur cible n'a aucune
  `SiteMembership`, le changement est refusé (`400`) — ces rôles requièrent toujours au moins un
  site (D-049). Aucune restriction si `newRole` est `ROLE_MANAGER` ou `ROLE_ADMIN`.
- Met également à jour le `siteRole` de toutes les `SiteMembership` existantes — sauf si
  `newRole = ROLE_ADMIN`, qui n'a pas de `siteRole` canonique : les affiliations existantes
  sont conservées telles quelles (ni supprimées, ni relabellisées).
- `setRoles()` s'applique à l'entité `$target` déjà managée par Doctrine — un `UPDATE` au
  flush, jamais un `INSERT` : aucun doublon de compte possible.

**Réponse 200 :** `AdminUserDetail`

**Procédure contrôlée pour promouvoir `samy.ftaita89@gmail.com` en `ROLE_ADMIN`**
(préparée, **non exécutée** en production — révisée post-rapport, 2026-07-29). Deux
chemins équivalents existent désormais (même logique métier,
`UserAdministrationService::changeRole()`) ; la commande console est recommandée pour
un déploiement (pas de migration applicative générale contenant l'email en dur,
recherche insensible à la casse, idempotente, sans JWT à manipuler) :

**A. Commande console (recommandée)** — voir `App\Command\PromoteUserToAdminCommand`,
couverte par `tests/Unit/Command/PromoteUserToAdminCommandTest.php` :
```bash
docker exec surgicalhub-php php bin/console app:user:promote-to-admin \
  samy.ftaita89@gmail.com admin@surgicalhub.be --env=prod
```
- `email` : compte cible, recherche insensible à la casse (`findOneByEmailInsensitive`),
  échoue clairement si le compte n'existe pas (jamais de création).
- `actorEmail` : un compte **déjà** `ROLE_ADMIN` existant — l'auteur audité de l'action ;
  refusé si ce compte n'est pas admin ou s'il est identique à la cible.
- Idempotente : si la cible est déjà `ROLE_ADMIN`, la commande le signale et ne fait rien
  (pas de second `UserAuditEvent`).
- Préserve les `SiteMembership` existantes et toutes les autres données du compte.

**B. Via l'API (équivalent manuel)** :
1. Vérifier l'état réel du compte —
   `SELECT id, email, roles, is_active, password IS NOT NULL AS activated FROM user WHERE email = 'samy.ftaita89@gmail.com';`
2. Se connecter en tant qu'admin existant, récupérer son JWT (`POST /api/auth/login`).
3. Récupérer l'`id` de l'utilisateur cible (`GET /api/admin/users?search=samy.ftaita89@gmail.com`).
4. `POST /api/admin/users/{id}/change-role` avec `{ "newRole": "ROLE_ADMIN" }`.

Dans les deux cas, vérifier ensuite `UserAuditEvent` (`GET /app/admin/audit`) pour
confirmer la traçabilité — voir
`tests/Functional/AdminUserControllerChangeRoleAndResendInvitationTest.php` pour la
couverture du chemin API.

---

### 28.8 Renvoyer l'invitation

```
POST /api/admin/users/{id}/resend-invitation
```

**Règles :** Impossible si le compte est déjà activé (password ≠ null → `409`).
Régénère le token et repart pour 48 h.

**Anti-spam :** un renvoi moins de 60 secondes après le précédent
(`User.invitationLastSentAt`) est refusé (`409`) — absent initialement, un admin
pouvait renvoyer en boucle, invalidant le token précédent avant que l'instrumentiste
ait pu l'utiliser.

**Concurrence (révisé, revue post-rapport 2026-07-29) :** le contrôle "déjà activé" +
le cooldown tournent sous verrou pessimiste MySQL (`SELECT ... FOR UPDATE`, transaction
courte via `EntityManager::wrapInTransaction()` + `lock(..., LockMode::PESSIMISTIC_WRITE)`)
— un simple contrôle applicatif check-then-act aurait laissé une fenêtre de course où
deux requêtes simultanées passent toutes deux le contrôle avant qu'aucune n'ait écrit
(deux tokens générés, deux emails dispatchés, `invitationLastSentAt` écrasé deux fois).
Le verrou est relâché (commit) **avant** l'envoi de l'email — l'I/O lente ne retient
jamais un verrou de ligne. Preuve d'intégration réelle (deux connexions MySQL
indépendantes) : `tests/Functional/ResendInvitationConcurrencyTest.php`.

**Sémantique exacte de `invitationLastSentAt` (précisée, revue post-rapport
2026-07-29) :** ce champ horodate un **dispatch réussi vers Messenger**
(`EmailService::sendTemplatedEmail` → transport asynchrone, voir §4 de
`docs/production.md`), **pas une livraison SMTP confirmée**. L'envoi réel a lieu plus
tard, hors de cette requête HTTP, et peut encore échouer sans que ce champ le reflète.
Il ne sert que de checkpoint anti-spam et d'indication "dernier envoi" côté UI admin —
jamais de preuve de réception par l'instrumentiste. Si l'appel à
`sendTemplatedEmail()` lui-même échoue (ex. transport indisponible), le token est tout
de même régénéré et persisté (l'admin peut simplement relancer) ; l'échec est
journalisé (`warning`) mais ne fait pas échouer la requête HTTP — même politique que
`POST /api/admin/users` (création). `invitationLastSentAt` n'est alors pas mis à jour,
donc un échec de dispatch ne bloque jamais un nouvel essai immédiat via le cooldown.

**Réponse 200 :**

```json
{
  "id": 1,
  "invitationStatus": "pending",
  "invitationExpiresAt": "2026-06-18T10:00:00+00:00",
  "invitationLastSentAt": "2026-06-16T10:00:00+00:00"
}
```

---

### 28.9 Ajouter une affiliation site

```
POST /api/admin/users/{id}/site-memberships
```

**Body :**

```json
{ "siteId": 3 }
```

**Erreurs :** `404` si site inconnu, `409` si affiliation déjà existante.

**Réponse 201 :**

```json
{
  "id": 15,
  "site": { "id": 3, "name": "CHR Namur" },
  "siteRole": "INSTRUMENTIST"
}
```

---

### 28.10 Retirer une affiliation site

```
DELETE /api/admin/users/{id}/site-memberships/{membershipId}
```

**Erreurs :** `404` si le membership n'appartient pas à l'utilisateur ; `409` si l'utilisateur est
`ROLE_INSTRUMENTIST` ou `ROLE_SURGEON` et que c'est sa **dernière** affiliation (ces rôles
requièrent toujours au moins un site, D-049). Aucune restriction pour `ROLE_MANAGER`/`ROLE_ADMIN`.

**Réponse 200 :**

```json
{ "id": 15, "deleted": true }
```

---

### 28.11 Liste des invitations

```
GET /api/admin/invitations
```

**Query params :**

| Paramètre | Type            | Description |
|-----------|-----------------|-------------|
| `status`  | string (répété) | Filtrer par `pending` \| `expired` \| `used` \| `email_not_sent` \| `none` |

Exemple : `?status[]=pending&status[]=expired`

**Réponse 200 :**

```json
{
  "items": [
    {
      "id": 1,
      "email": "charlie@example.com",
      "displayName": "Charlie",
      "role": "INSTRUMENTIST",
      "active": true,
      "invitationStatus": "pending",
      "invitationExpiresAt": "2026-06-18T10:00:00+00:00",
      "invitationLastSentAt": "2026-06-16T10:00:00+00:00"
    }
  ],
  "total": 1
}
```

---

### 28.12 Journal d'audit

```
GET /api/admin/audit
```

**Query params :**

| Paramètre      | Type    | Description |
|----------------|---------|-------------|
| `from`         | ISO8601 | Depuis (inclusif) |
| `to`           | ISO8601 | Jusqu'au (inclusif) |
| `targetUserId` | integer | Filtrer par utilisateur cible |
| `eventType`    | string  | Voir liste ci-dessous |
| `limit`        | integer | Max 500, défaut 200 |
| `offset`       | integer | Pagination |

**`eventType` possibles :** `USER_CREATED` | `USER_INVITATION_SENT` | `USER_INVITATION_RESENT` |
`USER_INVITATION_COMPLETED` | `USER_SUSPENDED` | `USER_REACTIVATED` | `USER_ROLE_CHANGED` |
`USER_SITE_ADDED` | `USER_SITE_REMOVED`

**Réponse 200 :**

```json
{
  "items": [
    {
      "id": 1,
      "eventType": "USER_CREATED",
      "description": "Utilisateur créé avec le rôle ROLE_INSTRUMENTIST",
      "payload": { "role": "ROLE_INSTRUMENTIST" },
      "createdAt": "2026-06-16T10:00:00+00:00",
      "actor": { "id": 10, "email": "admin@example.com", "displayName": "Admin" },
      "targetUser": { "id": 1, "email": "alice@example.com", "displayName": "Alice Dupont" }
    }
  ],
  "total": 1,
  "limit": 200,
  "offset": 0
}
```

**Note :** `targetUser` peut être `null` si l'utilisateur a été supprimé (ON DELETE SET NULL).

---

### 28.13 Historique des notifications sortantes (D-084)

Trace persistante de tous les Push et emails envoyés (snapshot du contenu exact,
tentatives de transport, statut honnête). Voir D-084 pour le modèle complet.
`SENT` signifie uniquement « accepté par le fournisseur/transport » — jamais que le
destinataire a lu le message.

```
GET /api/admin/outbound-notifications
GET /api/admin/outbound-notifications/{id}
```

**AuthZ :** `ROLE_ADMIN` uniquement (`OutboundNotificationVoter`) — `MANAGER` et les
autres rôles reçoivent 403.

**Query params (liste) :**

| Paramètre          | Type    | Description |
|---------------------|---------|-------------|
| `from`              | ISO8601 | Depuis (inclusif) |
| `to`                | ISO8601 | Jusqu'au (inclusif) |
| `recipientUserId`   | integer | Filtrer par destinataire |
| `channel`           | string  | `PUSH` \| `EMAIL` \| `IN_APP` (H2, D-128) |
| `notificationType`  | string  | ex : `ENCODING_REMINDER_D1` |
| `status`            | string  | `QUEUED` \| `SENT` \| `FAILED` \| `SKIPPED` |
| `missionId`         | integer | Filtrer par mission liée |
| `search`            | string  | Email/prénom/nom du destinataire, sujet, titre, corps texte, type |
| `page`              | integer | Défaut 1 |
| `limit`             | integer | Défaut 25, max 100 |

**Réponse 200 (liste) :**

```json
{
  "items": [
    {
      "id": 123,
      "createdAt": "2026-07-26T08:05:00+02:00",
      "recipient": { "id": 12, "name": "Jane Doe", "email": "jane@example.com" },
      "channel": "PUSH",
      "notificationType": "ENCODING_REMINDER_D1",
      "status": "SENT",
      "title": "Encodage à finaliser",
      "subject": null,
      "missionId": 690,
      "attemptCount": 1,
      "fallback": false,
      "skipReason": null,
      "correlationId": "01a105b6-12f5-7b61-a5ee-9ad5c0900852",
      "grouped": false
    }
  ],
  "page": 1,
  "limit": 25,
  "total": 140
}
```

**Réponse 200 (détail) :** tous les champs ci-dessus, plus `bodyText`, `bodyHtml`,
`payload` (nettoyé, liste blanche `missionId`/`planningVersionId`/`url`/`notificationType`),
`planningVersionId`, `queuedAt`, `sentAt`, `failedAt`, `failureCode`, `failureMessage`,
`fallbackOfId`, `fallbackReason` (`NO_SUBSCRIPTION` \| `EXPIRED` \| `ALL_FAILED` \|
`PUSH_DISABLED`), et `attempts` (chronologie : `attemptNumber`, `startedAt`, `finishedAt`,
`success`, `statusCode`, `reason`, `provider`), `notificationEventId` et
`notificationEventSeenAt` (ligne `IN_APP` : élément du flux in-app créé et, s'il a été vu,
quand).

**H2 (D-128) — champs ajoutés (additifs, rétrocompatibles) :** chaque canal d'une notification
passée par `NotificationDispatcher` a sa propre ligne, y compris `IN_APP` et y compris un canal
non utilisé (`status: SKIPPED`). `skipReason` explique alors pourquoi :
`DISABLED_BY_PREFERENCE` \| `NO_PUSH_SUBSCRIPTION` \| `NO_EMAIL_ADDRESS` \| `COVERED_BY_PUSH` \|
`NOT_APPLICABLE` (`null` sinon). `correlationId` relie la ligne à l'opération (journal
`activity_event`) ; `grouped` vaut `true` pour un email/push groupé d'une opération par lot
(un seul envoi pour plusieurs dispatchs).

**Jamais dans la réponse :** endpoint Push complet, `p256dh`, `auth`, JWT, clé VAPID,
secret SMTP, mot de passe, donnée patient.

---

## 29. Authentification — login, refresh, logout, « Rester connecté sur cet appareil »

**AuthZ :** `PUBLIC_ACCESS` pour les endpoints ci-dessous. `refresh` et `logout` sont hors de tout
firewall JWT (D-157) : un en-tête `Authorization` éventuellement envoyé est ignoré ; le client ne
doit pas en envoyer sur `/api/auth/*`.

### `POST /api/auth/login`

```json
{ "email": "user@example.com", "password": "...", "rememberMe": false, "deviceTokens": ["<jeton>"] }
```

`deviceTokens` (optionnel, 5 au plus) : jetons d'appareil reçus lors de connexions précédentes (D-199). Un jeton
invalide ou d'un autre compte est ignoré.

`rememberMe` est optionnel ; absent ou omis, il est traité comme `false` (rétrocompatible avec les clients existants).

**Réponse — 200 :**

```json
{ "token": "<jwt access token>", "refresh_token": "<refresh token>", "device_token": "<jeton d'appareil>" }
```

**Trop de tentatives — 429** (D-199), identique que le compte existe ou non, avec l'en-tête `Retry-After` :

```json
{ "code": "TOO_MANY_ATTEMPTS", "message": "Trop de tentatives. Réessayez dans 30 secondes.", "retryAfter": 30 }
```

Le même `429` répond à une adresse qui présente trop de jetons invalides sur `/api/auth/google`,
`GET /api/invitations/{token}` et `POST /api/invitations/complete`. Un jeton valide n'est jamais refusé.

Le login ouvre une **session d'appareil** (D-157). Fenêtre d'inactivité du refresh token, prolongée à
chaque refresh :

| `rememberMe` | Fenêtre glissante |
|---|---|
| `false` (ou absent) | 1 jour sans utilisation (86400 s) |
| `true` | 30 jours sans utilisation (2592000 s) |

L'access token (JWT) a une durée de vie fixe de 1h, indépendante de `rememberMe`.

**Compte suspendu** (`login` et `google`) : `401 { "code": "ACCOUNT_SUSPENDED", "message": "Votre compte est actuellement suspendu…" }`, uniquement quand les
identifiants sont corrects. Mot de passe faux ou compte inconnu : `401` générique inchangé, identique que le compte soit suspendu ou non.
La suspension révoque les sessions ouvertes : leur requête suivante répond `401`.

### `POST /api/auth/password/forgot` (D-200)

`{ "email": "user@example.com" }` → toujours `202 { "message": "Si un compte actif correspond…" }`. `422` si l'adresse
est mal écrite, `429` si une même adresse IP demande trop de liens.

### `POST /api/auth/password/reset` (D-200)

`{ "token": "<après # dans le lien>", "password": "…" }` → `200`. `422` si le mot de passe a moins de 8 caractères ou si le
lien n'est plus valable (expiré, déjà utilisé, compte suspendu). Ferme toutes les sessions du compte.

### `POST /api/me/password` (D-200)

**AuthZ :** personne connectée. `{ "currentPassword": "…", "password": "…", "rememberMe": true }` →
`200 { "token": "…", "refresh_token": "…" }` : nouvelle session de cet appareil, toutes les autres sont fermées. `422` si
le mot de passe actuel est faux, `429` après 5 erreurs.

### `POST /api/auth/google`

Même contrat que `/api/auth/login` : accepte un champ optionnel `rememberMe` (boolean, défaut `false`) en plus de `credential`
(ID token Google Sign-In). Aucune interface ne l'appelle encore. D-157 :

- **404** tant que `GOOGLE_OAUTH_CLIENT_ID` n'est pas configuré (connexion Google désactivée) ;
- l'ID token est vérifié par Google (`tokeninfo`), puis : audience = `GOOGLE_OAUTH_CLIENT_ID`, émetteur
  `accounts.google.com`, non expiré, `email_verified` vrai ;
- seul un compte **existant et actif** (e-mail, sans distinction de casse) est connecté ; aucun compte
  n'est créé (les comptes naissent d'une invitation) ;
- **401** `{"error":"Invalid Google token"}` pour un jeton refusé ou un compte inconnu (même
  réponse) ; **503** si Google est injoignable ; **400** sans `credential`.

### `POST /api/auth/refresh`

```json
{ "refresh_token": "..." }
```

Retourne un nouvel access token et un **nouveau** refresh token (rotation, D-157) qui remplace le
précédent et prolonge la fenêtre d'inactivité de la session. Le client doit stocker le
`refresh_token` reçu. Un refresh token déjà remplacé, présenté de nouveau dans les 120 s ou dont le
successeur n'a jamais servi (réponse perdue), reçoit le jeton courant de la session ; au-delà, c'est
un rejeu et la session entière est révoquée.

**Réponse — 200 :**

```json
{ "token": "<nouveau jwt>", "refresh_token": "<nouveau refresh token>", "device_token": "<jeton d'appareil>" }
```

**401** `{"code":401,"message":"Invalid JWT Refresh Token"}` si la session ne peut plus être restaurée
(inconnue, révoquée, fenêtre d'inactivité dépassée, rejeu, compte suspendu) ; `JWT Refresh Token Not
Found` si le corps ne contient pas de `refresh_token`. Seul ce 401 justifie une déconnexion côté client.

**Jeton d'accès lié à la session (D-157).** Tout JWT émis (login, Google, refresh) porte le claim
`sid` (identifiant de la session d'appareil, pas un secret). Dès que la session n'existe plus
(logout de cet appareil, suspension, `app:auth:revoke-sessions`, changement d'e-mail, rejeu détecté),
ce JWT est refusé sur toute route protégée par **401 `Invalid JWT Token`**, même avant son
expiration ; le refresh qui suit est refusé lui aussi. Un JWT sans `sid` (émis avant D-157) reste
accepté jusqu'à son expiration (≤ 1 h).

### `POST /api/auth/logout`

```json
{ "refresh_token": "..." }
```

Ferme la session de cet appareil : toutes les générations de son refresh token sont supprimées, les
autres appareils restent connectés. Idempotent : répond toujours `200`, sans indiquer si le jeton
existait.

**Réponse — 200 :**

```json
{ "code": 200, "message": "Session closed." }
```

Sans `refresh_token` dans le corps : `200` également (rien à fermer). Le JWT d'accès de cette session
est refusé dès la requête suivante.

---

## 30. Catalogue financier — types d'intervention, prestations firmes, règles tarifaires (Lot 1)

Voir D-067 (`docs/decisions.md`) pour l'invariant central : les prestations et leurs matériels
suggérés accélèrent la saisie mais ne sont **jamais** lus par le moteur financier.
`MANAGER`/`ADMIN` uniquement pour toute mutation (voir `BillingVoter::MANAGE`).

### `GET|POST /api/intervention-types`

Référentiel médical fermé. `code` unique et immuable après création (aucun champ `code`
dans le body de `PATCH`). `POST` : `{ code, label, specialty?, firmId? }`.

**D-183 — firme associée à la création.** `firmId` absent ou `null` = « Aucune firme » :
l'intervention est créée seule (aucune prestation, aucun tarif, aucune firme fictive).
`firmId: <id>` : la prestation firme × type est créée dans la **même transaction**
(paramètres par défaut d'une prestation créée depuis la firme ; aucun montant). Firme
inconnue `404` (`PRIMARY_FIRM_NOT_FOUND`), désactivée `422` (`PRIMARY_FIRM_INACTIVE`) :
rien n'est créé. Code déjà utilisé : `409 INTERVENTION_TYPE_CODE_EXISTS` avec
`error.existingInterventionType` (à réutiliser, jamais dupliquer).

**D-183 — champs calculés** (liste, création, `PATCH`, rattachements) à partir des
rattachements **effectifs** (prestation active d'une firme active) :

| Champ | Sens |
|---|---|
| `activeFirmsCount` | Nombre de firmes réellement rattachées. |
| `withoutFirm` | Catégorie « Interventions sans firme » : intervention active sans aucun rattachement effectif. |
| `selectableWithoutFirm` | Proposée « Aucune firme » à l'encodage : active ET (`withoutFirm` OU `allowedWithoutFirm` D-178). |

`firmsCount` (liste) reste le nombre de firmes ayant une prestation, active ou non.

### `PATCH /api/intervention-types/{id}`

`{ label?, specialty?, active?, allowedWithoutFirm? }` — jamais `code`. Désactiver une
intervention la retire de « Interventions sans firme » et de la sélection « Aucune firme ».

### `POST /api/intervention-types/{id}/firm-links` (D-183)

`MANAGER`/`ADMIN`. Body `{ firmId }`. Rattache l'intervention à une firme active : crée la
prestation (`201`), ou réactive celle qui avait été retirée (`200`, `reactivated: true`, mêmes
paramètres et tarifs qu'avant). Jamais de doublon : déjà rattachée `409` ; intervention
désactivée `422`. L'autorisation manuelle D-178 (`allowedWithoutFirm`) n'est jamais modifiée.
Réponse : `{ offeringId, firmId, active: true, reactivated, interventionType }`.

### `DELETE /api/intervention-types/{id}/firm-links/{offeringId}` (D-183)

`MANAGER`/`ADMIN`. Retire le rattachement : la prestation est **désactivée, jamais supprimée**
(tarifs, encodages, calculs et facturation existants intacts) ; l'intervention globale reste.
Une prestation d'une autre intervention : `422`. Réponse :
`{ offeringId, firmId, active: false, interventionType }` — `interventionType.withoutFirm`
indique si l'intervention revient dans « Interventions sans firme ».

### `DELETE /api/intervention-types/{id}`

`409` si référencé par une prestation ou une règle tarifaire (désactiver plutôt).

### `GET /api/intervention-types/similar?label=...&excludeId=` (Task 11)

`MANAGER`/`ADMIN` uniquement. Suggestion de rapprochement AVANT création — jamais un
blocage : rapproche `label` des `InterventionType` actifs/non-fusionnés existants par
comparaison de texte normalisé (casse/accents/espaces/ponctuation), retourne au plus 10
candidats triés `HIGH`/`MEDIUM`/`LOW`. Réponse : `[{ type: {...}, confidence }]`, `[]` si
aucun rapprochement plausible.

### `GET /api/intervention-types/duplicate-audit` (Task 11)

`MANAGER`/`ADMIN` uniquement. Rapport d'audit complet, lecture seule, ne fusionne jamais
rien : pour chaque `InterventionType`, `firmsCount`/`firms`, `missionsCount`,
`pricingRulesCount`, `financialLinesCount`, et `candidates` (rapprochements potentiels,
même mécanisme que `/similar`). À examiner manuellement avant toute fusion.

### `POST /api/intervention-types/{id}/merge` (Task 11)

`MANAGER`/`ADMIN` uniquement. Fusion explicite d'un doublon (`{id}` = source) dans son type
canonique (`{ targetId }`). Réassigne `FirmServiceOffering.interventionType`,
`MissionIntervention.interventionType` (toutes missions, passées comme futures — jamais
les instantanés `code`/`label` ni un document financier déjà émis), et les `PricingRule`
**futures uniquement** (`validFrom` > aujourd'hui — les règles déjà effectives sont
append-only, D-072, jamais réassignées). Le type source devient `active=false` et
`mergedIntoId` pointe vers la cible ; il n'est jamais supprimé. `409` si une firme a déjà
une prestation sur les deux types (conflit `UNIQUE(firm, interventionType)`) — la fusion
entière est alors refusée, aucune mutation partielle.

### `GET /api/intervention-types/{id}/offerings` (Catalogue > Prestations, refonte UX)

`MANAGER`/`ADMIN` uniquement. Détail d'une intervention globale — firmes utilisatrices
(écran "Référentiel" du design doc). Pour chaque `FirmServiceOffering` de ce type :
firme (`id`/`name`/`logoPath`), `active`, `feeApplicable`, `forfait` (résolu via
`PricingRuleResolver::resolveInterventionFee()` — jamais recalculé côté frontend ;
`null` si `feeApplicable=false` ou aucune règle active).

```json
[
  { "offeringId": 100, "firm": { "id": 1, "name": "Smith & Nephew", "logoPath": null }, "active": true, "feeApplicable": true, "forfait": { "amount": "191.00", "currency": "EUR" } },
  { "offeringId": 201, "firm": { "id": 2, "name": "Zimmer Biomet", "logoPath": null }, "active": true, "feeApplicable": true, "forfait": null }
]
```

*(Note lot : cet endpoint `/offerings` a été ajouté par le lot "Catalogue > Prestations,
refonte UX" — regroupé ici avec les 3 endpoints Task 11 ci-dessus car les deux se trouvaient
dans le même hunk de diff non commité séparément (backend/src/Controller/Api/
InterventionTypeController.php est majoritairement Task 11) ; aucune donnée métier n'est
mélangée, uniquement la documentation et un endpoint additif isolé.)*

### `GET|POST /api/firms/{firmId}/service-offerings`

« Prestations » à l'écran (nom technique `FirmServiceOffering`). `POST` :
`{ interventionTypeId, label? }`. `409` si une prestation existe déjà pour ce couple
firme + type d'intervention (`UNIQUE(firm_id, intervention_type_id)`).

**D-101 — réponse enrichie** de 4 indicateurs de politique commerciale "présence d'un
délégué", **jamais des montants** : `representativePresenceRelevant` (la question
doit-elle être posée à l'encodage ?), `representativeSuppressesInterventionFee`,
`representativeSuppressesOwnMaterialFees` (conséquence si le délégué est présent),
`feeApplicable` (défaut `true` — un forfait `INTERVENTION_FEE` est-il seulement attendu
pour cette prestation ? `false` = "pas de forfait", jamais confondu avec un tarif
manquant). Lus exclusivement par `FinancialCalculationService` (via
`RepresentativePolicyResolver`), jamais par `PricingRuleResolver` — voir amendement D-101
dans D-067 (`docs/decisions.md`).

**D-138** — manager uniquement : `pricingConflictRuleIds` (`null` hors conflit ou si
`feeApplicable=false`, sinon ids des règles de forfait unique actives aujourd'hui en
contradiction, résolues par `PricingRuleResolver`).

### `PATCH /api/firms/{firmId}/service-offerings/{offeringId}`

`{ label?, active?, representativePresenceRelevant?, representativeSuppressesInterventionFee?, representativeSuppressesOwnMaterialFees?, feeApplicable? }` (D-101).

### `POST /api/firms/{firmId}/service-offerings/{offeringId}/suggested-materials`

`{ materialItemId }` — `422` si le matériel n'appartient pas à la même firme que la
prestation (doublé par une contrainte FK composée en base, voir migration
`Version20260716120000`).

### `PATCH .../suggested-materials/reorder`

`{ orderedIds: number[] }` — réordonnancement complet, pas de mise à jour partielle
d'un seul `displayOrder`.

### `DELETE .../suggested-materials/{suggestionId}`

Suppression toujours physique — aucune incidence historique.

### 30.1 Tarification firme conditionnée à un choix obligatoire (D-111)

Générique (aucune sémantique clinique en dur, voir `docs/decisions.md` D-111) — un
groupe de choix détermine quelle `PricingRule` INTERVENTION_FEE s'applique, à la place
du forfait unique standard. **Jamais un montant** dans les réponses ci-dessous.

#### `PUT /api/firms/{firmId}/service-offerings/{offeringId}/choice-group`

`{ question: string }` — crée le groupe de cette prestation ou réutilise/réactive
toujours celui déjà existant (jamais une recréation à chaque bascule de mode, question/
options déjà configurées conservées). `422` si `question` vide.

#### `DELETE /api/firms/{firmId}/service-offerings/{offeringId}/choice-group`

Désactive le groupe (repli vers le forfait unique standard) — jamais de suppression :
options, `PricingRule` liées et sélections instrumentiste historiques restent intactes.

#### `POST /api/firms/{firmId}/service-offerings/{offeringId}/choice-group/options`

`{ label: string, materialItemId?: number }` — `422` si `label` vide, si aucun groupe
n'est encore configuré, ou si `materialItemId` n'appartient pas à la même firme que la
prestation ; `409` si ce matériel est déjà associé à une autre option active du même
groupe.

#### `PATCH .../choice-group/options/{optionId}`

`{ label?, materialItemId?, active? }` — mêmes validations que la création.
`materialItemId: null` retire l'association matérielle.

#### `DELETE .../choice-group/options/{optionId}`

Suppression physique uniquement si l'option n'a jamais été utilisée (aucune
`PricingRule`, aucune `MissionIntervention.selectedChoiceOption` réelle) — sinon `409`,
désactiver (`active: false`) à la place. Jamais de perte d'historique financier/encodage.

#### `GET /api/firms/{firmId}/service-offerings` — champs additionnels

`choiceGroup` (visible à tout rôle authentifié, **seulement si opérationnel** — groupe
`active` et ≥ 2 options actives) : `{ id, question, options: [{ id, label, active }] }`.
`choiceGroupConfig` (réservé à `BillingVoter::MANAGE`, comme les 4 indicateurs de
politique délégué existants) : vue complète y compris non opérationnelle et options
désactivées, `{ id, question, active, operational, options: [{ id, label, active,
materialItem }] }`.

### `GET|POST|PATCH|DELETE /api/firms/{firmId}/pricing-rules` (évolution)

`ruleType`: `INTERVENTION_FEE` (nécessite `interventionTypeId`) ou `MATERIAL_FEE`
(nécessite `materialItemId`, renommé depuis `IMPLANT_FEE` — `isImplant` n'a plus aucun
rôle dans la décision de facturabilité). Nouveaux champs : `currency` (défaut `EUR`),
`validFrom`/`validTo` (nullables, `null` = borne ouverte). `409` si la règle créée ou
modifiée chevauche, en dates, une autre règle active déjà posée sur la même cible
(refus bloquant, jamais un choix silencieux — voir `PricingRuleResolver`).

**D-111 — `choiceOptionId`** (`POST` uniquement, `INTERVENTION_FEE` seulement) :
facultatif, discrimine le forfait par `ChoiceOption` au lieu du forfait unique standard
(`null`). `422` si l'option ne correspond pas à cette firme et ce type d'intervention.
Le chevauchement de dates (§ ci-dessus) est vérifié séparément par option — deux options
du même groupe ne se chevauchent jamais entre elles. `PATCH`/`DELETE`/`replace`
n'acceptent pas ce champ : la cible (y compris `choiceOptionId`) est immuable après
création, `replace` la copie automatiquement depuis la règle remplacée.

**D-072 (Lot 2) — voir §34 pour le détail complet :** `PATCH`/`DELETE` restreints aux
règles futures (`409 PRICING_RULE_IMMUTABLE` sinon) ; `validTo` devient EXCLUSIF
(changement de convention) ; nouveau `POST .../pricing-rules/{ruleId}/replace` pour
remplacer un tarif actuellement actif.

### `PATCH /api/material-items/{id}` (évolution)

Accepte désormais `active` (auparavant présent en base mais jamais exposé). Le
changement de `firmId` est refusé (`409`) dès qu'une `MaterialLine` réelle référence ce
matériel.

**D-101 — `billingStatus`** (`UNSPECIFIED` défaut / `BILLABLE` / `NOT_BILLABLE`) —
distingue "volontairement non facturé" de "tarif pas encore configuré" (jusqu'ici
indiscernables, tous deux traduits par une absence de `PricingRule`). `billingStatus:
"BILLABLE"` refusé (`409`) sans `PricingRule` `MATERIAL_FEE` active existante.
`billingStatus: "NOT_BILLABLE"` refusé (`409`) si une `PricingRule` active existe encore
(fermer le tarif d'abord). **Auto-promotion** : créer une première `PricingRule`
`MATERIAL_FEE` sur ce matériel (`POST /api/firms/{firmId}/pricing-rules`) le fait
automatiquement passer à `BILLABLE`, sans appel `PATCH` séparé.

---

## 31. Rattachement de l'encodage au catalogue — MissionIntervention (Lot 5, D-068)

Voir D-068 (`docs/decisions.md`). Ferme l'écart entre le texte libre historique d'une
intervention encodée et le référentiel `InterventionType` posé par le Lot 1. Payloads
et erreurs détaillés en §8 (`POST`/`PATCH /api/missions/{missionId}/interventions`).

**Historisation :** `MissionIntervention.code`/`.label` sont un instantané figé au
moment de la création (copié depuis `interventionType.code`/`.label`), jamais relu
depuis le référentiel ensuite — renommer ou désactiver un `InterventionType` ailleurs
dans la configuration ne change jamais l'affichage d'une intervention déjà encodée.
Le moteur financier (`FirmInvoiceService`) continue de rapprocher par
`InterventionType.code === MissionIntervention.code` (convention de code partagée,
inchangée dans ce lot) — le rebranchement sur la relation directe appartient au Lot 7.

### Demandes de nouveau type d'intervention ("InterventionTypeRequest")

Miroir structurel des demandes matériel (§20/§22) : quand aucun type actif ne
correspond au besoin de l'instrumentiste, `interventionTypeId` étant obligatoire à la
création d'une `MissionIntervention`, il soumet une demande plutôt qu'un texte libre
accepté comme catalogué. **Différence avec `MaterialItemRequest`** : pas de
`missionInterventionId` sur la demande — par construction, aucune intervention ne peut
exister sans type valide après ce lot, la demande précède donc toujours la création de
l'intervention (jamais l'inverse).

#### `POST /api/missions/{missionId}/intervention-type-requests`

**AuthZ :** `MissionVoter::EDIT_ENCODING` (instrumentiste assigné)

**Body JSON :**

```json
{
  "label": "Prothèse épaule inversée",
  "suggestedCode": "PTE-INV",
  "requestedFirmId": 4,
  "comment": "Pas encore dans le catalogue"
}
```

| Champ | Requis | Description |
|---|---|---|
| `label` | ✓ | Nom du type souhaité (non vide — `422 LABEL_REQUIRED`) |
| `requestedFirmId` | ✓ (D-146 bis) | « Avec quelle firme cette intervention a-t-elle été réalisée ? » — firme du référentiel… |
| `proposedFirmName` | ✓ (D-146 bis) | …**ou** nom libre (jamais créé). Exactement l'un des deux : `422 FIRM_REQUIRED` / `FIRM_AMBIGUOUS`. Conservé sur le draft (`proposedFirmName`, relu après rechargement). |
| `suggestedCode` | — | Code suggéré (le manager reste libre de choisir un autre code au moment de créer le type) |
| `comment` | — | Informations complémentaires |

**Réponse — 201 :** `{ "id": 7 }`

**Effet async (D-094, révisé D-113) :** dispatche `CatalogueRequestCreatedMessage` —
notifie tous les managers/admins actifs (in-app + push **+ email par défaut depuis
D-113**, chaque canal désactivable individuellement dans les préférences de
notification). Deep-link email/push : `/app/m/catalogue/requests?kind=INTERVENTION_TYPE&requestId={id}`.
Voir `docs/decisions.md` D-094/D-113.

#### `GET /api/intervention-type-requests`

**AuthZ :** `BillingVoter::MANAGE` (`MANAGER`/`ADMIN`)

**Query params :** `status` (`PENDING`\|`RESOLVED`\|`IGNORED`, optionnel).

**Réponse — 200 :** `{ "items": [...], "total": N }` — chaque item :
`{ id, status, label, suggestedCode, comment, createdAt, requestedFirm, requestedFirmNameSnapshot, proposedFirmName, draft: {id, status, materialLineCount, materialItemRequestCount}, mission: {id, site, status, locked, reopenAvailable, interventions[]}, requestedBy: {id, displayName}, resolvedInterventionType, ignoreReason, ignoreComment, decidedBy: {id, displayName} | null, decidedAt }`.
`ignoreReason`/`ignoreComment` ne concernent que `IGNORED` ; `decidedBy`/`decidedAt` sont
posés à toute décision. D-146 bis : `requestedFirm`/`proposedFirmName` préremplissent la
résolution ; `mission.interventions` (demandes en attente uniquement) liste les cibles
d'une réaffectation du matériel (`ignore` + `REASSIGN`).

#### `POST /api/intervention-type-requests/{id}/resolve`

**AuthZ :** `BillingVoter::MANAGE` — **Précondition :** `status = PENDING`, draft `OPEN`,
mission non verrouillée.

**Body JSON (D-146 bis — une seule transaction, tout ou rien) :**

```json
{
  "interventionTypeId": 12,
  "firmId": 4,
  "offeringDecision": "FEE_APPLICABLE",
  "representativePresent": false,
  "selectedChoiceOptionId": 31
}
```

| Champ | Description |
|---|---|
| `interventionTypeId` **ou** `newInterventionType {code, label}` | Intervention existante, ou créée dans la transaction (`409 INTERVENTION_TYPE_CODE_EXISTS` + `extra.existingInterventionType` si le code existe). |
| `firmId` **ou** `newFirmName` | **Obligatoire** — firme validée par le manager (préremplie depuis la demande). Appliquée à la seule intervention créée. `409 FIRM_ALREADY_EXISTS` + `extra.existingFirm`. |
| `offeringDecision` | Requis seulement si la prestation firme × intervention n'existe pas : `FEE_APPLICABLE` (prestation créée, montant à configurer ensuite), `NO_FEE` (prestation sans forfait), `LEAVE_UNCONFIGURED` (rien créé). Jamais de valeur par défaut — `422 OFFERING_DECISION_REQUIRED`. |
| `representativePresent` | Requis si la prestation le rend pertinent (jamais un « Non » inventé). |
| `selectedChoiceOptionId` | Requis si la prestation a un choix obligatoire (D-111) ; doit appartenir à cette prestation. |

**Effets backend :** crée la `MissionIntervention` (orderIndex du draft, mêmes invariants
que la création directe — `InterventionRequirementsService`), repointe le matériel du
draft (refus `409 INCOMPATIBLE_CHOICE_MATERIAL` si incompatible avec le système choisi),
`request → RESOLVED`, `draft → CONVERTED`, `decidedBy`/`decidedAt`, `AuditEvent` enrichi
(créations firme/type/prestation, décision). Aucun calcul financier.

**Réponse — 200 :** `{ requestId, draftId, missionInterventionId, status, draftStatus, orderIndex, firm, interventionType, createdFirm, createdInterventionType, createdOffering, offeringDecision }`

**Erreurs :** `404` demande introuvable ; `409` `DRAFT_ALREADY_RESOLVED`,
`INTERVENTION_TYPE_REQUEST_WITHOUT_DRAFT`, `MISSION_LOCKED_FOR_CATALOGUE_RESOLUTION`
(`extra.reopenAvailable`), `FIRM_ALREADY_EXISTS`, `INTERVENTION_TYPE_CODE_EXISTS`,
`INCOMPATIBLE_CHOICE_MATERIAL` ; `422` `FIRM_REQUIRED`, `FIRM_AMBIGUOUS`,
`INTERVENTION_TYPE_REQUIRED`, `OFFERING_DECISION_REQUIRED`, réponse délégué / choix
manquante, option d'une autre prestation ; codes §8 (`INTERVENTION_TYPE_INACTIVE`,
`PRIMARY_FIRM_INACTIVE`…).

**Effet async (D-093, D-146 bis) :** dispatche `CatalogueRequestProcessedMessage(accepted: true,
resolution: {name, code, firm, createdType})` — même e-mail d'accusé que pour le matériel :
nom et code du référentiel réellement retenus, firme associée, mission et date. Idempotent
par demande (`catalogue_request:INTERVENTION_TYPE:{id}`).

#### `POST /api/intervention-type-requests/{id}/ignore`

**AuthZ :** `BillingVoter::MANAGE` — **Précondition :** `status = PENDING`.

**Body JSON :** `{ "strategy"?: "KEEP_AS_HISTORY"|"REASSIGN", "missionInterventionId"?: number, "reason": "...", "comment": "..." }`
— `strategy`/`missionInterventionId` inchangés (§8) ; `reason`
(`App\Enum\CatalogueRequestIgnoreReason`) et `comment` sont **orthogonaux à `strategy`**
et toujours obligatoires depuis D-113 (motif/explication transmis au demandeur, jamais
seulement pour `OTHER`).

**Réponse — 200 :** la demande avec `status: "IGNORED"`.

**Erreurs :** `404` introuvable, `409` `DRAFT_ALREADY_RESOLVED` (déjà traitée, sous
verrouillage pessimiste), `422` `reason`/`comment` manquant ou `strategy` invalide/requis
(voir §8 pour les codes liés à `strategy`). D-146 bis : `strategy` est **obligatoire**
dès que le draft porte du matériel (`422 MISSING_IGNORE_STRATEGY`) ; `REASSIGN` est
refusé sur une mission verrouillée (`409 MISSION_LOCKED_FOR_CATALOGUE_RESOLUTION`) et si
le matériel déplacé contredit le système choisi sur l'intervention cible
(`409 INCOMPATIBLE_CHOICE_MATERIAL`, rien n'est déplacé). `KEEP_AS_HISTORY` reste possible.

**Effet async (D-093/D-113) :** dispatche `CatalogueRequestProcessedMessage(accepted:
false, ignoreReason, explanation)` — même orchestration que `resolve()` ci-dessus, motif +
explication inclus dans l'email/push au demandeur.

---

## 32. Cycle de vie de l'encodage — workflow métier (Lot 7, D-070)

Voir D-070 (`docs/decisions.md`) et le diagramme complet dans `docs/architecture.md`
(§6, "Flux workflow de l'encodage"). Introduit un état d'encodage explicite —
`SUBMITTED` ("l'instrumentiste dit avoir fini", ne verrouille rien) puis `VALIDATED`
("le manager a contrôlé et figé", verrouille tout) — indispensable pour que le futur
moteur de facturation (Lot 8+) n'ait qu'une seule question à se poser : la mission
est-elle `VALIDATED` ?

Tous les endpoints ci-dessous : préfixe `/api/missions/{missionId}/encoding`,
contrôleur `MissionEncodingWorkflowController`, service
`MissionEncodingWorkflowService`. Réponse — 200 : la mission complète
(`MissionDetailDto`, même forme que les autres endpoints d'action mission).

**Justification "aucun matériel" (D-080)** — deux champs exposés uniquement sur
`MissionDetailDto` (GET `/api/missions/{id}`), jamais sur le DTO d'encodage (GET
`.../encoding`, dédié au formulaire de saisie) :
- `noMaterialComment: string \| null` — le commentaire de justification, conservé
  indéfiniment pour traçabilité (jamais effacé automatiquement, y compris après une
  resoumission ultérieure avec du matériel).
- `submittedWithoutMaterial: boolean \| null` — figé à chaque `.../complete`, reflète si
  **la soumission courante** avait 0 matériel actif. C'est ce flag, jamais la seule
  présence de `noMaterialComment`, qui doit gouverner l'affichage manager d'une
  justification active.

### `POST .../start`

**AuthZ :** `MissionVoter::ENCODING_START` — **instrumentiste assigné uniquement**, un
manager n'a jamais besoin de démarrer l'encodage de quelqu'un d'autre.

**Transition :** `ASSIGNED\|IN_PROGRESS → ENCODING_IN_PROGRESS`

**Effets backend :**
- `mission.encodingStartedAt = now()`
- Audit `MISSION_ENCODING_STARTED`
- `MissionLifecycleChangedMessage(ENCODING_STARTED)` dispatché (async, pas de
  notification branchée dans ce lot)

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé (mauvais rôle, pas l'instrumentiste assigné, avant `startAt`) |
| `409` | Mission ni `ASSIGNED` ni `IN_PROGRESS` (atteignable uniquement hors HTTP — le Voter impose déjà le même jeu de statuts, voir architecture.md) |

**Optionnel :** cet appel n'est jamais un préalable obligatoire — `.../complete` reste
atteignable directement depuis `ASSIGNED`/`IN_PROGRESS`/`DECLARED`.

---

### `POST .../complete`

**AuthZ :** `MissionVoter::SUBMIT` (même règle que le endpoint legacy §4)

**Transition :** `DECLARED\|ASSIGNED\|IN_PROGRESS\|ENCODING_IN_PROGRESS\|SUBMITTED → SUBMITTED`

**Même implémentation que `POST /api/missions/{id}/submit`** (§4, legacy conservé pour
compatibilité frontend) — `MissionEncodingWorkflowService::complete()`, jamais deux
chemins métier distincts.

**Body (optionnel) :**

```json
{ "comment": "Consultation de suivi, aucun matériel utilisé." }
```

**Effets backend :**
- `mission.submittedAt = now()` — **ne verrouille pas l'encodage**
- `mission.submittedWithoutMaterial` figé au résultat du recompte serveur des lignes de
  matériel actives (quantité `> 0`) au moment de cet appel précis (D-080)
- Si `comment` est fourni et non-blanc : `mission.noMaterialComment = trim(comment)`
  (jamais effacé, y compris si une soumission ultérieure a du matériel)
- Audit `MISSION_ENCODING_COMPLETED`
- `MissionLifecycleChangedMessage(ENCODING_COMPLETED)` dispatché — **D-143** : le chirurgien
  de la mission reçoit `ENCODING_SUBMITTED` (centre de notifications, push selon ses
  préférences), `payload.resubmitted = true` pour une re-soumission après correction

**D-143 — heures réelles obligatoires :** la soumission exige `actualStartAt` ET
`actualEndAt` (fin strictement postérieure au début) sur la `MissionExecution`. Une durée
seule ou les horaires planifiés ne suffisent jamais. Contrôle fait **avant** la règle
matériel D-080 ; seule la transition est refusée, aucune donnée encodée n'est touchée.

```json
{
  "error": {
    "status": 422,
    "code": "ENCODING_INCOMPLETE",
    "message": "Il reste une petite étape avant de terminer : pensez à renseigner vos heures réelles de début et de fin.",
    "violations": [],
    "missing": [
      { "code": "ACTUAL_START_TIME", "label": "Heure réelle de début", "section": "hours" },
      { "code": "ACTUAL_END_TIME", "label": "Heure réelle de fin", "section": "hours" }
    ]
  }
}
```

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé |
| `409` | Mission dans un statut non soumissible |
| `422` | `ENCODING_INCOMPLETE` (D-143, heures réelles manquantes ou incohérentes) · aucune ligne de matériel active trouvée et `comment` absent/vide (D-080) — voir la règle complète en tête de §32 |

---

### `POST .../validate`

**AuthZ :** `MissionVoter::ENCODING_VALIDATE` — Manager/Admin uniquement.

**Transition :** `SUBMITTED → VALIDATED`

**Effets backend :**
- `mission.encodingLockedAt = now()` — **verrouille l'encodage** (voir §10)
- Audit `MISSION_ENCODING_VALIDATED`
- `MissionLifecycleChangedMessage(ENCODING_VALIDATED)` dispatché
- Rend la mission éligible à `MissionEncodingWorkflowService::isBillable()` (Lot 8+)

**D-143 :** refus `422 ENCODING_INCOMPLETE` si la mission n'a **aucune** heure réelle déclarée
(ni début + fin, ni durée) — jamais une validation, donc une valorisation, sur le seul
planifié. Une durée seule déclarée avant D-143 reste validable. Régularisation : `reject`
vers l'instrumentiste, ou saisie des heures par le manager (`PATCH .../execution`,
`hoursSource: MANAGER`).

**Erreurs :** `403` non manager · `409` mission ≠ `SUBMITTED` · `422` `ENCODING_INCOMPLETE`.

---

### `POST .../complete-and-validate` (D-171)

**AuthZ :** `MissionVoter::ENCODING_COMPLETE_AND_VALIDATE` — Manager/Admin uniquement, même règle
que l'action `complete_and_validate` (`MissionEncodingCorrectionPolicy::completeAndValidateBlockedReason()`) :
statut `ASSIGNED`, `IN_PROGRESS` ou `ENCODING_IN_PROGRESS`, encodage ni verrouillé ni facturé, aucun
calcul `LOCKED`, mission commencée, instrumentiste affectée **ou** activité déclarée sans
instrumentiste (D-155). `403` sinon (une mission `SUBMITTED` se valide par `.../validate`).

**Transition :** `ASSIGNED\|IN_PROGRESS\|ENCODING_IN_PROGRESS → SUBMITTED → VALIDATED`, en un appel.

**Body JSON :**

```json
{ "expectedRevision": "3f9a0c7d21b4e8aa", "takeoverConfirmed": true, "comment": null }
```

| Champ | Requis | Description |
|---|---|---|
| `expectedRevision` | ✓ | `encodingRevision` du détail de mission lu par le manager (empreinte des interventions, lignes de matériel avec leur version, brouillons et heures réelles). Absent → `428 ENCODING_VERSION_REQUIRED` ; différent de l'encodage actuel → `409 ENCODING_CONCURRENT_MODIFICATION`, rien n'est écrit. |
| `takeoverConfirmed` | si reprise | `true` exigé quand une instrumentiste est affectée et n'a pas soumis (`encodingTakeover` non nul) : `422` sinon, rien n'est écrit. |
| `comment` | si `BLOCK` sans matériel | Comme `.../complete` (justification D-080). |

**Effets :** sous le verrou de la mission, `complete()` puis `validate()` (deux audits
`MISSION_ENCODING_COMPLETED` et `MISSION_ENCODING_VALIDATED` au nom du manager, deux messages de
cycle de vie). Les contrôles de contenu de `validate()` sont faits **avant** la première écriture :
en cas de refus (`422 ENCODING_INCOMPLETE`), rien n'est modifié, jamais une mission laissée
`SUBMITTED`. **Les heures ne sont jamais exigées** (D-171 décision 7) : aucune n'est créée ni
validée quand elles manquent.

**Reprise** (instrumentiste affectée, encodage non soumis) : audit `MISSION_ENCODING_TAKEN_OVER`
(`actorId`, `actorName`, `instrumentistId`, `instrumentistName`, `fromStatus`, `revision`,
`hoursMissing`, `interventionsCount`, `materialLinesCount`) avant les deux transitions ; après la
validation, message `ENCODING_TAKEN_OVER` → notification `ENCODING_TAKEN_OVER` à l'instrumentiste.
Heures manquantes : `mission.encodingValidatedWithoutHoursAt` est posé, elles restent déclarables
(`PATCH .../execution`, instrumentiste affectée et manager) tant qu'elles manquent.

**Réponse :** `200` détail de la mission (`status: VALIDATED`).

**Erreurs :** `403` (voter) · `409` statut changé entre-temps ou `ENCODING_CONCURRENT_MODIFICATION` ·
`422` reprise non confirmée ou `ENCODING_INCOMPLETE` · `428 ENCODING_VERSION_REQUIRED`.

---

### `POST .../reject`

**AuthZ :** `MissionVoter::ENCODING_REJECT` — Manager/Admin uniquement.

**Transition :** `SUBMITTED → ENCODING_IN_PROGRESS`

**Body JSON :**

```json
{ "comment": "Matériel manquant sur l'intervention n°2" }
```

| Champ | Requis | Description |
|---|---|---|
| `comment` | ✓ (`NotBlank`) | Motif du refus — matériel manquant, quantité incorrecte, mauvaise firme, intervention incomplète… |

**Effets backend :**
- Crée une `MissionEncodingComment` (auteur = manager) — **jamais perdue**, exposée
  ensuite dans `GET .../encoding` → `encodingComments[]`
- Audit `MISSION_ENCODING_REJECTED` (payload : commentaire, `fromStatus`, `toStatus`, acteur — D-148)
- `MissionLifecycleChangedMessage(ENCODING_REJECTED)` dispatché après le flush → **D-148 :**
  l'instrumentiste affectée reçoit `ENCODING_CORRECTION_REQUESTED` (NotificationDispatcher,
  in-app + push selon ses préférences, pas d'e-mail ; payload `missionId`, `missionDate`,
  `siteName`, `action: "RETURNED"`, `fromStatus`, `reason`, `managerName` ; un épisode par
  transition, jamais de doublon au rejeu)
- Aucune autre donnée touchée : interventions, matériel, heures, affectation, planning et
  calculs financiers restent intacts (D-148)

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non manager |
| `409` | Mission ≠ `SUBMITTED` |
| `422` | `comment` manquant, vide ou fait d'espaces (D-148) |

---

### `POST .../reopen`

**AuthZ :** `MissionVoter::ENCODING_REOPEN` — Manager/Admin uniquement.

**Transition :** `VALIDATED → ENCODING_IN_PROGRESS`

**Body JSON (motif obligatoire depuis D-148, optionnel en D-070) :**

```json
{ "comment": "Merci de vérifier la quantité de vis" }
```

**Effets backend :**
- `mission.encodingLockedAt = null` — **seul chemin qui déverrouille une mission validée**
- Crée une `MissionEncodingComment` (motif)
- Audit `MISSION_ENCODING_REOPENED` (payload : commentaire, `fromStatus: "VALIDATED"`,
  `toStatus`, acteur) ; l'audit de la validation précédente est conservé
- `MissionLifecycleChangedMessage(ENCODING_REOPENED)` dispatché après le flush → **D-148 :**
  `ENCODING_CORRECTION_REQUESTED` à l'instrumentiste (`action: "REOPENED"`, même contrat que
  `reject`)
- Aucun recalcul, aucune modification d'un calcul ou document financier (D-148).
  **D-153 :** le calcul actif `CALCULATED` / `APPROVED` est marqué obsolète
  (`encodingReopenedAt`, statut et montants inchangés ; ids dans l'audit,
  `obsoleteFinancialCalculationIds`) : il n'est plus approuvé, verrouillé ni facturé tant
  qu'un recalcul explicite ne l'a pas remplacé

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non manager |
| `409` (`CLOSED`) | *"Mission clôturée : son encodage ne peut plus être rouvert."* (D-148, auparavant en anglais) — en pratique le voter répond déjà `403` sur une mission `CLOSED` |
| `409` (calcul `LOCKED`) | *"Verrou financier : le calcul de cette mission est intégré à un document financier. Son encodage ne peut plus être rouvert."* (D-073) |
| `409` | Mission ≠ `VALIDATED` (autre cas) |
| `422` | `comment` manquant, vide ou fait d'espaces (D-148) |

**D-148 — `GET /api/missions/{id}`** : `allowedActions` ne contient `reopen` que si la
réouverture est réellement possible (jamais avec un calcul `LOCKED`) ; le champ
`encodingCorrectionBlockedReason` (managers seulement, `null` sinon) donne le motif d'un refus
(`CLOSED` ou calcul `LOCKED`, mêmes textes que les `409`) pour l'afficher tel quel.

**D-153 — `GET /api/missions/{id}`** : `encodingCorrectionFinancialNotice` (managers seulement,
`null` sinon) explique qu'un calcul financier `CALCULATED` / `APPROVED` actif reflète
l'encodage tel qu'il a été validé et devra être recalculé depuis la fiche mission après
revalidation ; présent seulement quand une correction est possible. Aucun recalcul ni aucune
facturation automatiques.

### `GET /api/missions/{id}/encoding/history` (D-153)

Historique des corrections de l'encodage d'une mission, lu dans le journal d'activité
existant (aucun événement produit). **AuthZ :** `MissionVoter::VIEW_ENCODING_HISTORY` —
manager / admin uniquement (`403` sinon). Au plus 200 lignes, les plus récentes d'abord.

```json
{
  "items": [
    {
      "id": 9812,
      "occurredAt": "2026-10-15T09:12:44+00:00",
      "category": "HOURS",
      "eventType": "MISSION_EXECUTION_DURATION_CHANGED",
      "actorName": "Sophie Martin",
      "summary": "Sophie Martin a corrigé les heures réelles de la mission #512 : 08:00–11:30 (210 min) → 08:00–12:15 (255 min)",
      "changes": [
        { "field": "Fin réelle", "from": "2026-10-12T11:30:00+02:00", "to": "2026-10-12T12:15:00+02:00", "redacted": false },
        { "field": "Source des heures", "from": "INSTRUMENTIST", "to": "MANAGER", "redacted": false }
      ]
    }
  ]
}
```

- `category` : `HOURS` (`MISSION_EXECUTION_CREATED|UPDATED|DURATION_CHANGED`),
  `INTERVENTION` (`MISSION_INTERVENTION_ADDED|UPDATED|REMOVED`), `MATERIAL`
  (`MISSION_MATERIAL_LINE_ADDED|UPDATED|REMOVED`), `WORKFLOW`
  (`MISSION_ENCODING_STARTED|COMPLETED|REOPENED|VALIDATED|REJECTED`).
- `changes` : champ (libellé), ancienne et nouvelle valeur ; une valeur masquée (commentaire)
  a `redacted: true` et `from` / `to` à `null`. Vide pour un ajout, une suppression ou une
  correction d'heures antérieure à D-153.
- Les audits `MISSION_EXECUTION_UPDATED` / `MISSION_EXECUTION_DURATION_CHANGED` portent
  désormais `previousActualStartAt`, `actualStartAt`, `previousActualEndAt`, `actualEndAt`,
  `previousActualDurationMinutes`, `actualDurationMinutes`, `previousHoursSource`,
  `hoursSource`.

---

### `POST .../remind`

**D-120** — relance manuelle depuis le cockpit "Suivi des encodages" (manager). Ne mute
aucun statut : simple envoi de notification + trace d'audit.

**AuthZ :** `MissionVoter::ENCODING_REMIND` — Manager/Admin uniquement, mission avec
instrumentiste assigné, statut parmi `DECLARED|ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS`
(**D-166** : `EncodingReminderPolicy::canSendManualReminder()`). L'affectation est lue sur la
mission en base au moment de la requête : une instrumentiste retirée après l'ouverture de la
mission par le manager → `403`, rien n'est envoyé ni audité.

**Body (optionnel, H5a) :** `{ "batchId": "uuid" }` — identifiant de l'action du manager
(8–64 caractères `[A-Za-z0-9-]`) : une requête rejouée avec le même lot n'envoie jamais une
seconde relance. Absent → la corrélation de la requête.

**Effets backend :**
- Centre de notifications de l'instrumentiste (`ENCODING_REMINDER`, `payload.stage = MANUAL`),
  push vers ses appareils et **e-mail obligatoire** (H5a, `MANDATORY` — action explicite du
  manager), le tout via `NotificationDispatcher` (une intention, tracée dans
  `notification_dispatch` et `outbound_notification`). L'audit
  `MISSION_ENCODING_MANUAL_REMINDER_SENT` porte `channel` = `push+email` / `push` / `email` / `none`,
  renvoyé aussi dans la réponse (`lastManualReminderChannel`).
- Corps optionnel `{ "batchId": "…" }` (H5a) : une requête rejouée avec le même lot n'envoie
  jamais une seconde relance.
- **Ne touche jamais** l'historique des relances automatiques (`mission_encoding_reminder`,
  D-143), ni le statut, ni le brouillon.
- Audit `MISSION_ENCODING_MANUAL_REMINDER_SENT` (acteur + canal utilisé : `push`/`email`).
- **D-143 — anti-répétition :** une seconde relance manuelle de la même mission moins de
  10 minutes après la précédente est refusée (`409`, message explicite).

**Réponse :** `MissionDetailDto` (`200`), qui expose aussi (additif, non-breaking) :
- `automaticReminderSentAt` — dernière relance automatique (D-143 : historique
  `mission_encoding_reminder`, repli sur l'ancien `mission.encodingReminderSentAt`)
- `automaticReminders` — **D-143**, manager uniquement (`[]` sinon) :
  `[{ stage: "D1"|"D2"|"D4", sentAt, channels: ["IN_APP","PUSH"|"EMAIL"…], managersNotified }]`
- `nextAutomaticReminderAt` — prochaine échéance J+1/J+2/J+4 encore à venir (09 h
  Europe/Brussels), calculée par `EncodingReminderService` (jamais côté frontend), `null`
  si l'encodage n'est plus attendu, si toutes les échéances sont passées, et **toujours
  `null` tant que la planification n'est pas activée** (`ENCODING_REMINDER_AUTO_ENABLED`, défaut `0`)
- `lastManualReminderAt` / `lastManualReminderByName` / `lastManualReminderChannel`
  (`push`|`email`, D-143) — dernière relance manuelle journalisée
- `submittedAt` — **D-143**, dernière soumission de l'encodage (affichée au chirurgien)

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non manager, mission sans instrumentiste (y compris retirée depuis l'affichage, D-166), ou statut hors fenêtre |
| `409` | D-143 — relance manuelle déjà envoyée il y a moins de 10 minutes |

**Relances automatiques (D-143, `app:encoding:send-reminders`) — D-166 :** une mission sans
instrumentiste affectée n'est jamais sélectionnée ; l'état est relu en base juste avant chaque
envoi (instrumentiste retirée entre la sélection et l'envoi → `skipped`, aucune réservation,
aucune notification, aucune escalade J+4). **Aucun envoi groupé** de relances manuelles n'existe
(pas d'endpoint) ; la réponse de l'endpoint unitaire est inchangée.

---

### Historique et cohérence

- **Audit :** chaque transition ci-dessus écrit un `AuditEvent` avant tout `flush()`
  (R-05) — `MISSION_ENCODING_STARTED`/`_COMPLETED`/`_VALIDATED`/`_REJECTED`/`_REOPENED`.
  Consultable via `GET /api/missions/{id}/audit` (§14, `MissionVoter::VIEW_AUDIT`).
- **`GET .../encoding`** (§7) expose désormais aussi :
  - `coherenceSummary` — agrégation mission-level des signaux Lot 6 (`hasNoInterventions`,
    `hasInterventionsWithNoMaterial`, `hasUnusedSuggestions`, `hasMaterialFromOtherFirm`,
    `hasMissingPrimaryFirm`). Informationnel uniquement, ne bloque jamais une transition.
  - `encodingComments[]` — `{ id, comment, authorDisplayName, createdAt }`, tous les
    commentaires manager historisés (reject/reopen), jamais filtrés/tronqués.

---

## 33. Exécution & Valorisation — le réalisé (EPIC, Lot 1, D-071)

Voir D-071 (`docs/decisions.md`) et `docs/architecture.md` (§6, "Flux exécution &
valorisation") pour le modèle complet. `MissionExecution` remplace `InstrumentistService`
(renommage de table, migration `Version20260718065425`) — aucun montant, aucun tarif,
aucun statut financier : uniquement le RÉALISÉ (heures réelles, source, contestations).

### `GET /api/missions/{id}/execution`

**AuthZ :** `MissionExecutionVoter::VIEW` — manager/admin, instrumentiste assigné, ou
chirurgien de la mission.

**Toujours 200**, même sans `MissionExecution` persistée :

```json
{
  "missionId": 123,
  "hasExecutionRecord": false,
  "actualStartAt": null,
  "actualEndAt": null,
  "actualDurationMinutes": null,
  "hoursSource": null,
  "effectiveDurationMinutes": 120,
  "effectiveDurationSource": "PLANNED",
  "disputes": []
}
```

`effectiveDurationSource` ∈ `ACTUAL_TIMES` (horaires réels connus) \|
`ACTUAL_EXPLICIT` (durée déclarée sans horaires) \| `PLANNED` (repli sur
`Mission.startAt`/`endAt`, aucun réalisé connu).

### `PATCH /api/missions/{id}/execution`

**AuthZ :** `MissionExecutionVoter::UPDATE` — vérifiée **avant** toute création paresseuse
de `MissionExecution` (voir §"Correction de sécurité" dans architecture.md). **D-143 :**
- instrumentiste assignée : uniquement tant que l'encodage lui est ouvert (statuts
  `ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS|DECLARED`, jamais avant le début de la mission,
  jamais après soumission) ;
- manager/admin : toujours, **sauf** encodage verrouillé (`VALIDATED`) ou facturé — une
  correction après validation passe par `reopen`.

**Body JSON (tous champs optionnels, sémantique PATCH) :**

```json
{
  "actualStartAt": "2026-09-01T08:05:00+02:00",
  "actualEndAt": "2026-09-01T10:20:00+02:00",
  "actualDurationMinutes": null,
  "hoursSource": "INSTRUMENTIST"
}
```

**Règle de cohérence (backend seul garant, jamais côté frontend) :**
- **D-143 — encodage progressif :** un horaire seul (typiquement le début, le matin) est
  accepté comme brouillon ; il ne décrit aucune durée et ne permet pas de soumettre
  (`POST .../encoding/complete` → `422 ENCODING_INCOMPLETE`).
- Si les deux sont connus, `actualDurationMinutes` est **toujours dérivée**
  (`round((end - start) / 60)`, heures prestées = fin − début) — jamais deux sources de vérité.
- **D-146 bis :** aucune pause. `breakMinutes` n'est plus exposé ; s'il est encore envoyé
  par un ancien client, il est ignoré (ni enregistré, ni déduit).
- Fournir en plus une `actualDurationMinutes` explicite qui contredit cette dérivation
  est un `422`, jamais une acceptation silencieuse.

**Réponse — 200 :** même forme que le `GET`.

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non autorisé |
| `422` | `actualEndAt ≤ actualStartAt`, ou durée contradictoire |

### `POST /api/missions/{id}/execution/remind`

**D-136** — « Rappeler les heures » depuis le cockpit Suivi des encodages : demande à
l'instrumentiste de renseigner ses heures **réellement prestées**. Distinct de
`POST /api/missions/{id}/encoding/remind` (D-120, finalisation de l'encodage). Ne mute aucun
statut.

**AuthZ :** `MissionVoter::HOURS_REMIND` — Manager/Admin, et
`MissionHoursReminderPolicy::isReminderRelevant()` (voir §12, action `remind_hours`).

**Body :** aucun.

**Effets backend :**
- Audit `MISSION_HOURS_MANUAL_REMINDER_SENT` (acteur, instrumentiste visé) et mise en file de
  `MissionHoursReminderMessage` (transport `async`) **dans la même transaction**.
- Asynchrone (`MissionHoursReminderMessageHandler`) : Push d'abord, repli email
  (`emails/mission_hours_reminder.html.twig`) si le Push n'est pas livrable ; chaque canal
  tracé dans `OutboundNotification` (type `MISSION_HOURS_REMINDER`). Un échec d'envoi est
  journalisé, jamais remonté. Rien n'est envoyé si l'instrumentiste a changé entre-temps.
- Pas de filtrage par préférences (action explicite d'un manager, comme D-120).
- Aucune donnée patient : date de la mission et lien uniquement.

**Réponse :** `MissionDetailDto` (`200`).

**Erreurs :**

| Code | Description |
|---|---|
| `403` | Non manager, ou rappel non pertinent (heures réelles déjà présentes, mission non terminée, sans instrumentiste, statut hors fenêtre, encodage verrouillé/facturé) |
| `404` | Mission inexistante |

### Endpoints legacy conservés (mêmes URLs, délégués au nouveau modèle)

| Endpoint | Notes |
|---|---|
| `PATCH /api/missions/{id}/service` | `hours` (décimal, heures) converti en `actualDurationMinutes` (entier, minutes) à l'entrée. `consultationFeeApplied`/`status` acceptés sans erreur (compatibilité payload) mais ignorés — champs financiers morts. |
| `POST /api/services/{serviceId}/disputes` | `serviceId` = id de `MissionExecution` (renommage interne, URL inchangée). `403` si `serviceId` introuvable. `400` si une contestation `OPEN` existe déjà. |
| `GET /api/disputes` | Manager/admin uniquement. Filtrage `?status=`. |
| `PATCH /api/disputes/{id}` | Manager/admin uniquement — traite/résout. |

### Permissions (`MissionExecutionVoter`)

| Rôle | VIEW | UPDATE | DISPUTE_CREATE | DISPUTE_MANAGE |
|---|---|---|---|---|
| Manager/Admin | ✓ | ✓ | — | ✓ |
| Instrumentiste assigné | ✓ | ✓ | — | — |
| Chirurgien de la mission | ✓ | — | ✓ | — |
| Autre | — | — | — | — |

### Audit

`MISSION_EXECUTION_CREATED` (première déclaration), `MISSION_EXECUTION_UPDATED`
(changement hors durée — ex. `hoursSource` seul), `MISSION_EXECUTION_DURATION_CHANGED`
(la durée effective change), `MISSION_EXECUTION_DISPUTE_OPENED`,
`MISSION_EXECUTION_DISPUTE_RESOLVED`, `MISSION_EXECUTION_DISPUTE_REJECTED`. Idempotent :
un `PATCH` sans changement réel n'écrit aucun `AuditEvent` supplémentaire.

---

## 34. Historisation des tarifs (EPIC Exécution & Valorisation, Lot 2, D-072)

Voir D-072 (`docs/decisions.md`) et `docs/architecture.md` (§6, "Flux historisation des
tarifs") pour le modèle complet et la convention temporelle
(`validFrom` inclusif / `validTo` exclusif — **changement de convention** par rapport à
Lot 1). Résumé des changements sur `/api/firms/{id}/pricing-rules` en §30 ci-dessus ;
cette section documente en détail les endpoints nouveaux/modifiés.

### `POST /api/firms/{id}/pricing-rules/{ruleId}/replace`

Voir §24.2 pour le détail complet (body, contraintes, erreurs) — c'est là qu'il vit
historiquement dans la doc facturation firmes.

### Tarifs instrumentistes historisés — `/api/instrumentists/{userId}/rates`

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement (§11 du
lot : "les tarifs relèvent uniquement du manager/admin", jamais l'instrumentiste
lui-même). Réutilise le voter existant plutôt qu'un nouveau, même périmètre que les
règles tarifaires firmes.

> **D-172 — l'interface n'utilise plus l'endpoint legacy** (section « Ancien flux » retirée
> de la fiche instrumentiste) ; il reste en place, sans appelant frontend, et
> `User.hourlyRate`/`consultationFee` ne sont lus par aucun calcul financier.
>
> **Coexistence avec l'endpoint legacy** `PATCH /api/instrumentists/{id}/rates`
> (inchangé, écrit directement `User.hourlyRate`/`consultationFee`, autosave manager) :
> chevauchement de préfixe d'URL assumé et documenté (`PATCH .../rates` légexistant vs
> `GET`/`POST .../rates` nouveaux, `PATCH .../rates/{id}` nouveau avec segment
> supplémentaire) — aucune collision de routage réelle (Symfony résout sans ambiguïté),
> mais source de confusion potentielle à résoudre dans un futur lot (voir "Risque connu"
> dans D-072).

#### `GET /api/instrumentists/{userId}/rates`

**Query params :** `?rateType=HOURLY_RATE|CONSULTATION_FEE` (optionnel, sinon tout
l'historique). Trié par `validFrom` décroissant.

**Réponse — 200 :**

```json
[
  { "id": 5, "instrumentist": { "id": 12 }, "rateType": "HOURLY_RATE", "amount": "50.00", "currency": "EUR", "validFrom": "2026-08-01", "validTo": null },
  { "id": 3, "instrumentist": { "id": 12 }, "rateType": "HOURLY_RATE", "amount": "45.00", "currency": "EUR", "validFrom": "2026-01-01", "validTo": "2026-08-01" }
]
```

#### `POST /api/instrumentists/{userId}/rates`

Crée la première règle sur une cible (ou une règle future). Bascule automatiquement
entre `createInitialRate()` (`validFrom` absent, aujourd'hui, ou passé) et
`scheduleRate()` (`validFrom` strictement future) selon la date fournie.

**Body JSON :**

```json
{ "rateType": "HOURLY_RATE", "amount": 45, "currency": "EUR", "validFrom": "2026-01-01", "validTo": null }
```

`validFrom` par défaut : aujourd'hui si omis. `currency` par défaut : `EUR`.

**Réponse — 201 :** la règle créée. **Erreurs :** `409 INSTRUMENTIST_RATE_PERIOD_OVERLAP` si chevauchement.

#### `PATCH /api/instrumentists/{userId}/rates/{id}`

Restreint aux tarifs **futurs** (`validFrom` strictement postérieure à aujourd'hui) —
`409 INSTRUMENTIST_RATE_IMMUTABLE` sinon.

**Body JSON (tous champs optionnels) :** `{ "amount": 48, "currency": "EUR", "validFrom": "2026-09-01", "validTo": null }`

#### `DELETE /api/instrumentists/{userId}/rates/{id}`

Restreint aux tarifs futurs — `409 INSTRUMENTIST_RATE_IMMUTABLE` sinon. Seule
suppression physique légitime (le tarif n'a jamais été applicable).

#### `POST /api/instrumentists/{userId}/rates/{id}/replace`

Le cas principal — même mécanique atomique que `.../pricing-rules/{id}/replace`.

**Body JSON :** `{ "amount": 50, "currency": "EUR", "effectiveFrom": "2026-08-01" }`

**D-172 :** `effectiveFrom` peut être **passée** (toujours strictement postérieure au début du
tarif actuel). Refusé en entier (`409 INSTRUMENTIST_RATE_LOCKED_PERIOD`, missions citées)
si un calcul `LOCKED` porte une ligne de cet instrumentiste et de ce type dans la période
concernée.

**Réponse — 201 :** le nouveau tarif, plus `staleCalculations` (calculs non verrouillés de la
période qui portent encore l'ancien tarif, à recalculer ; `[]` si `effectiveFrom` ≥ aujourd'hui).

#### `POST /api/instrumentists/{userId}/rates/{id}/effective-date` (D-172)

Date de prise d'effet d'une version (en vigueur ou passée), **rétroactive comprise**.
Déplace la frontière avec la version précédente (celle dont `validTo` = l'ancien
`validFrom`), qui s'arrête désormais à la nouvelle date ; aucune version n'est supprimée.

**Body JSON :** `{ "validFrom": "2026-10-01", "dryRun": true }`

- `dryRun: true` : rien n'est écrit, l'impact est renvoyé.
- Refus `409 INSTRUMENTIST_RATE_IMMUTABLE` : date identique, date ≥ fin de ce tarif, ou date
  ≤ début du tarif précédent (il disparaîtrait de l'historique).
- Refus `409 INSTRUMENTIST_RATE_LOCKED_PERIOD` : un calcul `LOCKED` (facture ou relevé émis)
  utilise la période dont le tarif change — rien n'est écrit.
- Audit `INSTRUMENTIST_RATE_EFFECTIVE_DATE_CHANGED` (ancienne/nouvelle date, version
  précédente et son ancienne/nouvelle fin, calculs devenus obsolètes).

**Réponse — 200 :**

```json
{
  "dryRun": false,
  "rate": { "id": 12, "rateType": "HOURLY_RATE", "amount": "65.00", "currency": "EUR", "validFrom": "2026-10-01", "validTo": null, "instrumentist": { "id": 18 } },
  "previousRate": { "id": 8, "amount": "0.00", "validFrom": "2026-09-07", "validTo": "2026-10-01" },
  "oldValidFrom": "2026-10-11",
  "newValidFrom": "2026-10-01",
  "period": { "from": "2026-10-01", "to": "2026-10-11" },
  "lockedCalculations": [],
  "staleCalculations": [{ "calculationId": 27, "missionId": 1039, "missionDate": "2026-10-01", "status": "CALCULATED" }]
}
```

**Calculs devenus obsolètes.** Aucun recalcul automatique. Le calcul (`GET .../financial-calculations`)
sert `tariffStaleReason` (texte) tant que le tarif applicable à la date de la mission n'est plus
celui figé dans la ligne ; il n'est alors ni approuvable ni verrouillable
(`409 FINANCIAL_CALCULATION_INELIGIBLE` avec cette raison) — seul « Recalculer » reste possible.
Un calcul `LOCKED` n'est jamais signalé ni modifié.

### Audit

`PRICING_RULE_CREATED`/`_SCHEDULED`/`_REPLACED`/`_FUTURE_UPDATED`/`_FUTURE_CANCELLED`
et `INSTRUMENTIST_RATE_CREATED`/`_SCHEDULED`/`_REPLACED`/`_FUTURE_UPDATED`/
`_FUTURE_CANCELLED` — via `AuditService::recordGlobal()` (nouveau : `AuditEvent.mission`
est désormais nullable pour ces événements catalogue, sans Mission à rattacher).
Payload : acteur, ancien/nouveau montant, devise, date d'effet, périmètre métier
(firme+cible ou instrumentiste+type).

---

## 35. Valorisation financière — FinancialCalculation (EPIC Exécution & Valorisation, Lot 3, D-073)

Voir D-073 (`docs/decisions.md`) et `docs/architecture.md` pour le modèle complet,
la machine à états, la politique d'arrondi et la résolution des tarifs. Ce lot ne
bascule ni `FirmInvoice` ni `InstrumentistStatement` — le moteur fonctionne en
parallèle, aucun document financier existant n'est affecté.

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement, même
périmètre que §34. Jamais exposé à l'instrumentiste ni au chirurgien.

### `POST /api/missions/{missionId}/financial-calculations`

Premier calcul d'une mission. Verrouille la mission (pessimiste), vérifie l'éligibilité
(`VALIDATED`, instrumentiste assigné, aucun calcul actif existant), résout tous les
tarifs, construit les lignes.

**Réponse — 201 :** le calcul créé (`version: 1`, `status: "CALCULATED"`).

**Erreurs :**
- `409 FINANCIAL_CALCULATION_INELIGIBLE` — mission pas `VALIDATED`, pas d'instrumentiste,
  ou un calcul actif existe déjà (utiliser `/recalculate`).
- `422 FINANCIAL_CALCULATION_ANOMALIES` — un ou plusieurs tarifs manquants ; `violations`
  contient chaque anomalie (`code`/`message`/`context`) : `MISSING_PRIMARY_FIRM`,
  `MISSING_INTERVENTION_TYPE`, `MISSING_FIRM_INTERVENTION_RATE`,
  `MISSING_FIRM_MATERIAL_RATE`, `MISSING_INSTRUMENTIST_RATE`,
  `INVALID_EFFECTIVE_DURATION`, `MISSING_REPRESENTATIVE_PRESENCE_ANSWER` (D-101 — la
  question "délégué présent ?" est pertinente pour cette prestation mais n'a jamais été
  répondue). Aucun calcul persisté dans ce cas.

### `GET /api/missions/{missionId}/financial-calculations`

Liste tous les calculs de la mission (toutes versions, triées croissant) — historique
complet, y compris `SUPERSEDED`/`CANCELLED`.

### `GET /api/financial-calculations/{id}`

Détail d'un calcul : statut, version, date effective, lignes complètes (snapshots
inclus), totaux par devise. **D-101** — chaque ligne expose désormais aussi
`grossAmount` (toujours renseigné — montant avant toute politique délégué),
`adjustmentAmount` (toujours renseigné, `"0.00"` = aucun ajustement — `totalAmount =
grossAmount + adjustmentAmount`), et `warnings` (`{code, message}[]`, non bloquant,
ex. `STALE_REPRESENTATIVE_PRESENCE_ANSWER`). `snapshot` gagne
`representativePresentSnapshot`, `representativePolicySnapshot`,
`adjustmentReasonSnapshot` (texte humain expliquant l'ajustement, `null` si aucun) et,
pour les lignes matériel, `billingStatusSnapshot`. Consommé par
`FinancialCalculationCard.tsx` (détail de calcul dépliable par ligne, accessible depuis
`MissionDetailPage`).

### `POST /api/financial-calculations/{id}/recalculate`

Recalcul explicite (jamais implicite) tant que le calcul actif de la mission n'est pas
`LOCKED`. L'ancien calcul passe `SUPERSEDED` (jamais muté), le nouveau `CALCULATED`
avec `version + 1`.

**Réponse — 201 :** le nouveau calcul. **Erreurs :** `409 FINANCIAL_CALCULATION_INELIGIBLE`
(pas de calcul existant, ou calcul actif déjà `LOCKED`) ; `422 FINANCIAL_CALCULATION_ANOMALIES`
(mêmes codes que ci-dessus — l'ancien calcul reste actif, inchangé, si le recalcul échoue).

### `POST /api/financial-calculations/{id}/approve`

`CALCULATED → APPROVED`. **Erreurs :** `409 FINANCIAL_CALCULATION_INELIGIBLE` si le
calcul n'est pas `CALCULATED`, ou (**D-153**) s'il est obsolète (`obsolete: true`).

### `POST /api/financial-calculations/{id}/lock`

`APPROVED → LOCKED`. Un calcul `LOCKED` ne peut plus être recalculé ni annulé — et bloque
désormais la réouverture de l'encodage de la mission (`POST .../encoding/reopen`, §32,
`409` si un calcul `LOCKED` existe). **Erreurs :** `409 FINANCIAL_CALCULATION_INELIGIBLE`
si le calcul n'est pas `APPROVED`, ou (**D-153**) s'il est obsolète.

### Forme d'un calcul (toutes réponses)

```json
{
  "id": 39, "missionId": 257, "version": 1, "status": "CALCULATED",
  "effectiveAt": "2026-06-01", "currencyPolicy": "PER_CURRENCY_NO_CONVERSION",
  "calculatedAt": "2026-06-01T12:00:00+00:00", "calculatedBy": 12,
  "approvedAt": null, "approvedBy": null, "lockedAt": null,
  "cancelledAt": null, "cancelledBy": null,
  "supersededAt": null, "supersededByCalculationId": null,
  "obsolete": false, "encodingReopenedAt": null,
  "totalsByCurrency": { "EUR": { "FIRM": "340.00", "INSTRUMENTIST": "90.00" } },
  "lines": [
    {
      "id": 49, "beneficiaryType": "FIRM", "beneficiaryFirmId": 5, "beneficiaryInstrumentistId": null,
      "lineType": "FIRM_INTERVENTION_FEE", "sourceType": "MISSION_INTERVENTION",
      "descriptionSnapshot": "[LCA] LCA primaire", "quantity": "1.0000", "durationMinutes": null,
      "unitAmount": "180.00", "totalAmount": "180.00", "currency": "EUR", "effectiveAt": "2026-06-01",
      "snapshot": { "pricingRuleId": 727, "ruleType": "INTERVENTION_FEE", "firmId": 5, "firmNameSnapshot": "…", "interventionTypeId": 8, "interventionCodeSnapshot": "LCA", "interventionLabelSnapshot": "LCA primaire" }
    }
  ]
}
```

`totalsByCurrency` regroupe par devise puis par type de bénéficiaire — jamais d'addition
entre devises différentes (D-073). `snapshot` porte la vérité historique complète (nom de
firme/instrumentiste/intervention au moment du calcul) — une suppression/modification
future du catalogue ne rend jamais un ancien calcul incompréhensible.

### Audit

`FINANCIAL_CALCULATION_CREATED`/`_RECALCULATED`/`_APPROVED`/`_LOCKED`/`_SUPERSEDED`/
`_CANCELLED`/`_FAILED` — mission-scopés (`AuditService::record()`, contrairement aux
événements tarifaires du Lot 2). Payload : id calcul, version, statut, date effective,
totaux par devise ; `_FAILED` porte la liste structurée des anomalies ; `_RECALCULATED`
porte l'id du calcul précédent.

---

## 36. Facturation firme et décompte instrumentiste — FinancialCalculation (EPIC Exécution & Valorisation, Lot 4, D-074 ; unifié D-121)

Voir D-074/D-121 (`docs/decisions.md`) et `docs/architecture.md` pour le modèle complet.

**Chemin unique depuis D-121 (2026-09-14) :** `FirmInvoiceService`/
`InstrumentistStatementService` ne consomment plus que des `FinancialCalculationLine`
déjà valorisées et figées (Lot 3) — plus jamais de résolution de `PricingRule`/
`InstrumentistRate` au moment de la génération. Le chemin legacy (`POST .../preview`,
`POST` racine — recalcul à la génération) a été **supprimé** : aucune facture/décompte
n'avait jamais été produit par ce chemin en production (vérifié sur une copie assainie
avant suppression, voir D-121). Les champs `legacySource`/`FirmInvoiceLine::isLegacy()`/
`InstrumentistStatementLine::isLegacy()` restent en base (nullable, jamais retirés) pour
tout document historique qui en porterait un, mais aucun document actuel n'en a.

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement.

### Factures firmes

#### `GET /api/firm-invoices/eligible-lines`

**Query params :** `firmId` (requis), `currency` (défaut `EUR`), `periodStart`,
`periodEnd` (requis, `Y-m-d` ; un instant ISO 8601 est ramené à sa date Europe/Brussels —
D-123, corrige le décalage d'un jour de l'ancien envoi `toISOString()`). Lecture seule, ne réserve rien. Filtre sur
`FinancialCalculationLine.effectiveAt`, calculs `APPROVED`/`LOCKED` uniquement, lignes
`FIRM_INTERVENTION_FEE`/`FIRM_MATERIAL_FEE` non encore rattachées.

**Réponse — 200 (lignes trouvées) :**

```json
{
  "firm": { "id": 5, "name": "Medacta" },
  "currency": "EUR",
  "period": { "start": "2026-06-01", "end": "2026-06-30" },
  "lines": [
    { "id": 49, "financialCalculationId": 39, "financialCalculationVersion": 1, "missionId": 257, "lineType": "FIRM_INTERVENTION_FEE", "descriptionSnapshot": "[LCA] LCA primaire", "quantity": "1.0000", "unitAmount": "180.00", "totalAmount": "180.00", "currency": "EUR", "effectiveAt": "2026-06-15" }
  ],
  "totalAmount": "180.00"
}
```

**Réponse — 200 (aucune ligne — D-121, §6) :** `lines: []` est accompagné d'un objet
`diagnostic`, jamais un simple tableau vide silencieux :

```json
{
  "firm": { "id": 5, "name": "Medacta" },
  "currency": "EUR",
  "period": { "start": "2026-06-01", "end": "2026-06-30" },
  "lines": [],
  "totalAmount": "0.00",
  "diagnostic": {
    "code": "NO_ELIGIBLE_LINES",
    "validatedMissionCount": 0,
    "calculationCount": 0,
    "calculatedCount": 0,
    "approvedCount": 0,
    "lockedCount": 0,
    "missingPricingCount": 0,
    "currencyMismatchCount": 0,
    "alreadyInvoicedCount": 0,
    "reasons": ["NO_VALIDATED_MISSIONS"]
  }
}
```

Codes stables dans `reasons[]` (plusieurs si applicable) : `NO_VALIDATED_MISSIONS` (aucune
mission validée sur la période pour cette firme — l'encodage doit d'abord être revu),
`NO_FINANCIAL_CALCULATIONS` (missions validées mais `calculate()` jamais lancé),
`CALCULATIONS_PENDING_APPROVAL` (`calculatedCount` calculs `CALCULATED` en attente
d'approbation), `MISSING_PRICING` (`missingPricingCount` missions dont le dernier
`calculate()` a échoué faute de `PricingRule`/`InstrumentistRate` — lu depuis l'historique
d'audit `FINANCIAL_CALCULATION_FAILED`, jamais un nouvel appel au moteur), `CURRENCY_MISMATCH`
(lignes existantes mais dans une autre devise), `ALREADY_INVOICED` (toutes les lignes de la
période sont déjà rattachées à un document), `NO_LINES_FOR_BENEFICIARY` (calcul
`APPROVED`/`LOCKED` existant mais sans ligne pour cette firme — décision commerciale
`feeApplicable = false`, état valide). Calculé uniquement à partir de `COUNT()` sur données
déjà persistées — jamais un recalcul tarifaire, jamais présent quand `lines` est non vide
(coût nul sur le chemin heureux).

#### ~~`POST /api/firm-invoices/from-financial-calculations`~~ — supprimé (D-137)

La génération directe d'une facture `GENERATED` sans brouillon n'existe plus (route,
méthode `FirmInvoiceService::createFromEligibleLines()` et fonction frontend supprimées) :
toute facture firme naît d'un brouillon — `POST /api/firm-invoices/drafts` puis
`POST /api/firm-invoices/{id}/generate` (§24.3.2), qui appliquent la même revalidation sous
verrou et les mêmes codes d'erreur, puis verrouillent les calculs à la génération. Un appel
à l'ancienne route renvoie 404/405 et ne crée rien. (Le flux instrumentiste
`POST /api/instrumentist-statements/from-financial-calculations` est distinct et inchangé.)

#### `POST /api/firm-invoices/{id}/cancel`

**Body JSON (optionnel) :** `{ "reason": "..." }`

`GENERATED → CANCELLED` uniquement (« Facture annulée » ; un brouillon s'abandonne via
`/abandon` → `ABANDONED`, D-137) — libère physiquement les lignes documentaires
rattachées (la `FinancialCalculationLine` redevient sélectionnable dans un nouveau
document) mais **ne déverrouille jamais** le calcul associé. `SENT`/`PAID` : refusé.

**Réponse — 200 :** la facture annulée (`lines: []`). **Erreurs :**
`409 DOCUMENT_ALREADY_ISSUED` si `SENT`/`PAID` ; `409 INVOICE_STATUS_TRANSITION_INVALID` si
`DRAFT`/`ABANDONED`/`CANCELLED` (un brouillon s'abandonne via `/abandon`).

### Décomptes instrumentistes

Même principe, symétrique (même forme de `diagnostic` ci-dessus quand `lines: []`) :

- `GET /api/instrumentist-statements/eligible-lines?instrumentistId=&currency=&year=&month=`
- `POST /api/instrumentist-statements/from-financial-calculations` — body :
  `{ "instrumentistId": 12, "currency": "EUR", "year": 2026, "month": 6, "selectedFinancialCalculationLineIds": [51] }`
- `POST /api/instrumentist-statements/{id}/cancel`

Période = mois calendaire, filtrée sur `FinancialCalculationLine.effectiveAt`. Lignes
`INSTRUMENTIST_HOURLY`/`INSTRUMENTIST_CONSULTATION_FEE` uniquement — aucun accès à
`User.hourlyRate`/`consultationFee`, aucune relecture de `MissionExecution`.

### Champs additionnels (factures et décomptes, réponses `list`/`get`/`create`)

Documents : `currency`, `legacySource` (`false` pour tout document créé depuis D-121 ;
`true` réservé à un éventuel document historique antérieur — aucun en pratique). Lignes :
`currency`, `unitSnapshot`, `financialCalculationLineId` (`null` uniquement pour une ligne
historique legacy), `financialCalculationVersion`, `legacy` (bool).

### Audit

`FIRM_INVOICE_CREATED_FROM_CALCULATION`/`_ISSUED`/`_CANCELLED` et
`INSTRUMENTIST_STATEMENT_CREATED_FROM_CALCULATION`/`_ISSUED`/`_CANCELLED` —
`AuditService::recordGlobal()` (document multi-mission, pas d'AuditEvent mission-scopé).
`_ISSUED` est émis sur la transition `SENT` existante (`markSent()`) — c'est le vrai point
d'engagement vis-à-vis du tiers dans ce produit, pas la création (voir D-074). Payload : id
document, bénéficiaire, devise, période, ids de lignes/calculs financiers consommés ou
libérés, total, motif d'annulation le cas échéant.

---

## 37. Émission et paiement des documents financiers (EPIC Exécution & Valorisation, Lot 5, D-075)

Voir D-075 (`docs/decisions.md`) et `docs/architecture.md` pour le modèle complet. Les
endpoints existants (`GET /{id}`, `/pdf`, `/send`, `/mark-paid`, `/eligible-lines`,
`/from-financial-calculations` — supprimé côté firme par D-137, remplacé par le brouillon —,
`/cancel` — §24/§25/§36 ci-dessus) restent inchangés. Cette
section documente les endpoints **additifs** du cycle de vie financier après génération.

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement. Aucun
accès instrumentiste (ni lecture, ni saisie) : aucun droit de consultation personnelle
n'existait avant ce lot sur ces documents.

### `POST /api/firm-invoices/{id}/issue` · `POST /api/instrumentist-statements/{id}/issue`

`GENERATED → SENT` explicite — miroir exact de `POST .../send` pour la transition
(numéro attribué si absent, `sentAt`, audit `FIRM_INVOICE_ISSUED`/
`INSTRUMENTIST_STATEMENT_ISSUED`) mais **sans envoi d'email** : `issue()` finalise le
document, `/send` finalise **et** notifie le tiers par email.

**Réponse — 200 :** le document (`status: "SENT"`). **Erreurs :** `409 CONFLICT` si le
document n'est pas `GENERATED`.

### `GET /api/firm-invoices/{id}/payments` · `GET /api/instrumentist-statements/{id}/payments`

Historique complet des paiements enregistrés (jamais modifiés, jamais supprimés),
triés par `paidAt` croissant.

### `POST /api/firm-invoices/{id}/payments` · `POST /api/instrumentist-statements/{id}/payments`

**Body JSON :** `{ "amount": "300.00", "currency": "EUR", "paidAt": "2026-06-20", "method": "BANK_TRANSFER", "reference": "REF-XYZ", "comment": "..." }`

`currency` par défaut : celle du document. `method` : `BANK_TRANSFER`/`CASH`/`OTHER`.
Revérifie tout sous verrou pessimiste sur le document (§19 du lot) — jamais de
confiance dans un solde lu avant l'appel.

**Réponse — 201 :** le paiement créé.

**Erreurs :**
- `409 DOCUMENT_NOT_ISSUED` — le document n'est pas `SENT`.
- `422 PAYMENT_EXCEEDS_REMAINING` — le montant dépasse le solde restant dû (aucun
  paiement partiel accepté en compensation).
- `422 PAYMENT_CURRENCY_MISMATCH` — devise différente de celle du document (aucune
  conversion).

### Champs additionnels (factures et décomptes, réponses `list`/`get`/`create`/`issue`)

`grossAmount` (= `totalAmount`, montant brut gelé), `paidAmount`, `remainingAmount`,
`paymentStatus` (`UNPAID`/`PARTIALLY_PAID`/`PAID` — **jamais** une valeur de `status`,
voir D-075 pour la séparation documentaire/financière). Détail (`get`) : `payments[]`
(voir forme ci-dessous).

### Forme d'un paiement

```json
{
  "id": 12, "documentType": "FIRM_INVOICE", "documentId": 39,
  "amount": "300.00", "currency": "EUR",
  "paidAt": "2026-06-20", "recordedAt": "2026-06-20T14:32:00+00:00", "recordedBy": 7,
  "reference": "REF-XYZ", "method": "BANK_TRANSFER", "comment": null,
  "createdAt": "2026-06-20T14:32:00+00:00"
}
```

### Audit

`DOCUMENT_PAYMENT_RECORDED` (systématique, un par paiement) + `DOCUMENT_PARTIALLY_PAID`
ou `DOCUMENT_FULLY_PAID` (selon le solde résultant, jamais les deux) —
`AuditService::recordGlobal()`, générique aux deux types de document
(`Payment.documentType` les distingue dans le payload). Contenu : acteur, montant,
devise, référence, méthode, document, ancien/nouveau `PaymentStatus`.

---

## 38. Corrections financières additives (EPIC Exécution & Valorisation, Lot 6, D-076)

Voir D-076 (`docs/decisions.md`) et `docs/architecture.md` pour le modèle complet. Tous
les endpoints des §36-37 ci-dessus restent inchangés. Cette section documente les
endpoints **additifs** pour corriger un document déjà `SENT`/`PAID` sans jamais le
réécrire.

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement.

### `POST /api/firm-invoices/{id}/credit-notes` · `POST /api/instrumentist-statements/{id}/credit-notes`

Crée une note de crédit (`documentType: "CREDIT_NOTE"`) rattachée au document
`{id}` (doit être `STANDARD` et `SENT`/`PAID`). Reste `GENERATED` (brouillon, sans
numéro, sans effet sur le solde) jusqu'à son émission explicite (voir plus bas).

**Body JSON :**
```json
{
  "lines": [
    {
      "originalDocumentLineId": 145,
      "reasonCode": "WRONG_QUANTITY",
      "description": "Quantité corrigée de 3 à 2",
      "quantity": "1",
      "unitAmount": "100.00"
    }
  ],
  "comment": "ajustement demandé par le client"
}
```

`originalDocumentLineId` nullable — absent pour un ajustement documentaire global (rare,
toujours soumis à la limite §22). `reasonCode` : `WRONG_QUANTITY`/`WRONG_RATE`/
`WRONG_DURATION`/`DUPLICATE_LINE`/`OMITTED_LINE`/`WRONG_BENEFICIARY`/
`COMMERCIAL_ADJUSTMENT`/`OTHER` (`OTHER` exige un `comment` non vide sur la ligne).
`missionId`/`financialCalculationLineId` optionnels par ligne (traçabilité — jamais de
recalcul, jamais de réutilisation d'une ligne financière déjà consommée).

**Réponse — 201 :** la note de crédit créée (détail complet, `status: "GENERATED"`,
`number: null`).

**Erreurs :**
- `409 CORRECTION_NOT_ELIGIBLE` — document racine `GENERATED` (utiliser `/cancel`),
  document déjà une correction, ou statut non `SENT`/`PAID`.
- `422 CORRECTION_VALIDATION_FAILED` — une ou plusieurs lignes invalides (`violations[]`
  détaille chaque anomalie : `CREDIT_EXCEEDS_ORIGINAL_LINE`, `NET_AMOUNT_NEGATIVE`,
  `MISSING_OTHER_COMMENT`, `INVALID_QUANTITY`, `INVALID_UNIT_AMOUNT`,
  `ORIGINAL_LINE_NOT_FOUND`, `ORIGINAL_LINE_NOT_IN_ROOT`, `MISSING_MISSION`,
  `FINANCIAL_CALCULATION_LINE_NOT_FOUND`, `FINANCIAL_CALCULATION_LINE_ALREADY_ASSIGNED`,
  `EMPTY_CORRECTION`) — aucun document partiel créé.

### `POST /api/firm-invoices/{id}/debit-notes` · `POST /api/instrumentist-statements/{id}/debit-notes`

Même contrat que `/credit-notes` (`documentType: "DEBIT_NOTE"`) — aucune limite liée au
montant d'une ligne d'origine (§23 du lot), mais une ligne sans
`originalDocumentLineId` doit fournir `missionId` (§10 : ligne oubliée).

### `GET /api/firm-invoices/{id}/corrections` · `GET /api/instrumentist-statements/{id}/corrections`

Liste toutes les corrections (`CREDIT_NOTE`/`DEBIT_NOTE`, tout statut) rattachées au
document `{id}`, triées par `createdAt` croissant. Réponse : détail complet de chaque
correction (même forme que `GET /{id}`).

### `POST /api/firm-invoice-corrections/{id}/issue` · `POST /api/instrumentist-statement-corrections/{id}/issue`

Émet une correction : `GENERATED → SENT`, attribue son numéro définitif
(`FIRM-CN-YYYY-NNN`/`FIRM-DN-YYYY-NNN`/`STMT-CN-YYYY-NNN`/`STMT-DN-YYYY-NNN`), et
c'est **seulement à partir de ce moment** qu'elle influence le solde net du document
racine (voir §12/§17 de D-076). Contrôleurs dédiés — la ressource "correction" n'est
pas adressable sous `/api/firm-invoices`/`/api/instrumentist-statements` (id partagé
avec le document racine).

**Réponse — 200 :** la correction émise (`status: "SENT"`, `number` non `null`).
**Erreurs :** `404 NOT_FOUND` si `{id}` n'est pas une correction existante.

### `POST /api/firm-invoices/{id}/refunds` · `POST /api/instrumentist-statements/{id}/refunds`

Enregistre un remboursement (nouveau `Payment` `direction: "OUTBOUND"`, append-only —
jamais une modification d'un paiement existant) sur le document racine `{id}`.

**Body JSON :** identique à `POST .../payments` (§37) — `{ "amount", "currency",
"paidAt", "method", "reference", "comment" }`.

**Réponse — 201 :** le remboursement créé (même forme qu'un paiement, voir §37, avec
`direction: "OUTBOUND"`).

**Erreurs :**
- `422 REFUND_EXCEEDS_OVERPAID` — le montant dépasse le trop-perçu réel
  (`overpaidAmount`, recalculé sous verrou).
- `422 PAYMENT_CURRENCY_MISMATCH` — devise différente de celle du document.

### Champs additionnels (factures et décomptes, toutes réponses)

`documentType` (`STANDARD`/`CREDIT_NOTE`/`DEBIT_NOTE`), `correctsDocumentId` (`null`
pour un document `STANDARD`). Modèle financier étendu (remplace `grossAmount`/
`paidAmount`/`remainingAmount` du §37, rétrocompatibles — `grossAmount` reste un alias
de `originalGrossAmount`) : `originalGrossAmount`, `creditNotesAmount`,
`debitNotesAmount`, `netDocumentAmount`, `paidAmount`, `refundedAmount`,
`remainingAmount`, `overpaidAmount`, `paymentStatus`. Détail (`get`) : chaque ligne
expose en plus `reasonCode`/`originalDocumentLineId` ; un document `STANDARD` expose en
plus `corrections[]` (résumé : `id`/`documentType`/`status`/`number`/`totalAmount`).

### Audit

`CREDIT_NOTE_CREATED`/`DEBIT_NOTE_CREATED` (création), `FINANCIAL_CORRECTION_ISSUED`
(émission, en plus de `FIRM_INVOICE_ISSUED`/`INSTRUMENTIST_STATEMENT_ISSUED` déjà émis
par la transition elle-même), `DOCUMENT_NET_BALANCE_CHANGED` (uniquement si le solde
net change réellement à l'émission), `REFUND_RECORDED`.

---

## 39. Statistiques financières manager (EPIC Pilotage financier, Lot 7, D-077)

Voir D-077 (`docs/decisions.md`) et `docs/architecture.md` pour le modèle complet.
Socle en lecture seule — aucun endpoint existant modifié.

**AuthZ (toutes routes) :** `BillingVoter::MANAGE` — manager/admin uniquement.
**Audit :** aucun (§28 du lot — la consultation ne pollue pas le journal d'audit).

### Filtres communs (§6 du lot)

Query params partagés par tous les endpoints ci-dessous :

| Paramètre | Type | Défaut | Note |
|---|---|---|---|
| `from` | ISO 8601 | `1970-01-01` (timezone métier) | inclusif |
| `to` | ISO 8601 | `9999-12-31` (timezone métier) | exclusif |
| `siteId` | int | absent = tous | |
| `surgeonId` | int | absent = tous | |
| `instrumentistId` | int | absent = tous | |
| `firmId` | int | absent = tous | |
| `interventionTypeId` | int | absent = tous | |
| `currency` | ISO 4217 (3 lettres) | absent = toutes | |

Un filtre absent signifie "tous". Un filtre invalide (période incohérente, id non
numérique, devise malformée) retourne `422 VALIDATION_FAILED`.

**Pagination/tri** (endpoints de classement et drill-down uniquement, §30 du lot) :
`page` (défaut 1), `limit` (défaut 20, max 100, ou 100 pour `/top-materials`),
`sortBy` (whitelist stricte par endpoint, voir ci-dessous), `sortDirection`
(`ASC`/`DESC`, défaut `DESC`). Une valeur `sortBy`/`sortDirection`/`granularity` hors
whitelist retourne `422 VALIDATION_FAILED`.

### `GET /api/financial-statistics/overview`

Vue d'ensemble par devise (§7 du lot).

**Réponse — 200 :**
```json
{
  "from": "1970-01-01T00:00:00+01:00",
  "to": "9999-12-31T00:00:00+01:00",
  "activity": {
    "missionCount": 42, "executedMissionCount": 38, "validatedMissionCount": 40,
    "averageExecutionDurationMinutes": 95
  },
  "currencies": [
    {
      "currency": "EUR",
      "generatedFirmRevenue": "12500.00", "generatedInstrumentistCompensation": "3200.00",
      "generatedTotalValue": "15700.00", "generatedContributionMargin": "9300.00",
      "invoicedGrossAmount": "12500.00", "invoiceCreditNotesAmount": "200.00",
      "invoiceDebitNotesAmount": "0.00", "invoicedNetAmount": "12300.00",
      "statementGrossAmount": "3200.00", "statementCreditNotesAmount": "0.00",
      "statementDebitNotesAmount": "0.00", "statementNetAmount": "3200.00",
      "paymentsIn": "10000.00", "paymentsOut": "3200.00", "netCashFlow": "6800.00",
      "openFirmBalance": "2300.00", "openInstrumentistBalance": "0.00",
      "averageMissionValue": "373.80"
    }
  ]
}
```

`activity` n'est jamais dupliqué par devise (une mission n'a pas de devise propre).
D-186 — `documentedNetBalance` = `invoicedNetAmount − statementNetAmount` (solde de la couche
« Facturé / Décompté », sans paiement). `generatedTotalValue`/`averageMissionValue` additionnent
recettes et dépenses : conservés pour compatibilité, plus affichés.
`generatedContributionMargin` — voir D-077, jamais un "bénéfice net" (n'intègre ni
charges, ni TVA, ni frais généraux). `paymentsIn`/`paymentsOut` dérivent de
`(documentType, direction)`, jamais de `direction` seule (voir D-077 §20).

### `GET /api/financial-statistics/timeseries`

Série temporelle (§11 du lot). Query param additionnel : `granularity`
(`DAY`/`WEEK`/`MONTH`, défaut `DAY`).

**Réponse — 200 :**
```json
{
  "granularity": "DAY",
  "points": [
    {
      "periodStart": "2026-05-01T00:00:00+02:00", "periodEnd": "2026-05-02T00:00:00+02:00",
      "missionCount": 2,
      "currencies": [
        { "currency": "EUR", "generatedFirmRevenue": "400.00", "generatedInstrumentistCompensation": "80.00",
          "invoicedNetAmount": "0.00", "statementNetAmount": "0.00", "paymentsIn": "0.00", "paymentsOut": "0.00" }
      ]
    }
  ]
}
```

D-186 — chaque bloc devise porte aussi `generatedNetBalance`, `documentedNetBalance` et
`netCashFlow` (signés), et la réponse un tableau `totals` (un objet par devise, mêmes champs,
somme de tous les buckets).

Les buckets sans donnée sont présents avec des valeurs à zéro, jamais omis. Fenêtre
limitée à 730 buckets (`422 VALIDATION_FAILED` au-delà — réduire `from`/`to` ou
augmenter la granularité).

### `GET /api/financial-statistics/pipeline`

Éléments bloqués du pipeline financier (§17 du lot), neuf compteurs disjoints.

**Réponse — 200 :**
```json
{
  "validatedMissionsWithoutCalculation": 3,
  "calculationsAwaitingApproval": 2,
  "approvedCalculationsWithoutDocuments": 1,
  "partiallyDocumentedCalculations": 0,
  "generatedInvoicesNotIssued": 1,
  "generatedStatementsNotIssued": 0,
  "issuedInvoicesWithOpenBalance": 4,
  "issuedStatementsWithOpenBalance": 1,
  "overpaidDocumentsAwaitingRefund": 1
}
```

### `GET /api/financial-statistics/by-firm`, `.../by-instrumentist`, `.../by-surgeon`, `.../by-intervention`, `.../top-materials`

Classements (§12-16 du lot). Réponse commune : `{ "items": [...], "total": N, "page": N, "limit": N }`.
`sortBy` whitelisté par endpoint :

| Endpoint | `sortBy` autorisés (défaut en gras) |
|---|---|
| `/by-firm` | **generatedRevenue**, interventionRevenue, materialRevenue, invoicedNetAmount, paidAmount, remainingAmount, missionCount, firmNameSnapshot |
| `/by-instrumentist` | **generatedCompensation**, hourlyCompensation, consultationFees, executedMinutes, statementNetAmount, paidAmount, remainingAmount, missionCount, instrumentistNameSnapshot |
| `/by-surgeon` | **generatedFirmRevenue**, generatedInstrumentistCompensation, netBalance, missionCount, executedMissionCount, surgeonNameSnapshot |
| `/by-intervention` | **interventionRevenue**, materialRevenue, totalRevenue, interventionCount, averageRevenuePerIntervention, averageAssociatedMissionCost, missionCount, averageDurationMinutes, interventionCodeSnapshot, interventionNameSnapshot |
| `/top-materials` | **generatedRevenue**, quantity, missionCount, averageUnitRevenue |

Chaque ligne expose un champ `currency` explicite — un même bénéficiaire actif dans
plusieurs devises produit plusieurs lignes, jamais un total mélangé (§5 du lot).
Libellés (`firmNameSnapshot`, `instrumentistNameSnapshot`, `interventionCodeSnapshot`/
`interventionNameSnapshot`, `materialNameSnapshot`/`firmSnapshot`) proviennent des
snapshots historiques de `FinancialCalculationLine` — jamais du catalogue actuel (une
firme renommée/supprimée ne modifie jamais l'historique). Exceptions documentées
(D-077) : `surgeonNameSnapshot` (aucun snapshot n'existe pour le chirurgien, lu en
direct) et `materialReferenceSnapshot` (idem, lu en direct via `MaterialItem.
referenceCode`). `/by-surgeon` n'expose jamais `paidAmount`/`remainingAmount` — le
chirurgien est un axe analytique, jamais un bénéficiaire financier (§14 du lot).

**D-186 — soldes et totaux.** Les montants de recettes et de dépenses sont des magnitudes
positives ; le signe « − » d'une dépense n'est appliqué qu'à l'affichage. Champs signés ajoutés :
`/by-surgeon` `netBalance` (= `generatedFirmRevenue − generatedInstrumentistCompensation`) ;
`averageMissionValue` (recettes + dépenses) y est conservé pour compatibilité mais n'est plus affiché.

`/by-intervention` — **recettes uniquement** : la rémunération instrumentiste appartient à la
mission, jamais à une intervention. Chaque ligne : `interventionCount` (interventions valorisées de ce
type), `missionCount`, `interventionRevenue`, `materialRevenue`, `totalRevenue` (= intervention +
matériel), `averageRevenuePerIntervention` (= `totalRevenue / interventionCount`),
`averageAssociatedMissionCost` (rémunération instrumentiste TOTALE moyenne des missions comportant ce
type — indicateur contextuel, une mission à plusieurs types figure dans chaque groupe ; `null` sans
mission associée ; ce n'est pas un coût par intervention), `averageDurationMinutes`. Une ligne
`interventionTypeId: null` regroupe le matériel non rattaché à une intervention. **Retirés** :
`instrumentistCompensation`, `netBalance`, `averageMissionValue` (imputation abandonnée).

Chaque classement renvoie `totals`, un objet par devise, calculé sur **tout** l'ensemble filtré
(indépendant de `page`/`limit` ; pour `/top-materials`, tous les matériels, pas seulement les N
renvoyés) :

```json
{ "items": [...], "total": 25, "page": 2, "limit": 20,
  "totals": [ { "currency": "EUR", "generatedFirmRevenue": "2000.00",
                "generatedInstrumentistCompensation": "1500.00", "netBalance": "500.00" } ] }
```

Champs de `totals` : `/by-firm` interventionRevenue, materialRevenue, generatedRevenue,
invoicedNetAmount, paidAmount, remainingAmount ; `/by-instrumentist` hourlyCompensation,
consultationFees, generatedCompensation, statementNetAmount, paidAmount, remainingAmount ;
`/by-surgeon` generatedFirmRevenue, generatedInstrumentistCompensation, netBalance ;
`/by-intervention` interventionRevenue, materialRevenue, totalRevenue,
`missionInstrumentistCompensation` (dépenses lues au niveau mission, une seule fois par mission —
jamais la somme des coûts moyens associés) et `netBalance` (= `totalRevenue −
missionInstrumentistCompensation`) ; `/top-materials` generatedRevenue.

### `GET /api/financial-statistics/missions`, `.../calculations`, `.../documents`

Drill-down (§18 du lot) — même filtres que les agrégats, pour retrouver la liste
source d'un chiffre affiché. `sortBy` unique autorisé : `date`.

**Réponse — 200 :**
```json
{
  "items": [
    { "id": 4821, "date": "2026-05-15T09:00:00+02:00", "beneficiary": "Dr. Martin",
      "currency": null, "amount": null, "status": "VALIDATED",
      "sourceType": "MISSION", "sourceId": 4821 }
  ],
  "total": 1, "page": 1, "limit": 20
}
```

D-186 — chaque élément porte `flow` : `REVENUE` (facture firme), `EXPENSE` (décompte
instrumentiste) ou `null` (mission, calcul).

`currency`/`amount` sont `null` pour `.../missions` et `.../calculations` (une mission/
un calcul n'a pas de montant unique — voir les lignes détaillées via les autres
endpoints). `.../documents` couvre uniquement les documents `STANDARD` (une correction
a sa propre forme, voir `GET .../corrections`, Lot 6).

### `GET /api/financial-statistics/export` (D-186)

Export PDF (A4 paysage) d'une vue. Query params : `view` (`overview`, `timeseries`, `by-firm`,
`by-instrumentist`, `by-surgeon`, `by-intervention`, `top-materials`), les filtres communs,
`sortBy`/`sortDirection` (mêmes whitelists que la vue) et `granularity` (`timeseries`). Reprend
exactement les données de l'écran, **toutes les lignes** (sans pagination), la période, les filtres
actifs, les totaux par devise et la date de génération. Recettes en « + », dépenses en « − ».

**Exhaustivité.** Les classements sont relus page par page (200 groupes) jusqu'au dernier, dans le
tri demandé ; à valeurs égales, l'ordre est départagé par l'identifiant du groupe puis la devise
(même règle pour la pagination de l'écran : ni doublon ni ligne omise d'une page à l'autre).
`top-materials` exporte **tous** les matériels filtrés, pas seulement le « top N » affiché. Les
totaux imprimés sont ceux du serveur, identiques à l'écran. Chaque page PDF répète l'en-tête du
tableau et porte « Page X / Y » ; les textes longs passent à la ligne, aucun n'est tronqué.

**Limite technique.** Au-delà de **1 000 lignes**, dompdf dépasse les ressources d'une requête
(mesuré : ~17 s / ~190 Mo pour 1 000 lignes, ~80 s / ~510 Mo pour 3 000) : l'export est refusé,
jamais tronqué.

**Réponse — 200 :** `application/pdf`, `Content-Disposition: attachment; filename="statistiques-<vue>-<date>.pdf"`.
`403` hors manager/admin (`BillingVoter::MANAGE`) ; `422 VALIDATION_FAILED` si `view`, un filtre ou
le tri est invalide ; `422 STATISTICS_EXPORT_TOO_LARGE` au-delà du plafond (`error.rowCount`,
`error.maxRows`, message invitant à affiner la période ou les filtres) ; `409
STATISTICS_EXPORT_DATA_CHANGED` si les données changent pendant la lecture page par page (total,
totaux ou lignes incohérents entre deux pages) — relancer l'export. Chaque export réussi est audité
(`FINANCIAL_STATISTICS_EXPORTED` : vue, période, filtres, nombre de lignes).

**Exports simultanés (D-187).** Au plus **2** PDF sont générés en même temps sur le serveur (un
export proche du plafond relève sa mémoire à 512 Mo). Au-delà : `429 STATISTICS_EXPORT_BUSY`,
en-tête `Retry-After: 30`, `error.capacity`, `error.retryAfter`, message « Trop d'exports PDF sont
en cours de génération (2 au maximum en même temps). Réessayez dans quelques instants. ». Le refus
est immédiat (aucune attente), n'est pas audité et vient après les contrôles d'accès (`403`) et de
paramètres (`422`). Les lectures `GET /api/financial-statistics/*` ne sont jamais limitées.

---

## 40. Notifications push — abonnement navigateur (Lot 1, D-081)

Contrôleur `PushSubscriptionController`. Un `PushSubscription` représente *navigateur/
profil × service worker registration × utilisateur SurgicalHub actuellement rattaché* —
voir D-081 pour le modèle complet et le détail de chaque décision résumée ici.

**AuthZ (toutes routes) :** utilisateur authentifié (`#[CurrentUser]`), sans contrôle de
rôle — chaque utilisateur ne gère jamais que ses propres abonnements. Non authentifié →
`401`.
Exceptions (D-175) : `POST /api/push/receipts` et `POST /api/push/device/renew`, appelées par le
service worker sans session, chacune authentifiée par un jeton dédié (voir ci-dessous).

### `GET /api/push/vapid-public-key`

Retourne la clé publique VAPID nécessaire à `PushManager.subscribe()` côté navigateur. Ne
retourne jamais la clé privée.

**Réponse — 200 :**
```json
{ "publicKey": "BLzVPsUY7v1GtNQDDQVMAsov9V3UolJ7xn9yOWqVAO1l3Nbju_Mehm5eaNLJfXPAbiYERxwB8a1eupULUOQsxGk" }
```

**Réponse — 500** (`VAPID_PUBLIC_KEY` absent de la configuration serveur) :
```json
{ "message": "Push notifications are not configured on this server" }
```

### `POST /api/push/subscribe`

Idempotent (upsert par `endpoint` — colonne `UNIQUE`, voir D-081). Corps attendu :

```json
{
  "endpoint": "https://fcm.googleapis.com/fcm/send/…",
  "keys": { "p256dh": "…", "auth": "…" }
}
```

**Validation stricte (400 si non respectée) :** `endpoint` requis, non vide, ≤ 500
caractères ; `keys.p256dh`/`keys.auth` requis, non vides, ≤ 255 caractères chacun.

**Comportement (idempotence et multi-utilisateur — D-081) :**

| Cas | Effet | Log |
|---|---|---|
| `endpoint` inconnu | création | `info push.subscription_created` |
| `endpoint` déjà rattaché à l'utilisateur courant | mise à jour des clés, aucun doublon | `info push.subscription_updated` |
| `endpoint` rattaché à un **autre** utilisateur | réattribution à l'utilisateur courant, jamais silencieuse | `warning push.subscription_reassigned` (`from_user_id`/`to_user_id`, jamais l'endpoint complet) |

**Réponse — 204** (aucun corps) dans tous les cas de succès ci-dessus.
**Réponse — 400** si la validation échoue.

### `DELETE /api/push/unsubscribe`

Idempotent, scopé au propriétaire. Corps attendu : `{ "endpoint": "…" }`.

| Cas | Effet |
|---|---|
| `endpoint` appartient à l'utilisateur courant | suppression |
| `endpoint` absent de la base | succès, aucune erreur métier |
| `endpoint` appartient à un **autre** utilisateur | aucune suppression (scope `user` dans la requête) |

**Réponse — 204** dans tous les cas ci-dessus (y compris "déjà absent" et "appartient à
un autre utilisateur" — toujours idempotent et stable, jamais d'erreur qui fuiterait
l'existence d'un abonnement appartenant à quelqu'un d'autre).
**Réponse — 400** si `endpoint` est absent ou vide du corps.

### `POST /api/push/sync` (D-175)

Réconciliation navigateur ↔ serveur, appelée par l'application (JWT) à l'ouverture, au changement de
compte, à l'activation, au changement de permission et au retour au premier plan (au plus une fois
par 6 h). Remplace l'appel automatique à `POST /api/push/subscribe`.

```json
{
  "endpoint": "https://fcm.googleapis.com/fcm/send/…",
  "keys": { "p256dh": "…", "auth": "…" },
  "swVersion": "2026.10.30-1",
  "receipts": true,
  "hasDeviceToken": true,
  "replacesEndpoint": "https://fcm.googleapis.com/fcm/send/…ancien"
}
```

Validation identique à `subscribe` (400) ; `swVersion` facultatif (`[A-Za-z0-9._-]{1,32}`, sinon
ignoré) ; `receipts` n'est pris en compte qu'avec une `swVersion` ; `replacesEndpoint` facultatif
(chaîne ≤ 500), envoyé seulement après un renouvellement.

**Réponse — 200 :**
```json
{
  "state": "OK",
  "reason": null,
  "autoRenew": false,
  "deviceToken": null,
  "device": {
    "id": 28, "provider": "FCM", "registeredAt": "2026-10-29T14:40:28+00:00",
    "lastAcceptedAt": "…", "lastReceiptAt": "…", "receiptsCapable": true,
    "unacknowledged": 0, "suspected": false, "otherDevices": 0
  }
}
```

| `state` | Cas |
|---|---|
| `OK` | appareil connu, rattaché à ce compte (clés rafraîchies) |
| `REGISTERED` | appareil inconnu : enregistré (log `push.subscription_created`, `via: sync`) |
| `RENEWED` | `replacesEndpoint` appartient à ce compte : même appareil, nouvel endpoint, ancien mémorisé comme invalide (`PUSH_SUBSCRIPTION_RENEWED`) |
| `RENEW_REQUIRED` | `reason: "INVALIDATED"` — endpoint déclaré mort (404/410) ou remplacé : **jamais réenregistré**, `device: null` ; `reason: "SUSPECTED"` — appareil suspect, seulement si `PUSH_AUTO_RENEW_SUSPECTED=1` |

`autoRenew: true` = le navigateur doit se réabonner seul (permission déjà accordée), puis renvoyer
`sync` avec `replacesEndpoint`. Au plus une demande par endpoint ou appareil et par
`PUSH_RENEWAL_COOLDOWN_HOURS` (24) ; sinon `autoRenew: false` et la réparation reste proposée dans Mon
profil. `deviceToken` (43 caractères base64url) n'est renvoyé qu'à la création, au rattachement ou si
`hasDeviceToken` est faux : le serveur n'en garde que l'empreinte. Ni endpoint ni clé dans la réponse.

**409 `PUSH_SUBSCRIPTION_FOREIGN`** (D-081 révisé) — l'endpoint appartient encore à un AUTRE compte :
jamais transféré, quelles que soient les clés présentées, aucune écriture, rien sur le propriétaire.
```json
{ "code": "PUSH_SUBSCRIPTION_FOREIGN", "message": "…", "state": "RENEW_REQUIRED", "reason": "FOREIGN",
  "autoRenew": true, "deviceToken": null, "device": null }
```
Le navigateur (permission accordée, notifications non désactivées volontairement) se réabonne : nouvel
endpoint, puis `sync` avec `replacesEndpoint` → `REGISTERED`. Pas soumis à la fenêtre de 24 h ; au plus
un essai par réconciliation, et jamais de nouvel essai si le navigateur rend l'endpoint déjà abandonné.
L'ancienne ligne reste à l'autre compte, intacte, et disparaît au premier 404/410.

`POST /api/push/subscribe` sur un endpoint mémorisé comme invalide → **409**
`{ "code": "PUSH_SUBSCRIPTION_INVALIDATED" }`, aucune écriture ;
sur un endpoint d'un autre compte → **409** `{ "code": "PUSH_SUBSCRIPTION_FOREIGN" }`, aucune écriture.

### `POST /api/push/receipts` (D-175, service worker, sans session)

Firewall `push_device` (aucun authentificateur JWT), plafond global de 600 requêtes/minute par route
(429 au-delà ; le service worker garde alors ses accusés en file et les renvoie plus tard). Global et
non par IP : tout un hôpital peut partager une adresse.

```json
{ "receipts": [ { "receipt": "clé de l'envoi (base64url)", "event": "RECEIVED", "at": 1761835200000 } ] }
```

`event` ∈ `RECEIVED`, `DISPLAY_REQUESTED`, `DISPLAY_FAILED`, `OPENED` (tout accusé implique
`RECEIVED`) ; `at` facultatif (ms, accusé mis en file hors ligne), borné entre l'acceptation et
maintenant ; 20 accusés au plus par requête. La clé est propre à un envoi et ne voyage que dans le
contenu chiffré du push (`receipt`, à côté de `title`/`body`/`data`) : la connaître prouve avoir reçu
cet envoi. **Réponse — 204** dans tous les cas (clé inconnue comprise : aucun oracle), **400** si
`receipts` n'est pas une liste. Idempotent : premier horodatage conservé. `DISPLAY_REQUESTED` signifie
que `showNotification()` a résolu, pas qu'Android a affiché la notification.

### `POST /api/push/device/renew` (D-175, service worker, sans session)

`pushsubscriptionchange` : le navigateur a remplacé l'abonnement alors qu'aucune session n'est
disponible. Même firewall et même plafond que `receipts`.

```json
{ "deviceToken": "…", "subscription": { "endpoint": "…", "keys": { "p256dh": "…", "auth": "…" } }, "swVersion": "2026.10.30-1" }
```

| Réponse | Cas |
|---|---|
| `200 { "state": "RENEWED", "deviceToken": "…nouveau" }` | endpoint de cet appareil remplacé, ancien mémorisé (`REPLACED`), jeton renouvelé |
| `200 { "state": "OK", "deviceToken": null }` | même endpoint : clés rafraîchies |
| `401 { "code": "PUSH_DEVICE_UNKNOWN" }` | jeton absent, mal formé ou inconnu |
| `409 { "code": "PUSH_SUBSCRIPTION_INVALIDATED" }` | le nouvel endpoint est mémorisé comme mort |
| `409 { "code": "PUSH_SUBSCRIPTION_TAKEN" }` | le nouvel endpoint est déjà rattaché ailleurs (la page tranchera à la synchronisation suivante) |
| `400` | abonnement invalide |

Le jeton ne permet que de remplacer l'endpoint de CET appareil : jamais de changer de compte. Les
secrets Web Push ne servent pas d'authentification.

### Comportement multi-utilisateur (logout / appareil partagé)

`AuthContext::logout()` (frontend) appelle `DELETE .../unsubscribe` avec l'endpoint
courant **avant** de nettoyer la session locale — best-effort, non bloquant (voir D-081).
Au login suivant, l'endpoint redevenu libre est simplement enregistré pour le nouveau compte
(`sync` → `REGISTERED`).

D-081 révisé (D-175) — **aucun transfert d'endpoint entre comptes**. Si le détachement n'a pas
pu se faire (pas de session à présenter, réseau indisponible, erreur serveur), le navigateur
révoque lui-même son abonnement à la déconnexion : l'ancien compte ne reçoit plus rien sur cet
appareil (sa ligne disparaît au premier 404/410). Si une ligne d'un autre compte existe encore
au login suivant (session expirée sans déconnexion), `sync` répond 409
`PUSH_SUBSCRIPTION_FOREIGN` et le navigateur se réabonne (nouvel endpoint) sans rien demander.
Le jeton d'appareil est effacé du navigateur à chaque déconnexion.

### Envoi (interne, jamais exposé en HTTP)

`WebPushService::sendToUser()` / `sendToUserWithAttempts()` — un destinataire à la fois, appelé par
`NotificationDispatcher` après le resolver de préférences (H3, D-129 : les envois groupés
`sendToUsers()` / `sendToSiteInstrumentists()`, qui ignoraient les préférences, sont supprimés). Voir
`docs/architecture.md` pour le flux complet et D-081 pour la politique d'observabilité
(canal Monolog `push`, erreurs non-expirées routées vers Sentry, jamais d'endpoint
complet ni de clé dans un log). Un abonnement retournant `404`/`410` est supprimé
automatiquement ; les autres échecs sont isolés (n'affectent jamais les abonnements
suivants ni la mutation métier d'origine).

---

## 41. Notifications internes, préférences et badge offres non lues (audit PWA/mobile/admin, 2026-07-29)

Avant ce lot, `NotificationEvent` (Batch 7) était écrit en base mais jamais lu ni marqué
"vu" par aucune API — l'historique affiché côté frontend (cloche instrumentiste,
uniquement) provenait d'un cache `localStorage` alimenté par le service worker, perdu au
changement d'appareil/navigateur et jamais synchronisé avec `seenAt`. Manager/admin
n'avaient aucune cloche, aucun badge, aucun historique. `NotificationPreference` (Batch
15A) existait aussi sans aucune UI. Voir `docs/decisions.md` (D-086, D-087, D-088) pour
le détail des décisions.

### 41.1 Historique des notifications internes

```
GET /api/notifications?limit=30&offset=0&filter=all|unread|action
```

Notifications `IN_APP` de l'utilisateur courant, triées par `sentAt` décroissant.
`limit` par défaut 30, plafonné à 100 ; `offset` (D-188, défaut 0) pagine côté serveur et
`hasMore` indique qu'une page suivante existe. `filter` (D-188) : `all` (défaut), `unread`
(`seenAt` nul), `action` (état métier `ACTION_REQUIRED`) ; toute autre valeur → `422`.
`action` et `actionRequiredCount` sont calculés sur les 2 000 notifications de types
actionnables les plus récentes du destinataire (une notification plus ancienne n'y figure
pas). Le nombre de requêtes SQL ne dépend pas du volume (ressources chargées par lot).

**Réponse 200 :**

```json
{
  "items": [
    {
      "id": 1, "eventType": "MISSION_DECLARED", "missionId": 42,
      "title": "Mission déclarée à valider",
      "body": "Une mission a été déclarée par Sophie Colette pour le Dr Jean Deltour le 13 novembre 2026 de 08h00 à 13h00 à Delta.",
      "category": "mission", "actionLabel": "Consulter la mission",
      "businessState": "ACTION_REQUIRED", "stateLabel": "À valider", "legacy": false, "missions": null,
      "targetUrl": "/app/m/missions/42", "payload": {"missionId": 42, "siteName": "Delta"},
      "sentAt": "2026-11-07T10:00:00+00:00", "seenAt": null
    }
  ],
  "hasMore": false,
  "unreadCount": 3,
  "actionRequiredCount": 1
}
```

**Centre de notifications (D-188).** Chaque item est rédigé **côté serveur**
(`App\Notification\NotificationPresenter`), jamais par le frontend :

| Champ | Contenu |
|---|---|
| `title`, `body` | Titre explicite et phrase contextualisée (qui, quand, où, quelle mission / absence / demande), tirés du payload instantané puis, à défaut, de la Mission liée. Jamais de donnée patient ni de montant. |
| `category` | Famille d'icône : `mission`, `offer`, `absence`, `planning`, `alert`, `encoding`, `catalogue`, `request`, `room`, `info`. |
| `actionLabel` | Libellé de ce qu'ouvre le clic (`null` si `targetUrl` est nul). |
| `businessState` | `INFO` \| `ACTION_REQUIRED` \| `DONE`, lu sur la ressource **actuelle** (statut de la mission déclarée, de la demande catalogue ou chirurgien, de l'alerte, de l'offre nominative, de l'encodage, couverture des missions d'une absence…). Indépendant de `seenAt` : lire ne traite rien. |
| `stateLabel` | Libellé court de l'état (« À valider », « 2 à couvrir », « Validée », « Plus disponible »…), ou `null`. |
| `legacy` | `true` pour une ancienne notification dont le contexte n'a pas été conservé : `body` le dit explicitement, sans contexte inventé. |
| `missions` | `ABSENCE_IMPACT_SUMMARY` seulement : missions à couvrir ou à décider (`missionId`, `dateLabel`, `timeLabel`, `siteName`, `surgeonName`, `impactLabel`, `statusLabel` actuel, `covered`, `targetUrl`). |

Cibles propres au centre : impact d'absence → tiroir de la mission s'il n'y en a qu'une, sinon
`/app/m/planning/absences?absenceId={id}&notification={notificationId}` (absence mise en évidence,
missions impactées listées et cliquables) ; absence déclarée → `/app/m/planning/absences?absenceId={id}` ;
offre du pool (`OPEN_MISSION_AVAILABLE`) → `/app/i/offers` (le détail de mission n'expose pas la prise
de mission) ; ancienne alerte `PLANNING_ALERT_RAISED` → tiroir de sa mission (manager).

```
GET /api/notifications/{id}
```

Une notification présentée (même forme qu'un item). `404` si elle n'appartient pas à
l'utilisateur courant, quel que soit son rôle.

**`targetUrl`** (Point 4, audit UX — cliquer sur une notification n'ouvrait rien) — cible
de navigation calculée côté serveur (`NotificationTargetResolver`), jamais reconstruite
côté frontend à partir de `missionId`/`eventType`. Rôle-dépendante (ex : une même
notification liée à une Mission pointe vers `/app/m/missions/{id}` pour un manager,
`/app/i/missions/{id}` pour un instrumentiste). `null` = notification non actionnable
(purement informative — ex : déploiements agrégés — ou type inconnu).

```
GET /api/notifications/unread-count
```

Réponse : `{ "unreadCount": 3 }` — utilisé pour le badge de la cloche/sidebar, indépendamment de la liste complète.

```
POST /api/notifications/{id}/seen
```

Marque une notification comme lue (`seenAt = now`), idempotent, et renvoie l'item présenté
(son `businessState` est inchangé). `404` si l'id n'appartient pas à l'utilisateur courant
ou n'existe pas. Depuis D-188, ouvrir l'écran Notifications ne marque plus rien comme lu :
seuls le clic sur une notification et « Tout marquer comme lu » le font.

```
POST /api/notifications/mark-all-seen
```

Marque toutes les notifications non lues de l'utilisateur courant. Réponse :
`{ "updated": 3 }`.

**Autorisation :** scopé à `#[CurrentUser]`, comme `PushSubscriptionController` — pas de
Voter dédié, une notification n'appartient qu'à son destinataire.

**Frontend :** cloche + badge + historique présents pour les deux familles de rôles —
manager/admin (`frontend/src/app/pages/manager/NotificationsPage.tsx`, entrée sidebar
`DesktopLayout.tsx`) et instrumentiste (`frontend/src/app/pages/instrumentist/NotificationsPage.tsx`,
entrée cloche `MobileLayout.tsx`) — toutes deux backées par `useNotificationsFeed()`
(`GET /api/notifications`), même source de vérité, cohérente entre appareils.

**Révision (revue post-rapport, 2026-07-29) :** l'ancien cache `localStorage`
(`features/push/notifications.store.ts` / `useNotifications.ts`) a été **entièrement
retiré**, plus seulement synchronisé en plus — il ne restait qu'un doublon partiel de
la source de vérité serveur. Le nudge temps réel à la réception d'un push (toast +
invalidation immédiate de la requête `["notifications"]`) est désormais assuré par
`PushProvider` (voir §40), indépendamment du statut de la permission Push de
l'appareil courant : la cloche elle-même n'a jamais dépendu de cette permission,
seul le nudge instantané en dépend (sans lui, le badge se met à jour au prochain
`refetchInterval`, 60 s).

### 41.2 Préférences de notification par catégorie

```
GET /api/me/notification-preferences
```

Retourne chaque `NotificationType` **configurable** avec ses canaux résolus (ligne
stockée, ou défaut produit via `DefaultNotificationPreferenceResolver` si aucune ligne
n'existe encore). **Selon le rôle (2026-10-16) :** uniquement les types que les rôles de la
personne reçoivent réellement (`NotificationType::audienceRoles()`, union pour plusieurs
rôles, ROLE_ADMIN = manager) ; le `PATCH` et les préférences déjà enregistrées sont inchangés. **D-143 :** `ENCODING_REMINDER` et `ENCODING_ESCALATION` (relances
d'encodage, obligations de service) sont exclus (`NotificationType::isConfigurable()`), et le
`PATCH` de ces types répond `400`. Nouveaux types configurables : `ENCODING_SUBMITTED`
(chirurgien, encodage soumis/corrigé) et `ENCODING_ANOMALY_INSTRUMENTIST` (instrumentiste,
point signalé par le chirurgien — jamais le commentaire libre). **D-148 :**
`ENCODING_CORRECTION_REQUESTED` (instrumentiste, encodage renvoyé en correction ou rouvert par
un manager, avec le motif) — configurable, défauts in-app oui / e-mail non / push non.
**D-154 :** `ENCODING_UPDATED_BY_SURGEON` (instrumentiste affectée : le chirurgien de la mission a
complété ou corrigé interventions / matériel ; une notification par série de modifications,
regroupées sur 2 h ; payload `missionId`, `missionDate`, `siteName`, `surgeonName`, jamais de
détail d'encodage) — configurable, mêmes défauts. `CATALOGUE_REQUEST_CREATED` annonce l'auteur
réel de la demande (instrumentiste, chirurgien, manager), jamais « un instrumentiste » par défaut.
**D-161 :** `ROOM_SLOT_AVAILABLE` (chirurgien : une salle de l'un de ses sites vient de se
libérer et peut être reprise ; payload `roomSlotId`, `siteName`, `occurrenceDate`, `dayLabel`,
`startTime`, `endTime`, `periodLabel`) — configurable, défauts in-app oui / **push oui** /
**e-mail non**, pour tous les comptes existants comme nouveaux. Jamais d'e-mail de secours sans
abonnement push.

```
PATCH /api/me/notification-preferences/{type}
```

**Body (partiel) :** `{ "inAppEnabled"?: bool, "emailEnabled"?: bool, "pushEnabled"?: bool }`

Seuls les canaux fournis sont modifiés. Le premier écrit pour une paire (utilisateur,
type) matérialise une ligne `NotificationPreference` amorcée avec les valeurs
actuellement résolues (défauts inclus), pour que les canaux non touchés gardent
exactement leur comportement précédent. `400` si `{type}` n'est pas une valeur
`NotificationType` valide et configurable.

**Frontend :** `frontend/src/app/features/notifications/NotificationPreferencesSection.tsx`,
monté sur les deux pages Profil (manager et instrumentiste). Le canal push n'y est pas
proposé — il dépend d'un abonnement d'appareil (voir §40), pas d'un simple booléen par
catégorie. **D-161 :** exception, `ROOM_SLOT_AVAILABLE` a sa rubrique dédiée
(`RoomAvailabilityNotificationsCard`, profil chirurgien) avec les interrupteurs push et e-mail
(`pushEnabled`, `emailEnabled`), l'état réel du push sur l'appareil affiché à part ; elle
n'apparaît pas dans la liste générique.

### 41.2b Version de l'application (D-162)

```
GET /api/version
```

**AuthZ :** tout utilisateur authentifié (`401` sinon). **Jamais mise en cache**
(`Cache-Control: no-store, max-age=0, private`).

```json
{ "application": "SurgicalHub", "status": "OFFICIAL", "version": "v2026.10.21-prod", "commit": "f1ee401" }
```

`status` :
- `OFFICIAL` : le commit exécuté a été enregistré comme version officielle par
  `app:release:mark`, après le tag Git ;
- `PENDING_VALIDATION` : déploiement pas encore validé, ou registre illisible ; `version` vaut
  `null` ;
- `DEVELOPMENT` : clone de travail ; `version` et `commit` valent `null`.

`commit` est le SHA court du code réellement exécuté (`backend/REVISION`, écrit par
`git archive`). Aucune autre donnée n'est exposée.

**Frontend :** `AppVersionLine`, en bas de « Mon profil » des trois rôles.

### 41.3 Badge "offres non lues" (instrumentiste)

Remplace un badge cumulatif qui comptait toutes les missions `OPEN` éligibles
actuellement disponibles, sans notion de lecture — visiter l'écran Offres ne le faisait
jamais redescendre.

```
GET /api/missions/offers/unread-count
```

Réponse : `{ "unreadCount": 2 }` — réutilise exactement la même logique d'éligibilité
que `GET /api/missions?eligibleToMe=true` (`MissionService::list`), filtrée en plus sur
`m.createdAt > User.offersLastSeenAt`. Si `offersLastSeenAt` est `null` (jamais
consulté), aucun filtre de date n'est appliqué — toutes les offres actuellement
éligibles comptent, comme avant ce lot pour un nouvel utilisateur.

```
POST /api/me/offers-seen
```

Pose `User.offersLastSeenAt = now()`. Appelé par le frontend
(`frontend/src/app/pages/instrumentist/OffersPage.tsx`) une fois par montage de la page,
après un chargement réussi de la liste des offres — jamais à la simple ouverture de
l'application.

**Aucune valeur purement locale n'est source de vérité** : le compteur est calculé
côté serveur à chaque appel, cohérent entre appareils.

---

## 42. Absences self-service (Lot 3, D-097)

Distinct d'`AbsenceController` (`/api/absences`, `PLANNING_MANAGE`-only, manager/admin,
inchangé). `SelfAbsenceController`, préfixe `/api/absences/mine`. **AuthZ commune à
tous les endpoints ci-dessous :** `ROLE_SURGEON` ou `ROLE_INSTRUMENTIST`
(`AbsenceVoter::SELF_ACCESS`/`SELF_MANAGE`) — jamais manager/admin, qui restent sur
`/api/absences`.

**Invariant de sécurité absolu :** aucun endpoint ci-dessous ne lit jamais `userId`
depuis le payload. `absence.user`/`absence.createdBy` valent systématiquement
l'utilisateur authentifié. Un `userId` envoyé dans le corps d'une requête `POST` est
silencieusement ignoré (jamais un 400 qui laisserait croire qu'il a un effet).

### `GET /api/absences/mine`

Liste **toutes** les absences de l'utilisateur authentifié (passées et futures — le
tri À venir/Passées est un filtre frontend sur ce jeu déjà chargé, jamais un
paramètre de requête ; le volume d'absences personnelles ne justifie pas une requête
serveur par bascule). Triées par `dateStart` ASC.

**Réponse — 200 :**
```json
[
  {
    "id": 42,
    "dateStart": "2026-08-19",
    "dateEnd": "2026-08-23",
    "reason": "Congé",
    "createdAt": "2026-08-01T10:00:00+02:00",
    "editable": true
  }
]
```
`editable: false` dès que `dateEnd` est strictement passée (voir §Règle
passé/futur ci-dessous) — piloté par `AbsenceVoter`, jamais recalculé côté frontend.

### `GET /api/absences/mine/impact-preview?dateStart=&dateEnd=`

Aperçu en lecture seule des missions qui chevauchent la période donnée — délègue à
`AbsenceImpactService::previewOverlappingMissions()` (même requête que
`AbsenceImpactService::sync()`, `ALERTABLE_STATUSES`), **sans aucun effet de bord**
(aucune `PlanningAlert` créée, aucune notification). Utilisé par `AbsenceFormSheet`
pour l'aperçu live avant sauvegarde. `400` si `dateEnd < dateStart` ou dates
invalides.

**Réponse — 200 :**
```json
[
  {
    "missionId": 7,
    "startAt": "2026-08-20T08:00:00+02:00",
    "endAt": "2026-08-20T13:00:00+02:00",
    "siteName": "CHIREC - Hôpital Delta",
    "counterpart": { "id": 5, "name": "Diane de Moor" }
  }
]
```
`counterpart` est déjà résolu côté serveur relativement au viewer (l'absent est
nécessairement le chirurgien ou l'instrumentiste de la mission — c'est "l'autre
partie") : `null` uniquement quand le viewer est le chirurgien et que la mission n'a
pas encore d'instrumentiste ("À couvrir" côté frontend).

### `POST /api/absences/mine`

Body : `{ dateStart, dateEnd, reason? }` (jamais `userId`, voir invariant ci-dessus).
`400` si `dateStart`/`dateEnd` manquants, invalides, ou `dateEnd < dateStart`. Aucune
restriction sur une création dans le passé (contrairement à l'édition — voir plus
bas), cohérent avec `AbsenceController` qui n'en impose pas non plus.

**Effets (même ordre que `AbsenceController::create()`) :**
1. Persistance de l'`Absence` (`user`/`createdBy` = utilisateur authentifié).
2. `AbsenceMissionReactionService::onAbsenceCreated()` — auto-libère/annule les
   missions déjà déployées actionnables (voir docs/decisions.md D-062), **jamais
   bloquant** pour la création elle-même.
3. `AbsenceImpactService::onAbsenceCreated()` — lève les `PlanningAlert` pour les
   missions restantes (celles que l'étape 2 n'a pas déjà traitées).
4. `SurgeonAbsenceOccurrenceImpactService::onSurgeonAbsenceCreated()` — neutralise les
   occurrences futures de `SurgeonSchedulePost` sans Mission générée (D-103).
5. `AbsenceImpactSummaryService::dispatch()` (Lot 5, D-105) — **un seul** email/notice
   manager consolidé (`ABSENCE_IMPACT_SUMMARY`) combinant les résultats des étapes 2 et
   4, dispatché uniquement si au moins un impact réel existe.
6. Si NI l'étape 2 (missions), NI l'étape 3 (nouvelle alerte), NI l'étape 4
   (occurrences) n'a produit d'effet, dispatche `AbsenceSelfDeclaredMessage` (async,
   in-app uniquement) vers tous les managers/admins — jamais en doublon avec les
   notifications déjà envoyées par les étapes précédentes.

**Réponse — 201 :** l'absence sérialisée + `missionsImpactedCount` (nombre de
missions concernées, capturé **avant** les étapes 2-3 via
`previewOverlappingMissions()` — sans quoi une mission auto-libérée sortirait de la
requête de l'étape 3 avant d'avoir pu être comptée).

### `PATCH /api/absences/mine/{id}`

**AuthZ supplémentaire :** `AbsenceVoter::SELF_MANAGE` — `403` si l'absence
n'appartient pas à l'utilisateur authentifié, **ou** si elle n'est plus éditable
(voir Règle passé/futur). Body partiel `{ dateStart?, dateEnd?, reason? }`, mêmes
validations que la création. Mêmes effets 2-4 que `POST`, rejoués avec la nouvelle
plage de dates.

### `DELETE /api/absences/mine/{id}`

**AuthZ supplémentaire :** `AbsenceVoter::SELF_MANAGE` (identique à `PATCH`). Même
ordre que `AbsenceController::delete()` : `AbsenceImpactService::onAbsenceDeleted()`
(résout/re-pointe les alertes tant que la FK existe encore), `AbsenceImpactReconciliationService::
beginDeletion()` (occurrences, avant suppression), `AbsenceMissionReactionService::
onAbsenceDeleted()` (**true no-op depuis Lot 5, D-105** — ne restaure jamais rien, et
n'envoie plus de notice générique non plus), suppression réelle, puis `completeDeletion()`
(missions, après suppression) et `AbsenceImpactSummaryService::dispatch()` — un seul
email/notice manager consolidé, uniquement si quelque chose a réellement été restauré.
`204`.

### `POST /api/absences/mine/{id}/remove-day` (D-117, BUG A)

**AuthZ supplémentaire :** `AbsenceVoter::SELF_MANAGE` (identique à `PATCH`/`DELETE`).
« Retirer mon absence pour ce jour », déclenché depuis l'écran Offres quand un claim est
refusé avec `reason=ABSENT` (voir `POST /api/missions/{id}/claim` ci-dessus) — jamais
automatique, toujours sur confirmation explicite.

**Body :**

```json
{ "date": "2026-09-11" }
```

`400` si `date` absente/invalide ou hors de `[dateStart, dateEnd]` de l'absence
(`code: "DATE_OUTSIDE_ABSENCE"`). `404` si l'absence n'existe pas.

Les absences restent volontairement journalières (`dateStart`/`dateEnd`, pas d'heure) —
retirer un jour est une opération de découpage de calendrier, jamais un parsing du
commentaire libre `reason`. Quatre cas, chacun ramené à une opération déjà existante
(`delete`/`update`/`create`) et rejouant **exactement** le même pipeline de réaction
(`AbsenceImpactService`, `AbsenceMissionReactionService`, les deux services d'impact sur
occurrences, `AbsenceImpactReconciliationService`, communications) — jamais de voie
parallèle :

| Cas | Position de `date` | Opération |
|---|---|---|
| A | toute la période = ce seul jour | suppression complète |
| B | premier jour d'une période plus longue | `dateStart = date + 1` |
| C | dernier jour d'une période plus longue | `dateEnd = date - 1` |
| D | au milieu d'une période | `dateEnd = date - 1` sur la période existante **+** création d'une nouvelle période `[date + 1, dateEnd original]` (même `reason`) |

**Réponse — 200 :**

```json
{
  "removedDate": "2026-09-12",
  "remainingAbsences": [
    { "id": 42, "dateStart": "2026-09-10", "dateEnd": "2026-09-11", "reason": "Congé", "createdAt": "...", "editable": true },
    { "id": 57, "dateStart": "2026-09-13", "dateEnd": "2026-09-15", "reason": "Congé", "createdAt": "...", "editable": true }
  ]
}
```

`remainingAbsences` est vide pour le cas A (suppression complète), contient une entrée
pour B/C, deux pour D.

Traçabilité : `AuditEvent(ABSENCE_DAY_REMOVED)` mission-indépendant (via
`AuditService::recordGlobal()`), payload `{ absenceId, removedDate, originalDateStart,
originalDateEnd }` — aucune donnée patient.

### Règle passé/futur (self-service uniquement)

`AbsenceController` (manager) n'impose aucune restriction temporelle. Le self-service
en introduit une, volontairement plus stricte, propre à l'auto-déclaration : une
absence reste modifiable/supprimable tant que `dateEnd >= aujourd'hui` (futur et en
cours) ; elle devient lecture seule dès qu'elle est entièrement passée
(`AbsenceVoter::isStillEditable()`). Le manager conserve son pouvoir total sur
`/api/absences`, inchangé par ce lot.

### Jour unique / Période (convention backend, jamais exposée à l'UX)

Comme pour le flux manager (D-050), un jour unique est représenté par
`dateStart === dateEnd` — cette égalité n'est jamais montrée telle quelle à
l'utilisateur : le frontend (`AbsenceFormSheet`) impose un choix explicite
`[ Jour unique ] [ Période ]`, reconstruit uniquement en édition depuis cette
égalité.

### `NotificationType::ABSENCE_SELF_DECLARED`

In-app uniquement — jamais email/push, même si un manager active manuellement ce
canal en préférence (voir `AbsenceSelfDeclaredMessageHandler`, qui ne consulte que le
flag `inApp` du résolveur de préférences). Dispatché **uniquement** quand
`AbsenceImpactService` n'a levé aucune nouvelle alerte, `SurgeonAbsenceOccurrenceImpactService`
n'a neutralisé aucune occurrence, ET `AbsenceMissionReactionService` n'a mutaté aucune
mission — jamais en doublon d'une notification déjà envoyée par l'une de ces trois voies
(le troisième critère a été ajouté au Lot 5, D-105 : avant, une absence auto-déclarée qui
libérait/annulait réellement une mission pouvait encore déclencher cette notice
"rien ne s'est passé", faute de vérifier le retour d'`AbsenceMissionReactionService`).

### `NotificationType::ABSENCE_IMPACT_SUMMARY` (Lot 5, D-105)

Le seul canal manager pour un événement d'absence (création, modification, suppression),
in-app + email par défaut. Remplace les anciens `ABSENCE_OCCURRENCE_CANCELLED_MGR`
(Lot 3) et `MISSION_RESTORED_MGR` (Lot 4), conservés comme cas d'enum morts (compatibilité
avec d'éventuelles préférences déjà enregistrées) mais plus jamais dispatchés. Dispatché
au plus une fois par requête `create()`/`update()`/`delete()`, uniquement si au moins un
des six compartiments d'impact (`missionsCancelled`, `missionsReleased`,
`missionsRestoredAssigned`, `missionsRestoredOpen`, `futureOccurrencesCancelled`,
`futureOccurrencesRestored`) est non vide — voir docs/decisions.md D-105 pour
l'architecture de consolidation complète. H4 (D-130) : quatre compartiments de plus
(`draftsToCover`, `managerDecisions` en « Action requise », `draftsNeutralizedAtDeploy` en
« Impact automatique », `usualOccurrencesToCover` en « À anticiper ») ; envoyé par
`NotificationDispatcher`.

### `NotificationType::MISSION_REASSIGNMENT_NOTICE` (D-181)

Changement d'instrumentiste d'une mission publiée par un manager (`/reassign`,
`/reassignments`, alerte). Destinataires : l'ancienne instrumentiste (mission retirée — pour un
relais, la partie restante), la nouvelle (mission attribuée), le chirurgien (instrumentiste
initialement prévue → nouvelle). In-app : un élément par mission et par rôle (`payload.role`,
`payload.sentence`). E-mail (et push) : **un seul par destinataire et par opération**
(`dispatchBatch`), qui regroupe ses missions et tous ses rôles ; objets « SurgicalHub –
Modification de votre planning » / « – Nouvelle mission attribuée » / « – Changement
d'instrumentiste pour votre programme ». E-mail activé par défaut, configurable ; un refus par
préférence est tracé `SKIPPED / DISABLED_BY_PREFERENCE` et visible du manager
(`GET /api/missions/reassignment-operations/{operationId}`). Jamais de donnée patient, de
montant, de motif ni le commentaire interne. Idempotent : `episodeRef =
reassignment:{operationId}:{missionId}:{role}`, `groupKey` par corrélation.

D-182 — aussi pour une mission annulée comme doublon (`POST /api/missions/{id}/cancel-as-replaced`) :
rôle supplémentaire `CONFIRMED_INSTRUMENTIST` (mission conservée et validée, objet « SurgicalHub –
Mission confirmée »), envoyé seulement quand la déclaration a réellement été validée par l'opération.

## 43. Activité chirurgien + podium personnel (Lot 4, D-098)

`SurgeonActivityController`, préfixe `/api/surgeon/activity`. **AuthZ :**
`ROLE_SURGEON` uniquement (`SurgeonActivityVoter::SELF_ACCESS`, rôle sans sujet) — 403
pour INSTRUMENTIST/MANAGER/ADMIN. Toujours self-scopé sur l'utilisateur authentifié,
**jamais un paramètre `surgeonId`** (un éventuel `?surgeonId=` dans la requête n'est
jamais lu par le contrôleur, quel que soit son contenu).

### `GET /api/surgeon/activity?from=&to=`

`from`/`to` : dates ISO 8601, même contrat de validation que
`GET /api/surgeons/{id}/planning` existant (tous deux requis, `422` si absents/invalides
ou si `from >= to`). Intervalle demi-ouvert `[from, to)` côté agrégation.

**Règle de comptage (unique source de vérité `SurgeonActivityService::COUNTED_STATUSES`) :**
seules les `Mission` au statut `VALIDATED` ou `CLOSED` comptent comme activité
réalisée — les 9 autres statuts existants (`DRAFT`, `OPEN`, `DECLARED`, `ASSIGNED`,
`REJECTED`, `SUBMITTED`, `IN_PROGRESS`, `CANCELLED`, `ENCODING_IN_PROGRESS`) sont
exclus.

**Source :** `MissionIntervention` rattachée à une `Mission` dont
`mission.surgeon = utilisateur authentifié` — jamais `MissionInterventionDraft`
(ligne provisoire, avant résolution du matériel, jamais comptée).

**Réponse — 200 :**
```json
{
  "period": { "from": "2026-01-01", "to": "2027-01-01" },
  "missionCount": 42,
  "interventionCount": 182,
  "interventions": [
    { "interventionTypeId": 12, "label": "Prothèse totale de genou", "count": 84 },
    { "interventionTypeId": 8, "label": "Plastie LCA", "count": 61 },
    { "interventionTypeId": null, "label": "Ligamentoplastie (historique)", "count": 3 }
  ]
}
```
`missionCount` compte les `Mission` distinctes (indépendant du nombre d'interventions
qu'elles contiennent — une mission peut en contenir plusieurs, donc
`missionCount != interventionCount` dans de nombreux cas). `interventions` est déjà
triée `count` DESC puis `label` ASC (tie-break déterministe) — le frontend dérive le
podium par simple `interventions.slice(0, 3)`, jamais un second endpoint dédié.

**Groupement :** par `interventionType.id` (FK réelle, référentiel Lot 5/D-068) quand
elle existe — libellé = `InterventionType.label` **courant** (pas le snapshot figé
`mi.label`). Les lignes historiques pré-Lot 5 sans FK (`interventionType = null`) sont
groupées séparément par `mi.code`, avec `interventionTypeId: null` dans la réponse —
**jamais fusionnées** avec un type réel au label proche (aucune résolution par
similarité de texte).

**Aucune donnée interdite :** la réponse ne contient jamais de champ patient, tarif,
montant ou rémunération instrumentiste — testé explicitement.

**Performance :** 3 requêtes DQL agrégées exactement (`missionCount`, groupement réel,
groupement legacy), aucun N+1 — `interventionCount` est dérivé en PHP (somme des deux
groupes), jamais une 4e requête. Utilise les index existants
`idx_mission_start_status` et `idx_intervention_mission`.

### Podium (frontend)

Jamais un classement inter-chirurgiens — uniquement les types d'intervention du
chirurgien connecté. `SurgeonHomePage` réutilise le **même** hook
(`useSurgeonActivity`, mêmes défauts "année en cours") que `SurgeonActivityPage` :
`queryKey` identique dans le cas par défaut, donc même cache React Query, jamais un
second calcul côté Home.

## 44. Demande de mission chirurgien — SurgeonMissionRequest (Lot 5, D-099)

`SurgeonMissionRequest` est une intention chirurgien, jamais une Mission — seul un
manager/admin peut la convertir en Mission officielle, de façon atomique
(`accept()` transactionnel, verrouillé) et auditée. Le chirurgien ne reçoit jamais
`MissionVoter::CREATE`.

### `POST /api/surgeon/mission-requests`

**AuthZ :** `ROLE_SURGEON` (`SurgeonMissionRequestVoter::SELF_ACCESS`).

Body :
```json
{
  "siteId": 1,
  "type": "BLOCK",
  "startAt": "2026-09-10T08:00:00+02:00",
  "endAt": "2026-09-10T13:00:00+02:00",
  "comment": "Bloc supplémentaire"
}
```
Jamais accepté comme champ modifiable : `surgeonId`, `status`, `reviewedBy`,
`createdMissionId` — silencieusement ignorés si présents. Le backend force
systématiquement `surgeon = utilisateur authentifié` et `status = PENDING`.

**Éligibilité site (§6) :** `siteId` doit correspondre à un `SiteMembership` réel du
chirurgien — `403` sinon (jamais confiance dans un `siteId` arbitraire).

`422` si `endAt <= startAt`, `type` invalide, ou `startAt`/`endAt` manquants/invalides.
`startAt`/`endAt` utilisent `business_datetime_immutable` (D-066), même convention
timezone Europe/Brussels que `Mission`.

**Réponse — 201 :**
```json
{
  "id": 42,
  "site": { "id": 1, "name": "CHIREC - Hôpital Delta" },
  "type": "BLOCK",
  "startAt": "2026-09-10T08:00:00+02:00",
  "endAt": "2026-09-10T13:00:00+02:00",
  "comment": "Bloc supplémentaire",
  "status": "PENDING",
  "createdAt": "2026-09-01T10:00:00+02:00",
  "reviewedAt": null,
  "reviewComment": null,
  "createdMissionId": null
}
```

**Effets :** dispatch async `SurgeonMissionRequestCreatedMessage` vers tous les
managers/admins actifs (in-app + push, jamais email — même raisonnement que
`CATALOGUE_REQUEST_CREATED`), `AuditEvent::SURGEON_MISSION_REQUEST_CREATED`
(`recordGlobal()`, aucune Mission n'existe encore).

### `GET /api/surgeon/mission-requests`

**AuthZ :** `ROLE_SURGEON`, toujours self-scopé — aucun `?surgeonId=` accepté.
Retourne uniquement les demandes du chirurgien authentifié, triées `createdAt` DESC.
Même forme d'objet que la réponse de création, en tableau.

### `GET /api/manager/surgeon-mission-requests?status=`

**AuthZ :** `ROLE_MANAGER`/`ROLE_ADMIN` (`SurgeonMissionRequestVoter::MANAGE` — jamais
`BillingVoter::MANAGE`). `status` optionnel (`PENDING`/`ACCEPTED`/`REJECTED`).

**Réponse — 200 :** `{ "items": [...], "total": N }`, chaque item incluant en plus
`surgeon: { id, displayName }` et `reviewedBy: { id, displayName } | null`.

### `POST /api/manager/surgeon-mission-requests/{id}/accept`

**AuthZ :** `ROLE_MANAGER`/`ROLE_ADMIN`. Body optionnel : `{ "reviewComment"?: string }`.

**Atomicité (§3/§9) :** entièrement dans une transaction
(`$em->wrapInTransaction()`), verrou pessimiste posé sur la demande avant toute
décision (relecture après verrou — protège contre une revue concurrente, §22).
Séquence : valider `status === PENDING` (sinon `409
SURGEON_MISSION_REQUEST_ALREADY_REVIEWED`) → vérifier l'absence de conflit planning
via `PlanningConflictDetectionService::findConflict()` (sinon `409
SURGEON_MISSION_REQUEST_CONFLICT`, **la demande reste PENDING, rien n'est créé**) →
créer la Mission via `MissionService::create()` (jamais un `new Mission()` ad hoc,
R-04) → `status = ACCEPTED` + `createdMission` posés ensemble → `AuditEvent`
→ commit → dispatch notification (hors transaction).

**Statut de la Mission créée : `DRAFT`** — même statut que toute création manager ad
hoc via `MissionService::create()` (l'unique point d'entrée officiel, qui pose
toujours `DRAFT`). Le manager peut encore l'ajuster avant de la publier explicitement
via `POST /api/missions/{id}/publish` (geste distinct, existant, inchangé).

**Réponse — 200 :** la demande sérialisée, `status: "ACCEPTED"`,
`createdMissionId` renseigné.

**Effets :** dispatch async `SurgeonMissionRequestDecidedMessage` (`accepted: true`)
vers le chirurgien — push d'abord, repli email si non livrable (même orchestration
que `CATALOGUE_REQUEST_RESOLVED`) ; `AuditEvent::SURGEON_MISSION_REQUEST_ACCEPTED`
(`record()` sur la Mission créée).

### `POST /api/manager/surgeon-mission-requests/{id}/reject`

**AuthZ :** `ROLE_MANAGER`/`ROLE_ADMIN`. Body requis : `{ "reviewComment": string }`
— `422` si vide/absent (§11, motif de refus obligatoire).

Même verrouillage/relecture que `accept()` — `409
SURGEON_MISSION_REQUEST_ALREADY_REVIEWED` si la demande n'est plus `PENDING`.
`status = REJECTED`, aucune Mission créée, jamais.

**Effets :** dispatch async `SurgeonMissionRequestDecidedMessage`
(`accepted: false`, `reviewComment`) vers le chirurgien ;
`AuditEvent::SURGEON_MISSION_REQUEST_REJECTED` (`recordGlobal()`).

### Transitions

```text
PENDING → ACCEPTED
PENDING → REJECTED
```
`ACCEPTED`/`REJECTED` sont terminaux en V1 — aucune transition depuis un état
terminal, aucune suppression d'une demande traitée, aucun `CANCELLED`.

## 45. Consultation encodage chirurgien + signalement d'anomalie (Lot 6, D-100)

Ferme la boucle Mission → encodage instrumentiste → consultation chirurgien →
signalement éventuel → traitement manager. Lecture strictement seule côté chirurgien —
aucune mutation d'encodage n'est jamais possible pour ce rôle. Voir D-100 pour
l'ensemble des décisions.

### `GET /api/missions/{id}/encoding` (inchangé dans sa forme, autorisation élargie)

**AuthZ :** `MissionVoter::VIEW_ENCODING` (lecture — nouveau, distinct d'`EDIT_ENCODING`
qui reste l'unique porte pour les mutations, inchangé). Manager/Admin : toujours
autorisé. Instrumentiste assigné : `DECLARED`/`ASSIGNED`/`IN_PROGRESS`/
`ENCODING_IN_PROGRESS`/`SUBMITTED`, plus `VALIDATED`/`CLOSED` en lecture seule depuis
D-146 bis (`allowedActions` contient alors `"view_encoding"`, jamais une action d'écriture).
**Chirurgien (nouveau) :**
`mission.surgeon === utilisateur authentifié`, statuts `DECLARED`/`ASSIGNED`/
`IN_PROGRESS`/`ENCODING_IN_PROGRESS`/`SUBMITTED`/`VALIDATED`/`CLOSED` (jamais
`DRAFT`/`OPEN`/`REJECTED`/`CANCELLED`) — `403` sinon, y compris pour une mission d'un
autre chirurgien (ownership toujours revérifiée côté serveur, jamais via l'ID seul).

`mission.allowedActions` contient désormais `"view_encoding"` pour un chirurgien
éligible. **D-154 (amende D-100) :** `"edit_encoding"` aussi quand
`SurgeonEncodingPolicy::canEditEncoding()` l'autorise (sa mission, avec instrumentiste,
commencée, statut `DECLARED` → `SUBMITTED`, encodage ni verrouillé ni facturé, aucun calcul
`LOCKED`) : il ajoute, modifie et supprime alors interventions et matériel par les endpoints
`/interventions` et `/material-lines` existants (avec `If-Match`). Jamais `"edit_hours"`,
`"start_encoding"`, `"submit"` ni `"encoding"`. Chaque intervention réelle et chaque ligne
de matériel porte désormais `version` (entier, concurrence D-154).

**Champ par champ, viewer chirurgien uniquement :** `materialLines[].item.billingStatus`
(catalogue/facturation, D-101) est absent du JSON (jamais `null` explicite, la clé
elle-même n'apparaît pas). Manager/instrumentiste : réponse strictement inchangée,
`billingStatus` toujours présent. Aucun autre champ financier n'a jamais existé sur ce
DTO (`PricingRule`/`computedAmount`/`fee`/`invoice`/salaire — hors périmètre de cet
endpoint).

### `POST /api/missions/{id}/encoding-anomaly-reports`

**AuthZ :** `ROLE_SURGEON` (`EncodingAnomalyReportVoter::SELF_ACCESS`) — l'appartenance
à la mission (`mission.surgeon === utilisateur authentifié`) est revérifiée dans le
service, jamais confiance dans l'URL seule.

Body :
```json
{
  "type": "MATERIAL_INCORRECT",
  "comment": "Le plateau tibial encodé n'est pas le bon."
}
```
`type` ∈ `INTERVENTION_MISSING`/`INTERVENTION_INCORRECT`/`MATERIAL_INCORRECT`/
`HOURS_INCORRECT`/`OTHER` — `422` si invalide. `comment` toujours requis (y compris
`OTHER`) — `422` si vide/absent. `422` si le statut de la mission n'est pas éligible
(mêmes statuts que `VIEW_ENCODING` côté chirurgien).

**Anti-duplication (§14) :** `409` si un signalement `OPEN` existe déjà pour
(mission, chirurgien authentifié) — un nouveau signalement redevient possible une fois
le précédent `RESOLVED`.

**Réponse — 201 :**
```json
{
  "id": 12,
  "missionId": 42,
  "reporter": { "id": 7, "displayName": "Charles Fontaine" },
  "type": "MATERIAL_INCORRECT",
  "comment": "Le plateau tibial encodé n'est pas le bon.",
  "status": "OPEN",
  "createdAt": "2026-08-09T10:00:00+02:00",
  "resolvedBy": null,
  "resolvedAt": null,
  "resolutionComment": null
}
```

**Effets :** dispatch async `EncodingAnomalyReportCreatedMessage` vers tous les
managers/admins actifs (in-app + push, jamais email) ;
`AuditEvent::ENCODING_ANOMALY_REPORTED` (`record()` sur la Mission, sans donnée
patient).

### `GET /api/missions/{id}/encoding-anomaly-reports`

**AuthZ :** chirurgien de la mission (self-scopé) ou manager/admin — `403` pour tout
autre rôle, y compris un autre chirurgien ou l'instrumentiste. Retourne tous les
signalements de la mission, triés `createdAt` DESC. Même forme d'objet que la réponse
de création, en tableau.

### `POST /api/encoding-anomaly-reports/{id}/resolve`

**AuthZ :** `ROLE_MANAGER`/`ROLE_ADMIN` (`EncodingAnomalyReportVoter::MANAGE`) —
jamais le chirurgien lui-même, jamais l'instrumentiste (aucune capacité de résolution
en V1). Body requis : `{ "resolutionComment": string }` — `422` si vide/absent.

**Concurrence :** verrou pessimiste posé sur le signalement avant toute décision
(même pattern que D-099) — `409 ENCODING_ANOMALY_REPORT_ALREADY_RESOLVED` si le
signalement n'est plus `OPEN` (déjà résolu par une résolution concurrente).

**Ne corrige jamais l'encodage automatiquement** — `resolve()` mute uniquement le
signalement (`status`, `resolvedBy`, `resolvedAt`, `resolutionComment`), jamais
`MissionIntervention`/`MaterialLine`. La correction réelle, si nécessaire, continue de
passer par les workflows existants (édition instrumentiste, reject/reopen manager).

**Réponse — 200 :** le signalement sérialisé, `status: "RESOLVED"`, `resolvedBy`/
`resolvedAt`/`resolutionComment` renseignés.

**Effets :** dispatch async `EncodingAnomalyReportResolvedMessage` vers le chirurgien
requester — push d'abord, repli email si non livrable ;
`AuditEvent::ENCODING_ANOMALY_RESOLVED` (`record()` sur la Mission).

### Transitions

```text
OPEN → RESOLVED
```
`RESOLVED` est terminal pour CE signalement — un nouveau signalement (même mission,
même chirurgien) redevient possible dès que le précédent est `RESOLVED`. Aucun
`CANCELLED`, aucune suppression.

## Suivi des encodages (D-118)

Cockpit opérationnel manager — répond à « qu'est-ce qui a été encodé, par qui, et
qu'est-ce qui réclame mon attention ? ». Volontairement distinct des statistiques
financières (D-077), qui répondent à « combien ».

`BillingVoter::MANAGE` sur toutes les routes (manager/admin). Aucun accès instrumentiste.
Aucune donnée patient n'est exposée.

### Filtres communs

| Paramètre | Type | Notes |
|---|---|---|
| `from` | ISO 8601 | inclusif ; absent = sentinel `1970-01-01`, jamais `now()` |
| `to` | ISO 8601 | **exclusif** ; absent = sentinel `9999-12-31` |
| `siteId`, `surgeonId`, `instrumentistId`, `firmId`, `interventionTypeId` | int > 0 | absent = tous |
| `missionType` | `BLOCK` \| `CONSULTATION` \| … | absent = tous |
| `encodingState` | liste séparée par des virgules | ex. `TO_ENCODE,SUBMITTED` |
| `page`, `limit` | int | défaut 1 / 50, `limit` max 200 |

La fenêtre de période porte sur `COALESCE(missionExecution.actualStartAt, mission.startAt)`
— identique à `/api/financial-statistics/overview`, pour que les deux écrans décrivent
exactement la même population.

Un filtre invalide retourne `422` avec un message explicite.

### `encodingState` — valeurs

État **dérivé**, jamais persisté, jamais un `MissionStatus` (définition canonique unique :
`EncodingStateResolver`, voir D-118).

| Valeur | Signification | Libellé FR |
|---|---|---|
| `UPCOMING` | mission pas encore terminée, aucun encodage commencé | À venir |
| `TO_ENCODE` | mission terminée, aucun encodage commencé | À encoder |
| `IN_PROGRESS` | encodage commencé, pas encore soumis | En cours |
| `SUBMITTED` | l'instrumentiste déclare avoir fini — action manager attendue | Soumis |
| `VALIDATED` | validé par le manager, **encore réouvrable** | Validé |
| `LOCKED` | facture émise ou mission `CLOSED` — irréversible | Verrouillé |
| `NOT_APPLICABLE` | `DRAFT`/`OPEN`/`REJECTED`/`CANCELLED` — aucun encodage attendu | Sans objet |

`VALIDATED` et `LOCKED` sont distincts bien que `validate()` pose `encodingLockedAt` :
seule une facture (`invoiceGeneratedAt`) ou `CLOSED` empêche réellement un `reopen()`.

### `financial.state` — valeurs

Statut synthétique, sans montant. Réutilise les définitions de D-077 (calcul actif =
`CALCULATED`/`APPROVED`/`LOCKED` ; document émis = `SENT`/`PAID`).

| Valeur | Signification | Libellé FR |
|---|---|---|
| `NOT_CALCULABLE` | mission pas encore éligible (seul `VALIDATED` l'est) | Pas encore calculable |
| `TO_CALCULATE` | éligible, calcul jamais lancé (jamais automatique) | À calculer |
| `CALCULATED` | calcul actif, aucun document émis | Calculé |
| `DOCUMENTED` | facture firme et/ou décompte émis | Facturé / Décompté |
| `PAID` | tous les documents rattachés sont `PAID` | Payé |
| `ANOMALY` | dernière tentative de calcul en échec, non résolue | Anomalie |

### `GET /api/billing/encoding-tracking`

Résumé de la période **et** page de missions dans une seule réponse : le cockpit affiche
toujours les deux ensemble.

Le `summary` porte sur **toute la période**, `items` sur la page demandée.

**D-184 — missions annulées.** Exclues par défaut de `items`, de `total` et de **tous** les indicateurs (`summary`, y compris `GET …/summary`) : elles ne sont jamais « Sans objet ». `includeCancelled=1` les ajoute à la liste seulement (consultation), avec `encodingState: "CANCELLED"` (« Annulée ») ; le `summary` les exclut toujours. La réponse porte `includeCancelled` et `cancelledCount` (annulées de la période, masquées ou affichées — jamais comptées). Les missions annulées restent en base et dans l'historique. Une mission non annulée réellement « Sans objet » (`NOT_APPLICABLE`) est inchangée.

**Réponse — 200 :**
```json
{
  "period": { "from": "2026-09-01T00:00:00+02:00", "to": "2026-10-01T00:00:00+02:00" },
  "summary": {
    "totalMissions": 28,
    "encodingExpected": 21,
    "upcoming": 4,
    "toEncode": 6,
    "inProgress": 2,
    "submitted": 3,
    "validated": 5,
    "locked": 1,
    "notApplicable": 7,
    "staleInProgress": 1,
    "financialAnomalies": 2,
    "encoded": 9,
    "missingEncoding": 7,
    "toTreat": 12,
    "hasFinanciallyEligibleMissions": true
  },
  "items": [
    {
      "missionId": 123,
      "startAt": "2026-09-10T08:00:00+02:00",
      "endAt": "2026-09-10T12:00:00+02:00",
      "missionType": "BLOCK",
      "missionStatus": "SUBMITTED",
      "encodingState": "SUBMITTED",
      "encodingStateLabel": "Soumis",
      "instrumentist": { "id": 5, "name": "Salve Decorte", "photoPath": "/uploads/profile-pictures/5.jpg" },
      "surgeon": { "id": 8, "name": "Dr Jean Dupont", "photoPath": null },
      "site": { "id": 2, "name": "Delta" },
      "hours": {
        "plannedMinutes": 240,
        "effectiveMinutes": 312,
        "effectiveSource": "ACTUAL_TIMES",
        "hasRealHours": true,
        "comparison": "OVER_PLAN"
      },
      "encoding": {
        "interventionCount": 2,
        "encodedInterventionCount": 1,
        "materialLineCount": 6,
        "submittedWithoutMaterial": false,
        "hasNoMaterialJustification": false,
        "isStale": false,
        "escalatedAt": null
      },
      "financial": { "state": "NOT_CALCULABLE", "label": "Pas encore calculable", "isBlocking": false, "anomalyCount": 0, "anomalyReasons": [] }
    }
  ],
  "total": 28,
  "page": 1,
  "limit": 50
}
```

**Champs dérivés du résumé** — exposés explicitement pour que le frontend ne les recompose
jamais (sinon le badge de navigation et la liste pourraient diverger) :

- `encoded` = `submitted + validated + locked`
- `missingEncoding` = `toEncode + staleInProgress`
- `toTreat` = `missingEncoding + submitted + financialAnomalies`
- `encodingExpected` = `totalMissions - notApplicable` — seul dénominateur honnête d'un
  taux d'encodage (une mission annulée n'est pas un encodage manquant)
- `staleInProgress` : sous-ensemble de `inProgress` dont la mission est déjà terminée
- `encoding.escalatedAt` (D-143, par mission) : date de l'alerte managers J+4, exposée tant
  que l'encodage est toujours attendu — l'alerte reste visible jusqu'à la soumission, même
  si la notification a été lue
- `hasFinanciallyEligibleMissions` : `false` quand il y a de l'activité mais que rien n'a
  atteint `VALIDATED` — déclenche le message explicatif de la page Statistiques

**Heures** — `plannedMinutes` et `effectiveMinutes` sont exposés côte à côte, avec
`effectiveSource` (`PLANNED` / `ACTUAL_TIMES` / `ACTUAL_EXPLICIT`) qui indique lequel a
servi. Il n'existe volontairement **aucun** champ `encodedMinutes` : la résolution peut
retomber sur le planifié, et ce nom laisserait croire à une saisie inexistante.
`hasRealHours` est `false` quand la source est `PLANNED`.

**`hours.comparison`** (D-136, additif) — comparaison réel / planifié pour le code couleur du
cockpit, calculée côté backend (le frontend ne compare jamais) : `NO_REAL_HOURS` quand
`hasRealHours = false` (le planifié de repli n'est jamais présenté comme conforme),
`WITHIN_PLAN` quand `effectiveMinutes <= plannedMinutes`, `OVER_PLAN` sinon.

**`encoding.encodedInterventionCount`** (D-122, additif) — interventions réelles portant au
moins une ligne active ; même définition, même requête que `progress.encodedInterventionCount`
de `GET /api/missions/{id}/encoding`.

**`photoPath`** (D-120, additif) — sur `instrumentist` et `surgeon` uniquement, jamais sur
`site` : chemin brut de la photo de profil (déjà publique ailleurs dans l'app), jamais
résolu en URL côté backend (`resolveApiAssetUrl()` côté frontend), `null` sans photo.

**`encoding.isStale`** — `true` quand `encodingState = IN_PROGRESS` et que la mission est
déjà terminée chronologiquement (même condition que `summary.staleInProgress`, exposée ici
par mission). Ajouté lors de l'intégration frontend : la vue "À traiter" en a besoin pour
lister les encodages en cours anormalement longtemps sans comparer `endAt` à "maintenant"
elle-même, ce qui dupliquerait une règle métier.

**`financial.anomalyCount` / `financial.anomalyReasons`** (D-138, additif) — vides hors
`ANOMALY`. En `ANOMALY` : ventilation, par motif, des anomalies du **dernier calcul échoué**
(`[{ "code": "MISSING_FIRM_MATERIAL_RATE", "label": "Tarif matériel manquant", "count": 9 }, …]`,
le plus fréquent d'abord). Codes = `FirmBillingReason` (identiques aux codes du moteur) ; un
échec sans anomalie exploitable compte pour un `CALCULATION_FAILED`, si bien qu'une mission
`ANOMALY` a toujours au moins un motif. `anomalyCount` = somme des `count`, égal au nombre
d'anomalies du détail ci-dessous.

**Résolution d'un échec (D-138)** — une mission est `ANOMALY` tant que son dernier
`FINANCIAL_CALCULATION_FAILED` n'est suivi (par **identifiant d'audit**, jamais par horodatage)
d'aucun `FINANCIAL_CALCULATION_CREATED`/`RECALCULATED` désignant un calcul encore actif.

**Limite** — `encodingState` filtre après dérivation, donc après pagination : sur une page
filtrée par état, `total` reflète la population avant filtrage (voir D-118).

### `GET /api/billing/encoding-tracking/missions/{missionId}/financial-anomalies` (D-138)

Détail du statut FINANCE d'une mission pour le tiroir du suivi. `BillingVoter::MANAGE`
(manager / admin) ; 404 si la mission n'existe pas. Lecture seule : ne persiste jamais de
calcul (D-141 : le moteur est seulement **évalué**, sans écriture ni audit). `state` est calculé exactement comme dans la liste (mêmes faits, même résolveur).
Hors `ANOMALY`, `anomalies` est vide et `retry` vaut `null`.

En `ANOMALY`, `anomalies` liste **toutes** les anomalies du dernier `AuditEvent
FINANCIAL_CALCULATION_FAILED` (le seul qui puisse justifier l'état, voir D-138), dans l'ordre du
moteur, traduites par `FinancialCalculationAnomalyExplainer` — la même traduction que la
worklist « Facturation firmes ». Le message technique du moteur n'est jamais renvoyé.

**Réponse — 200 :**

```json
{
  "missionId": 1040,
  "state": "ANOMALY",
  "label": "Anomalie",
  "isBlocking": true,
  "failedAt": "2026-10-08T06:29:04+02:00",
  "effectiveAt": "2026-10-01",
  "anomalies": [
    {
      "code": "MISSING_FIRM_MATERIAL_RATE",
      "category": "CONFIGURATION",
      "severity": "BLOCKING",
      "title": "Tarif matériel manquant",
      "explanation": "Aucun tarif applicable n'est configuré pour ce matériel (Arthrex) au 01/10/2026. S'il n'est jamais facturé, marquez-le « non facturable » dans le catalogue.",
      "firm": { "id": 5, "name": "Arthrex" },
      "element": { "type": "MATERIAL", "label": "SwiveLock C Anchor", "reference": "SwiveLock" },
      "action": { "code": "CONFIGURE_MATERIAL_RATE", "label": "Configurer le tarif" },
      "resolved": false,
      "currentResolution": { "kind": "ANOMALY", "label": "Toujours bloquant : tarif matériel manquant.", "rule": null },
      "referenceDate": "2026-10-01",
      "targetRules": [],
      "missionInterventionId": 107,
      "materialLineId": 153,
      "conflictingRules": [],
      "rowKey": "MATERIAL_LINE:153"
    }
  ],
  "newAnomalies": [],
  "recalculation": { "wouldSucceed": false, "remainingAnomalyCount": 10, "referenceDate": "2026-10-01" },
  "retry": { "kind": "CALCULATE", "calculationId": null }
}
```

- `category` : `CONFIGURATION` (tarif manquant), `ENCODING` (donnée d'encodage manquante ou
  invalide), `TECHNICAL` (code moteur non reconnu ou payload vide → `CALCULATION_FAILED`,
  jamais présenté comme un problème métier). `severity` est toujours `BLOCKING` : toute anomalie
  du moteur empêche le calcul entier (D-073 §14).
- `element.type` : `INTERVENTION` | `MATERIAL` (avec `reference`) | `INSTRUMENTIST` ; `null`
  pour une anomalie de mission (ex. durée invalide).
- `missionInterventionId` : intervention concernée, ou celle qui porte la ligne de matériel ;
  `materialLineId` : ligne concernée. Ids = ceux de `entries` de
  `GET /api/missions/{id}/encoding` (localisation dans le tiroir). Un élément supprimé depuis
  l'échec garde son id audité mais n'est plus localisable.
- `action.code` : `CONFIGURE_INTERVENTION_RATE` | `CONFIGURE_MATERIAL_RATE` |
  `CONFIGURE_INSTRUMENTIST_RATE` | `OPEN_MISSION`.
- `conflictingRules` : vide sauf pour `CONFLICTING_FIRM_INTERVENTION_RATE`,
  `CONFLICTING_FIRM_MATERIAL_RATE`, `CONFLICTING_INSTRUMENTIST_RATE` (plusieurs règles actives
  couvrent la même cible à la date de la mission ; le moteur n'en choisit aucune). Instantané
  audité : `[{ "id": 12, "unitPrice": "300.00", "currency": "EUR", "validFrom": "2026-01-01",
  "validTo": null }]` — `validTo` exclusif (D-072).
- `resolved` : la cause n'existe plus dans la configuration actuelle (D-141 : le moteur lui-même,
  rejoué en lecture seule — `FinancialCalculationService::evaluate()`). L'anomalie reste affichée tant qu'un calcul n'a pas abouti — l'historique d'audit
  n'est jamais modifié.
- **D-141** — `currentResolution` : ce que le moteur, rejoué maintenant en lecture seule, donne
  pour l'élément : `LINE` (tarif résolu ; `rule` = `{id, unitPrice, currency, validFrom, validTo,
  active}` ; jamais un montant validé), `FEE_NOT_APPLICABLE` (« Pas de forfait »),
  `MATERIAL_NOT_BILLABLE`, `ANOMALY` (toujours bloquant), `ELEMENT_REMOVED`, `RESOLVED` (anomalie de
  mission corrigée) ; `label` = phrase française à afficher telle quelle.
- **D-141** — `targetRules` : pour `MISSING_FIRM_*_RATE`, les tarifs existants de la cible (actifs
  ou non) dont aucun ne couvre `referenceDate` ; `[]` = aucun tarif n'a jamais été saisi.
  L'`explanation` distingue : tarifs hors période, prestation « avec forfait » sans tarif,
  prestation jamais configurée pour la firme, matériel sans décision de facturation
  (`UNSPECIFIED`) ou « facturable » sans tarif. « Pas de forfait » (`feeApplicable = false`) et
  « non facturable » ne produisent jamais d'anomalie.
- **D-141** — `newAnomalies` : anomalies qu'un recalcul produirait maintenant et que l'échec
  audité ne contenait pas (même forme, `detectedAfterFailure: true`) — ex. présence du délégué
  devenue pertinente après la validation de l'encodage. Hors `anomalies`, pour que la liste et le
  tiroir gardent le même décompte (D-138). `recalculation` : pronostic du moteur
  (`wouldSucceed`, `remainingAnomalyCount`, `referenceDate`) ; `null` hors `ANOMALY`.
- `retry` : relance possible, décidée par le backend — `CALCULATE` →
  `POST /api/missions/{id}/financial-calculations` ; `RECALCULATE` →
  `POST /api/financial-calculations/{calculationId}/recalculate` (un recalcul a échoué, le
  calcul précédent reste actif). `null` si la mission n'est plus `VALIDATED` ou si le calcul
  actif est `LOCKED` (jamais recalculé, D-073 §19).

#### Règles tarifaires contradictoires (D-138)

`PricingRuleWriteService` / `InstrumentistRateWriteService` refusent déjà tout chevauchement
(`409 PRICING_RULE_PERIOD_OVERLAP` / `INSTRUMENTIST_RATE_PERIOD_OVERLAP`). Si des données écrites
hors application en contiennent malgré tout :

- le calcul financier échoue en **422 `FINANCIAL_CALCULATION_ANOMALIES`** avec les anomalies
  `CONFLICTING_FIRM_INTERVENTION_RATE` / `CONFLICTING_FIRM_MATERIAL_RATE` /
  `CONFLICTING_INSTRUMENTIST_RATE` (contexte : cible + `conflictingRules`) — plus jamais un 500 ;
- tout autre endpoint qui résout un tarif répond **409 `PRICING_RULE_CONFLICT`** /
  **`INSTRUMENTIST_RATE_CONFLICT`**, `violations` = règles en cause (`id`, `unitPrice`,
  `currency`, `validFrom`, `validTo`) ;
- `GET /api/material-items` (manager), `GET /api/intervention-types/{id}/offerings` et
  `GET /api/firms/{firmId}/service-offerings` (manager, forfait unique hors option de choix)
  ne tombent pas : champ additif `pricingConflictRuleIds` (`null` hors conflit, sinon ids des
  règles) ; le prix courant / forfait vaut alors `null` — jamais un tarif choisi. Les écrans
  du catalogue affichent « Conflit tarifaire » (ids des règles en infobulle), toujours
  distinct de « Tarif non configuré » (aucune règle active).

### `GET /api/billing/encoding-tracking/summary`

Ventilation seule, sans liste. Mêmes filtres (hors pagination et `encodingState`).

Consommé par la page Statistiques financières pour expliquer une période sans donnée
financière au lieu d'afficher « Aucune donnée » — même service, même définition canonique,
les deux écrans ne peuvent pas se contredire.

**Réponse — 200 :** `{ "period": {...}, "summary": {...} }` — `summary` strictement
identique à celui de l'endpoint ci-dessus.

### `GET /api/billing/encoding-tracking/pending-validation-count` (D-121)

Badge de navigation « Suivi des encodages » — nombre **exact** de missions `SUBMITTED` en
attente de validation manager, **sans filtre de période** (`summary.submitted` ci-dessus est
filtré par période ; ce endpoint représente la file d'attente réelle à l'instant présent).
`BillingVoter::MANAGE`.

**Réponse — 200 :** `{ "count": 21 }`

## Planning vivant — périmètre opérationnel et diffusion d'une mission (D-125)

### `GET /api/missions?planningScopeOf={versionId}` — nouveau filtre

Calendrier opérationnel d'une `PlanningVersion` : toutes les missions de sa période et de ses
sites, **quelle que soit leur provenance** (générées, créées manuellement avant ou après la
génération, demande chirurgien acceptée…). Règle : missions de la version (hors REJECTED)
**plus** missions de statut opérationnel (hors DRAFT, DECLARED, REJECTED) dont `startAt` est
dans la période et le site dans les sites de la version (voir `PlanningVersionOperationalScope`).
404 si la version n'existe pas. `planningVersionId` reste inchangé et signifie **provenance**
(missions produites par cette génération). `limit` reste plafonné à 100 : paginer.

`GET /api/planning/versions/{id}/coverage-summary` et
`POST /api/planning/versions/{id}/apply-modifications` utilisent désormais ce même périmètre
(une mission non générée est comptée, éditable, et incluse dans le diff de notification ;
elle n'est jamais rattachée à la version). `cancel-all` reste limité à la provenance.

### `targetedOffer` sur `MissionListDto` / `MissionDetailDto` — nouveau champ

```jsonc
"targetedOffer": {
  "status": "PENDING" | "DECLINED",
  "instrumentist": { "id": 41, "name": "Salve Decorte" },
  "offeredAt": "2026-09-26T09:12:00+00:00",
  "declinedAt": null
} | null
```

`PENDING` = mission OPEN, non couverte (`covered: false`), en attente de la réponse de cet
instrumentiste. `DECLINED` = dernière demande refusée, aucune demande en attente. Calculé
serveur ; `null` pour toute mission non OPEN, assignée ou sans demande nominative.

`allowedActions` gagne : `dispatch` (manager, mission OPEN sans instrumentiste ni demande en
attente — rediffusable) et `decline_offer` (instrumentiste cible d'une demande en attente ;
`claim` = accepter).

### `POST /api/missions/{id}/publish` — comportement précisé

Corps inchangé (`{scope: "POOL"}` ou `{scope: "TARGETED", targetUserId}`). Accepté sur une
mission DRAFT, ou OPEN sans instrumentiste et sans demande en attente (rediffusion). Désormais :

- POOL → `AuditEvent MISSION_PUBLISHED_TO_POOL`, notifications pool inchangées
  (`MissionPublishedMessage`).
- TARGETED → éligibilité de la cible vérifiée (`evaluateForOffer` : INACTIVE, NO_SITE_MEMBERSHIP,
  ABSENT, SCHEDULE_CONFLICT) ; `AuditEvent MISSION_OFFERED_TO_INSTRUMENTIST`
  (`requiresAcceptance: true`) ; notification `MISSION_OFFERED` **à la cible uniquement**
  (plus aucun push « Nouvelle mission disponible » à tout le site).

Erreurs : 409 `INSTRUMENTIST_INCOMPATIBLE` (violations = raisons), 409 si une demande est déjà
en attente ou si la mission n'est pas diffusable, 404 cible introuvable / non instrumentiste,
422 `targetUserId` manquant.

### `POST /api/missions/{id}/assign-directly` — nouveau

Manager (`MissionVoter::PUBLISH`). Corps `{ "instrumentistId": 41 }`. DRAFT, ou OPEN sans
instrumentiste → **ASSIGNED immédiatement**, sans étape d'acceptation (accord obtenu hors
SurgicalHub). Éligibilité `STRICT_ASSIGNMENT` (INACTIVE, ABSENT, SCHEDULE_CONFLICT).
`AuditEvent MISSION_ASSIGNED_DIRECTLY` — payload `{assignmentMode: "DIRECT",
requiresAcceptance: false, fromStatus, instrumentistId, instrumentistName, actorId, actorName}`.
Notifications : `MISSION_ASSIGNED_DIRECTLY` à l'instrumentiste (confirmation, jamais une
demande ; in-app + push, email en repli, email activé par défaut) et `SURGEON_POST_COVERED` au
chirurgien.

**Réponse — 200 :** `MissionDetailDto` (`status: "ASSIGNED"`, `covered: true`).
Erreurs : 409 `INSTRUMENTIST_INCOMPATIBLE`, 409 mission non attribuable (ou prise entre-temps),
404, 422 `instrumentistId` manquant.

### `POST /api/missions/{id}/decline-offer` — nouveau

Instrumentiste cible d'une demande en attente (`MissionVoter::DECLINE_OFFER`, sinon 403).
Corps optionnel `{ "reason": "..." }` (≤ 500 caractères). La mission reste **OPEN, non
couverte** ; la publication est marquée refusée (`declinedAt`) et ne donne plus aucun droit à
la cible. `AuditEvent MISSION_OFFER_DECLINED` ; notification `MISSION_OFFER_DECLINED` au manager
qui a envoyé la demande (repli : tous les managers/admins actifs).
**Réponse — 200 :** `MissionDetailDto`. 409 si aucune demande n'est plus en attente.

Accepter une demande = `POST /api/missions/{id}/claim` (inchangé).

### `GET /api/missions/dispatch-candidates?siteId=&startAt=&endAt=[&missionId=]` — nouveau

Manager (`MissionVoter::CREATE`). Instrumentistes **rattachés au site** pour un créneau (mission
pas encore créée, ou `missionId` exclue de son propre conflit), annotés par le backend — même
forme que `GET /api/missions/{id}/eligible-instrumentists` :

```jsonc
{ "policy": "STRICT_ASSIGNMENT",
  "candidates": [{ "id": 41, "name": "Salve Decorte", "email": "...", "eligible": true,
                   "selectable": true, "reasons": [], "unavailability": null, "conflict": null }] }
```

422 si `siteId`/`startAt`/`endAt` manquent ou sont invalides (`endAt` > `startAt`).

### `POST /api/manager/surgeon-mission-requests/{id}/accept` — champ optionnel `dispatch`

```jsonc
{ "reviewComment": "…", "dispatch": { "mode": "POOL" | "TARGETED" | "DIRECT", "instrumentistId": 41 } }
```

Même diffusion qu'une mission créée manuellement. Validée **avant** l'acceptation : cible
inéligible → 409 `INSTRUMENTIST_INCOMPATIBLE`, la demande reste PENDING et aucune mission n'est
créée. `dispatch.mode` invalide → 422. Sans `dispatch` : comportement D-099 inchangé (mission
DRAFT). La réponse gagne `createdMissionStatus`.

### Preview V2 — champ additif `existingMissionStatus`

`POST /api/planning/v2/preview` : chaque ligne porte `existingMissionStatus` (statut de la
mission préexistante reflétée, sinon `null`). Une mission préexistante **publiée** occupant le
créneau d'un poste est montrée telle qu'elle est (son instrumentiste, ses heures,
`COVERED`/`UNCOVERED`) — `generate()` ne la modifie jamais (R-01).

### Preview V2 — champ additif `blockedReason` (D-152)

`POST /api/planning/v2/preview` : `blockedReason` vaut `SURGEON_INCOMPATIBILITY` quand
l'instrumentiste de la ligne (instrumentiste par défaut du poste, remplacement d'occurrence ou
mission publiée existante) est incompatible avec le chirurgien ; la ligne est alors `CONFLICT`
(« Bloqué — instrumentiste incompatible »), jamais `COVERED`, et garde `instrumentistId` pour que
le poste reste identifiable. `generate()` ne persiste jamais la paire (mission sans
instrumentiste, motif `SURGEON_INCOMPATIBILITY` dans `rejectedAssignments`). La seconde passe
« instrumentistes libérés » ne propose jamais une personne incompatible avec le chirurgien de la
ligne. `null` sinon.

`GET /api/planning/surgeon-posts` (et `GET/POST/PATCH` d'un poste) : champ additif
`instrumentistBlocked` (booléen) — l'instrumentiste par défaut du poste est devenu incompatible
avec son chirurgien ; le manager corrige le poste (`PATCH` avec un autre instrumentiste ou
aucun ; garder l'instrumentiste incompatible → 422).
### Preview V2 — confirmation ciblée multi-salles (D-156)

`POST /api/planning/v2/preview` et `GET /api/planning/v2/drafts/{id}` : chaque ligne porte
`multiRoomCount` (taille du groupe multi-salles : même personne, BLOC, même chirurgien, même
site, même jour, chevauchement strict, transitif), `multiRoomGroupKey` (empreinte du groupe :
composition et horaires) et `multiRoomConfirmation` (`REQUIRED` : proposé par les postes, à
confirmer avant déploiement ; `CONFIRMED` : confirmé dans ce brouillon ; `null` : pas de
groupe). Les lignes `SKIPPED`, `CONFLICT` et celles d'une mission déjà publiée n'en font
jamais partie. Pour une ligne liée à une mission du brouillon, le groupe est celui des
missions elles-mêmes (horaires réels de la mission), comme au déploiement.

Champ **envoyé** par l'éditeur : `multiRoomConfirmedKey` (dans `lines` de
`POST /api/planning/v2/generate` et de `PATCH /api/planning/v2/drafts/{id}`) — le manager a
confirmé le groupe de cette clé ; enregistré seulement si la clé correspond encore au groupe
au moment de l'enregistrement. Une ligne dont le manager a lui-même choisi l'instrumentiste
(différent de celui du poste, ou modifié dans le brouillon) confirme son groupe sans action
supplémentaire. Voir le 409 `MULTI_ROOM_CONFIRMATION_REQUIRED` de `POST /api/planning/v2/deploy`.

## Intégration MedVue — liaison des comptes et lecture des congés (D-140)

Contrat d'intégration **v1**, partagé avec MedVue (référence miroir côté MedVue :
`docs/surgicalhub-integration.md` §0 et §5). Règle fondatrice : **les données métier circulent
uniquement de SurgicalHub vers MedVue.** MedVue ne crée, ne modifie ni ne supprime jamais de
congé dans SurgicalHub ; les seuls appels MedVue → SurgicalHub sont la lecture des congés et la
dissociation technique d'une liaison. Aucun accès SQL, réseau Docker, volume ou secret
utilisateur partagé : HTTPS par les domaines publics (`api.surgicalhub.be`, `api.medvue.be`),
un secret machine distinct par sens.

### Décisions harmonisées (2026-10-10)

| # | Décision |
|---|---|
| D1 | `Absence` n'a pas de statut : toute absence SurgicalHub = `CONFIRMED` (indisponibilité ferme côté MedVue). Une absence supprimée dans SurgicalHub disparaît de l'instantané et est retirée par MedVue à la synchronisation complète suivante. Tout autre `status` futur est ignoré par MedVue. Aucun workflow d'approbation ajouté. |
| D2 | Les 4 rôles réels (`ROLE_ADMIN`, `ROLE_MANAGER`, `ROLE_SURGEON`, `ROLE_INSTRUMENTIST`) lient leur propre compte ; seul `ROLE_ADMIN` lie le compte d'autrui, avec un code généré par le compte MedVue cible. Un compte sans rôle métier ne peut rien lier. |
| D3 | Garde-fou administrateur : MedVue envoie un email au titulaire à chaque association ; l'association est visible et dissociable dans MedVue ; les emails des deux comptes ne sont pas comparés. |
| D4 | Dissociation depuis MedVue : `DELETE …/links/{linkId}` (ci-dessous). Une révocation côté SurgicalHub n'appelle pas MedVue : MedVue l'apprend par `410 link_revoked` à sa lecture suivante. |
| D5 | Fenêtre de synchronisation MedVue `[aujourd'hui − 90 j, aujourd'hui + 24 mois]` ; SurgicalHub accepte `to − from ≤ 850 jours`. |
| D6–D10 | Purement MedVue ; `docs/surgicalhub-integration.md` §0 de MedVue fait foi. Résumé (tranché par l'utilisateur le 2026-10-10) : D6 — un congé importé sorti de la fenêtre est conservé, sans purge ; D7 — cron 30 min, synchronisation initiale et manuelle, jamais dans le worker OR-Tools ; D8 — synchronisation tentée avant chaque génération, blocage au-delà de 24 h sans réussite (dérogation tracée réservée au créateur du planning) ; D9 — à la révocation (`410` ou « Dissocier »), les congés futurs importés sont retirés, le passé et le congé en cours sont conservés et retirables par le titulaire ; D10 — snapshots immuables. |
| D11 | MedVue ne modifie jamais SurgicalHub : seuls `GET …/absences` et le `DELETE` technique de D4. |
| D12 | `symfony/rate-limiter` ajouté à SurgicalHub (`symfony/http-client` côté MedVue). |

### Parcours d'association

1. Dans MedVue, le titulaire génère un code (12 caractères base32 de Crockford, affiché
   `XXXX-XXXX-XXXX`, 10 minutes, usage unique ; MedVue ne stocke que son empreinte).
2. Dans SurgicalHub, Profil → « Intégration MedVue » (ou, pour un ADMIN, Administration →
   Utilisateurs → fiche → « Intégration MedVue »), il saisit le code.
3. SurgicalHub vérifie le droit (`MedVueIntegrationVoter::MANAGE_LINK`), l'absence de liaison
   active, les limites d'essais, normalise le code puis appelle MedVue (`redeem`).
4. MedVue consomme le code et renvoie un `linkId` ; SurgicalHub enregistre la liaison
   (`medvue_account_link`) et l'audit `MEDVUE_LINKED`.

Le code n'est jamais stocké ni journalisé par SurgicalHub (ni logs, ni audit, ni Sentry —
`SentryIntegrationSecretScrubber` retire corps, query string et en-têtes des requêtes
`/api/medvue-integration/*` et `/api/integrations/medvue/*`).

### Endpoints utilisateur (JWT)

Adressés par l'identifiant du compte SurgicalHub visé (`{userId}` = l'utilisateur courant, ou
la fiche ouverte par un ADMIN). Droit : `MedVueIntegrationVoter::MANAGE_LINK` — soi-même pour
les 4 rôles métier, autrui pour `ROLE_ADMIN` seul ; sinon `403` (MedVue n'est jamais appelé).

#### `GET /api/medvue-integration/users/{userId}/link`

```json
{ "configured": true, "linked": true, "linkedAt": "2026-10-10T08:00:00+02:00",
  "linkedBy": { "id": 17, "displayName": "Alice Admin" } }
```

`configured: false` quand le serveur n'a pas les variables MedVue (le formulaire est masqué).

#### `POST /api/medvue-integration/users/{userId}/link`

Corps `{ "code": "K7QM-2XPA-9DRT" }` (majuscules/minuscules, espaces, tirets, O→0, I/L→1
acceptés). `201` + même forme que `GET`. Erreurs `{ "error": { "code", "message" } }` :

| HTTP | `code` | Cas |
|---|---|---|
| 422 | `invalid_code_format` | pas un code possible (MedVue non appelé) |
| 422 | `invalid_code` | MedVue : inconnu, expiré, remplacé ou consommé (indistinguables) |
| 409 | `already_linked` | ce compte SurgicalHub a déjà une liaison active (dissocier d'abord ; MedVue non appelé) |
| 409 | `surgicalhub_account_linked_elsewhere` | MedVue : ce compte SurgicalHub est encore lié à un autre compte MedVue |
| 409 | `medvue_account_already_linked` | MedVue : ce compte MedVue est lié à un autre compte SurgicalHub (à dissocier dans MedVue) |
| 409 | `link_conflict` | le `linkId` renvoyé est déjà actif pour un autre compte SurgicalHub |
| 429 | `rate_limited` | 5 essais / 15 min par acteur, 20 / 15 min par compte visé (`Retry-After`) |
| 502 | `medvue_unavailable` | réseau, délai de 10 s, redirection, 401/422 `validation_failed`/429/5xx de MedVue, réponse hors contrat |
| 503 | `medvue_not_configured` | variables MedVue absentes sur ce serveur |

Tout essai, réussi ou non, bien formé ou non, consomme les deux limiteurs ; chaque échec est
audité (`MEDVUE_LINK_FAILED`, payload `{reason, byAdministrator}`, jamais le code).

#### `DELETE /api/medvue-integration/users/{userId}/link`

`204`. Révoque la liaison active (titulaire ou ADMIN), audit `MEDVUE_UNLINKED`
(`via: SURGICALHUB`). Aucune absence touchée, aucun appel à MedVue. `404 not_linked` s'il n'y
a pas de liaison active.

### Appel SurgicalHub → MedVue : échange du code

```
POST {MEDVUE_API_BASE_URL}/api/integrations/surgicalhub/v1/link-codes/redeem
Authorization: Bearer {MEDVUE_REDEEM_TOKEN}
{ "code": "K7QM2XPA9DRT", "surgicalHubUserId": "4812",
  "surgicalHubDisplayName": "Dr Jeanne Martin", "actorDisplayName": "Alice Admin",
  "actorIsAdministrator": true }
```

Corps plat, champs inconnus refusés par MedVue. Réponses : `200 {"linkId","linkedAt"}` (une
même paire reconfirmée renvoie le même `linkId`) ; `422 invalid_code` ; `422 validation_failed` ;
`409 already_linked` ; `409 medvue_account_already_linked` ; `401` ; `429`. Toute autre
réponse = échec technique, rien n'est enregistré. Aucune donnée MedVue dans la réponse.
Délai 10 s, aucune redirection suivie.

### API machine MedVue → SurgicalHub (`/api/integrations/medvue/v1`)

Firewall dédié `medvue_integration`, déclaré avant `^/api` : `Authorization: Bearer <secret
MedVue → SurgicalHub>`, comparé en temps constant à l'empreinte SHA-256
`MEDVUE_INBOUND_TOKEN_SHA256` (plusieurs empreintes séparées par des virgules pendant une
rotation). Principal technique `ROLE_MEDVUE_INTEGRATION` sans `User`, reconnu uniquement par
`MedVueIntegrationVoter::MACHINE_READ`. Un JWT utilisateur n'y est jamais accepté (`401`) et le
secret machine n'ouvre aucune autre route `/api` (`401`). Garde-fou global 600 requêtes/min
(`429 rate_limited` + `Retry-After`). Toutes les erreurs portent `{"apiVersion": 1, "error"}`.

#### `GET /api/integrations/medvue/v1/links/{linkId}/absences?from=YYYY-MM-DD&to=YYYY-MM-DD`

Instantané **complet** des absences du titulaire qui intersectent `[from, to]` (bornes
incluses), en une seule requête, triées par `id`, sans pagination. `Cache-Control: no-store`.

```json
{
  "apiVersion": 1,
  "linkId": "0199c5…",
  "window": { "from": "2026-07-12", "to": "2028-10-10" },
  "generatedAt": "2026-10-10T08:00:00+02:00",
  "complete": true,
  "absences": [
    { "id": "8120", "startDate": "2026-12-12", "endDate": "2026-12-20",
      "status": "CONFIRMED", "updatedAt": null }
  ]
}
```

- `endDate` inclusive (convention `Absence`) ; `id` est l'identifiant stable de l'absence
  (chaîne). « Retirer un jour » au milieu d'une absence la raccourcit et crée une nouvelle
  absence (nouvel `id`) pour la suite.
- `updatedAt` toujours `null` (`Absence` n'a pas cette donnée).
- **Jamais exposés** : `reason` (texte libre, potentiellement médical), `createdBy`, sites,
  missions. La requête ne sélectionne que `id`, `dateStart`, `dateEnd`.

| HTTP | `error` | Sens pour MedVue |
|---|---|---|
| 200 | — | instantané complet (`complete: true`) → réconciliation |
| 400 | `invalid_window` | `from`/`to` absents, mal formés, inversés, ou `to − from > 850` jours |
| 401 | `unauthorized` | secret absent ou invalide |
| 404 | `link_not_found` | `linkId` jamais connu de SurgicalHub |
| 410 | `link_revoked` | `linkId` connu, plus aucune liaison active |
| 422 | `window_too_large` | plus de 1 000 absences dans la fenêtre (jamais de réponse tronquée) |
| 429 | `rate_limited` | garde-fou global |

Traitement côté MedVue (référence : `docs/surgicalhub-integration.md` de MedVue) :

- `410 {"apiVersion": 1, "error": "link_revoked"}` exact : seule réponse qui révoque la
  liaison côté MedVue et retire des congés importés.
- `404 {"apiVersion": 1, "error": "link_not_found"}` exact : la liaison est seulement
  **suspendue** (plus aucune lecture, rien n'est supprimé, titulaire prévenu). Cas typique : une
  restauration de SurgicalHub antérieure à la liaison. Elle reprend quand le titulaire saisit un
  nouveau code pour la même paire (même `linkId`, congés intacts) ; « Dissocier » dans MedVue
  envoie le `DELETE` ci-dessous, qui répondra alors probablement `404` sans conséquence.
  Garde-fou : au 2ᵉ `404` d'une même passe du cron, MedVue s'arrête et alerte ; tant que
  plusieurs liaisons sont suspendues, le cron n'appelle plus SurgicalHub.
- Toute autre réponse (page 404 HTML d'un proxy, 5xx, délai…) laisse ses données intactes.

**Retour arrière de SurgicalHub** : restaurer une sauvegarde antérieure à des liaisons ne
supprime donc aucun congé dans MedVue ; les titulaires concernés doivent seulement générer un
nouveau code et le saisir à nouveau.

#### `DELETE /api/integrations/medvue/v1/links/{linkId}`

Dissociation demandée depuis MedVue. `204` si la liaison était active (audit
`MEDVUE_UNLINKED`, `via: MEDVUE`, acteur = titulaire) **ou déjà révoquée** (idempotent) ;
`404 link_not_found` si jamais connue. Ne touche aucune absence.

### Liaison : modèle

`medvue_account_link` : `user_id`, `medvue_link_id`, `linked_by_id`, `linked_at`,
`revoked_at`, `revoked_by_id`, `revoked_via` (`SURGICALHUB` | `MEDVUE`). Au plus une ligne
active par compte et par `linkId` (`active_user_id` / `active_link_id` uniques, NULL une fois
révoquée). Plusieurs lignes historiques peuvent porter le même `linkId` (révocation SurgicalHub
puis reconfirmation de la même paire par MedVue).

## Vue Missions manager, demandes chirurgien en direct, journal d'activité (D-147)

### `GET /api/missions` — paramètres `q` et `order` (nouveaux, optionnels)

- `q` (≤ 100 caractères) : recherche libre, insensible à la casse. Découpée en termes
  (espaces) ; **chaque** terme doit correspondre à l'un des champs : nom complet du
  chirurgien, nom complet de l'instrumentiste, nom du site. Un terme numérique (`123` ou
  `#123`) correspond aussi à l'id de mission. `%` et `_` sont pris littéralement.
  Le cloisonnement par rôle (W10-1 : chirurgien/instrumentiste limités à leurs missions)
  s'applique avant la recherche, inchangé.
- `order` : `asc` | `desc` sur `startAt` (puis `id`, même sens). Défaut `desc` (inchangé).
  Toute autre valeur → `422`. `eligibleToMe=true` garde son ordre `ASC` fixe.

### `GET /api/manager/surgeon-mission-requests/counts`

**AuthZ :** `SurgeonMissionRequestVoter::MANAGE`. **Réponse — 200 :**
`{ "PENDING": n, "ACCEPTED": n, "REJECTED": n }` — les trois clés toujours présentes.
Source unique du badge « Demandes chirurgien » et des compteurs de l'en-tête Demandes.

### `GET /api/manager/surgeon-mission-requests/history?page=&limit=`

**AuthZ :** `SurgeonMissionRequestVoter::MANAGE`. Toutes les actions sur les demandes
(`SURGEON_MISSION_REQUEST_CREATED` / `_ACCEPTED` / `_REJECTED`), plus récentes d'abord.
Même réponse que le journal ci-dessous (`limit` ≤ 100, défaut 50).

### `GET /api/manager/audit-events`

**AuthZ :** `AuditJournalVoter::VIEW` (`ROLE_MANAGER` / `ROLE_ADMIN`). Lecture seule de
tous les `AuditEvent` (rattachés à une mission ou globaux), tri `id` DESC.

| Paramètre | Effet |
|---|---|
| `category` | `MISSION` \| `SURGEON_REQUEST` \| `PLANNING` \| `ENCODING` \| `FINANCE` \| `CATALOGUE` (`AuditEventType::category()`) — autre valeur → `422` |
| `eventType` | liste CSV de valeurs `AuditEventType` — valeur inconnue → `422` |
| `actorId`, `missionId` | filtres exacts |
| `from` (inclus), `to` (exclu) | ISO 8601 sur la date de l'événement — illisible → `422` |
| `q` | même règle que `GET /api/missions?q` sur auteur, chirurgien / instrumentiste / site de la mission, `#id` mission |
| `page`, `limit` | `limit` ≤ 100, défaut 50 |

**Réponse — 200 :**

```json
{
  "items": [{
    "id": 812,
    "eventType": "SURGEON_MISSION_REQUEST_REJECTED",
    "category": "SURGEON_REQUEST",
    "occurredAt": "2026-10-12T09:15:00+02:00",
    "actor": { "id": 3, "displayName": "Gérard Manager" },
    "mission": null,
    "surgeonMissionRequest": {
      "id": 41, "status": "REJECTED",
      "startAt": "…", "endAt": "…",
      "site": { "id": 1, "name": "…" },
      "surgeon": { "id": 5, "displayName": "…" }
    },
    "payload": { "surgeonMissionRequestId": 41, "reviewComment": "Bloc complet" }
  }],
  "total": 1, "page": 1, "limit": 50
}
```

`mission` (`id`, `status`, `startAt`, `endAt`, `site`, `surgeon`, `instrumentist`) est
renseigné quand l'événement porte une mission ; `surgeonMissionRequest` quand le payload
porte `surgeonMissionRequestId`. `payload` est renvoyé tel qu'enregistré.

## 46. Activité réalisée sans instrumentiste (D-155)

Une mission OPEN **commencée** que personne n'a couverte peut être déclarée réalisée sans
instrumentiste ; elle suit ensuite le cycle d'encodage existant, sans heures, et ne se calcule
que pour la firme.

### `POST /api/missions/{id}/declare-executed-without-instrumentist`

**AuthZ :** `MissionVoter::DECLARE_EXECUTED_WITHOUT_INSTRUMENTIST` — chirurgien de la mission
ou manager / admin ; mission OPEN, sans instrumentiste, `startAt ≤ maintenant`, pas déjà
déclarée (`403` sinon ; `409` si l'état a changé sous le verrou). Corps vide.

**Effets :** OPEN → ENCODING_IN_PROGRESS ; `executedWithoutInstrumentist` posé ; audit
`MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_DECLARED` (`declaredAs` = `SURGEON` | `MANAGER`). La
mission quitte le pool (plus de claim / offre / affectation).

**Réponse — 200 :** détail de mission.

### `POST /api/missions/{id}/cancel-executed-without-instrumentist`

**AuthZ :** `MissionVoter::CANCEL_EXECUTED_WITHOUT_INSTRUMENTIST` — manager / admin, mission
déclarée encore ENCODING_IN_PROGRESS et non verrouillée (`403` sinon).

```json
{ "reason": "Une instrumentiste était bien présente." }
```

`reason` obligatoire (`422` si vide). **Effets :** ENCODING_IN_PROGRESS → OPEN, fait effacé,
interventions / matériel conservés, audit `MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_CANCELLED`.

### Champs et actions

- Détail de mission : `executedWithoutInstrumentist: { declaredAt, declaredByName } | null`.
- `allowedActions` : `declare_executed_without_instrumentist` (chirurgien de la mission,
  manager), `cancel_executed_without_instrumentist` (manager) ; dans ce mode le chirurgien
  reçoit `edit_encoding` et `submit`, jamais `edit_hours`.
- `GET /api/encoding-tracking` (items) : `executedWithoutInstrumentist: { declaredByName } | null`.
- **D-171** — items : `submittedBy: { name, role: INSTRUMENTIST | SURGEON | MANAGER | null } | null`
  (auteur du dernier `MISSION_ENCODING_COMPLETED`, rôle sur la mission). Détail de mission
  (managers seulement) : `encodingValidationBlockedReason: string | null` — pourquoi « Valider
  l'encodage » n'est pas proposé, affiché tel quel. `allowedActions` manager :
  `complete_and_validate` (voir `POST .../complete-and-validate`).
- **D-171 (reprise)** — détail de mission : `encodingRevision: string | null` (managers, quand
  `complete_and_validate` est proposé) ; `encodingTakeover: { instrumentistName, hoursMissing } | null`
  (managers, quand c'est une reprise) ; `lastEncodingTakeover: { byName, at, hoursMissing } | null`
  et `hoursPendingAfterValidation: bool` (managers et instrumentiste affectée). Quand
  `hoursPendingAfterValidation` est vrai (mission `VALIDATED` sans heures réelles après une
  reprise), `allowedActions` contient `edit_hours` pour l'instrumentiste affectée et le manager
  (`remind_hours` pour le manager), et `PATCH .../execution` est accepté pour eux seuls ;
  interventions et matériel restent verrouillés. Une fois début et fin déclarés : verrouillées.
- **D-171 (facturation)** — calculs financiers (`GET /api/missions/{id}/financial-calculations`,
  `GET /api/financial-calculations/{id}`) : `instrumentistHoursPending` (calculé sans heures réelles :
  aucune ligne `INSTRUMENTIST_HOURLY`, firme facturable), `supplementOfCalculationId` (calcul
  complémentaire instrumentiste), `instrumentistSupplementAvailable` (complément possible maintenant).
  `MISSING_ACTUAL_HOURS` n'est plus une anomalie bloquante du calcul (code conservé pour l'historique).
  **`POST /api/missions/{id}/financial-calculations/instrumentist-supplement`** (`BillingVoter::MANAGE`) :
  calcul principal **verrouillé** et calculé sans heures, heures désormais déclarées, aucun complément
  actif → `201` calcul `CALCULATED` avec la seule ligne `INSTRUMENTIST_HOURLY` ; `409
  FINANCIAL_CALCULATION_INELIGIBLE` sinon (message : recalculez si non verrouillé, heures encore
  manquantes, complément déjà calculé) ; `422 FINANCIAL_CALCULATION_ANOMALIES` (tarif instrumentiste…).
  `POST /api/financial-calculations/{id}/recalculate` sur un complément non verrouillé : nouvelle
  version du complément (jamais du calcul principal).
- **D-171 (concurrence)** — `POST .../encoding/validate` accepte `{ "expectedRevision": "…" }`
  (`encodingRevision`, désormais servi aussi en `SUBMITTED`) : `409 ENCODING_CONCURRENT_MODIFICATION`
  si l'encodage a changé. Toute écriture d'encodage (interventions, matériel, demandes de catalogue,
  heures) et toute transition répond `409` (« La mission a été modifiée entre-temps… », rien
  d'enregistré) quand une transition a été validée depuis sa lecture.
- **D-171** — notification `ENCODING_TAKEN_OVER` (instrumentiste ; configurable, défauts in-app
  oui / e-mail non / push non) : payload `missionId`, `missionDate`, `siteName`, `managerName`,
  `hoursMissing` ; lien `/app/i/missions/{id}/encoding`.
- Soumission (`POST .../encoding/complete`, `.../submit`) et validation : heures non exigées
  dans ce mode (aucune n'existe) ; contenu et justification « sans matériel » inchangés.
- Calcul financier : accepté sans instrumentiste uniquement dans ce mode ; seules des lignes
  `FIRM_*`. Une mission classique sans instrumentiste reste `409 FINANCIAL_CALCULATION_INELIGIBLE`.
- Renvoi en correction / réouverture : `ENCODING_CORRECTION_REQUESTED` au **chirurgien**
  (lien `/app/s/missions/{id}/encoding`).

### D-165 — détail du conflit dans `CandidateEligibility.conflict`

Tous les rosters d'éligibilité (`GET /api/missions/{id}/eligible-instrumentists`,
`GET /api/planning/alerts/{id}/eligible-instrumentists`, `GET|POST /api/planning/v2/eligible-instrumentists`)
enrichissent `conflict` (champs existants inchangés) :

```json
{
  "missionId": 1085,
  "siteName": "CHIREC - Hôpital Delta",
  "startAt": "2026-10-23T07:45:00+02:00",
  "endAt": "2026-10-23T18:00:00+02:00",
  "surgeonName": "Phillipe Schiepers",
  "missionStatus": "IN_PROGRESS",
  "source": "PERSISTED"
}
```

`source` : `PERSISTED` (mission enregistrée — publiée, ou brouillon si `missionStatus = DRAFT`)
ou `PROPOSED` (ligne proposée dans l'éditeur, non enregistrée — `missionId` `null` pour une
nouvelle ligne). Un conflit avec une mission enregistrée est signalé en priorité.

`allowedActions` (manager / admin) gagne `reschedule` sur une mission `OPEN`, `ASSIGNED` ou
`IN_PROGRESS` : son horaire prévu est corrigeable depuis le planning (`IN_PROGRESS` : heures du
jour seulement). L'éditeur de planning en Mode Modification n'autorise le changement
d'instrumentiste et l'annulation que si `cancel` est présent (`OPEN`/`ASSIGNED`).

## 47. Raccourcis d'encodage — firmes et interventions récemment utilisées (D-178)

Lecture seule. **AuthZ :** `MissionVoter::EDIT_ENCODING` sur la mission (401 sans jeton, 403 sans
droit d'encodage, 404 mission/firme inconnue). Au plus deux entrées, plus récente d'abord, calculées
sur les interventions réellement enregistrées (missions annulées/refusées, firmes et types désactivés
exclus). Aucune donnée patient ni financière.

### `GET /api/missions/{id}/encoding-suggestions/firms`

Dernières firmes distinctes des interventions encodées par l'utilisateur connecté
(`mission_intervention.created_by_id` ; interventions antérieures à D-178, auteur inconnu : jamais prises en compte).

```json
{ "firms": [ { "id": 12, "name": "Stryker" }, { "id": 10, "name": "Arthrex" } ] }
```

### `GET /api/missions/{id}/encoding-suggestions/intervention-types?firmId={firmId}`

Derniers types distincts encodés avec cette firme sur les missions du chirurgien de la mission
`{id}` (tous instrumentistes confondus). Type retenu seulement s'il est actif et proposé par la
firme (prestation active ; firme sans prestation : catalogue actif). Firme désactivée ou mission
sans chirurgien : liste vide. `firmId` absent/invalide → 400 `FIRM_ID_REQUIRED`.

```json
{
  "firmId": 10,
  "surgeonId": 7,
  "interventionTypes": [ { "id": 3, "code": "OSTEO", "label": "Ostéotomie tibiale" } ]
}
```

`firmId=none` (« Aucune firme ») : derniers types encodés **sans firme** (`withoutFirm`) sur les
missions du chirurgien, limités aux types actuellement actifs et autorisés sans firme ; une firme
simplement absente (historique) n'y figure jamais. Réponse identique avec `"firmId": null`.

Sélectionner une suggestion = envoyer son `id` à `POST /api/missions/{id}/interventions` (§8),
inchangé : choix obligatoire, présence du délégué, firme obligatoire s'appliquent à l'identique.

`GET /api/missions/{id}/encoding` expose en complément `mission.surgeonId` (clé de rafraîchissement
des suggestions côté interface).

## 48. Interventions sans firme (D-178)

Le manager autorise un type d'intervention à être encodé « Aucune firme ». Seul ce choix explicite,
enregistré sur l'intervention (`withoutFirm: true`), rend une intervention légitimement sans firme ;
une firme simplement absente reste une donnée manquante (D-146 bis). Le paramétrage s'applique aux
**nouveaux encodages** : une intervention déjà enregistrée sans firme garde sa validité si
l'autorisation est retirée. Aucune règle n'est contournable par l'API.

| Endpoint | Champ | Règle |
|---|---|---|
| `PATCH /api/intervention-types/{id}` (`BillingVoter::MANAGE`) | `allowedWithoutFirm: bool` | Autorise / retire. `GET /api/intervention-types` et le catalogue de `GET /api/missions/{id}/encoding` (`catalog.interventionTypes[].allowedWithoutFirm`) l'exposent. **D-183** : le catalogue d'encodage expose aussi `selectableWithoutFirm` (sans rattachement effectif, ou autorisé) — c'est lui qui décide de la liste « Aucune firme », jamais le client. |
| `POST /api/missions/{id}/interventions` | `withoutFirm: true` | Exclusif de `primaryFirmId` (422 si les deux). Refusé (422) si le type n'est pas sélectionnable sans firme (D-183 : rattaché à une firme et non autorisé). Sans firme : ni réponse délégué ni choix obligatoire (un choix fourni est refusé). Sans `primaryFirmId` ni `withoutFirm` : 422 (D-146 bis). |
| `PATCH /api/missions/{id}/interventions/{iid}` | `withoutFirm: true` + `primaryFirmId: null` | Passage à « Aucune firme », contrôlé contre le catalogue actuel ; réponse délégué et choix effacés. `primaryFirmId: <id>` lève le marqueur. `primaryFirmId: null` seul : 422. Changer le type d'une intervention sans firme : nouveau type autorisé obligatoire. Une correction qui ne touche ni la firme ni le type ne revérifie rien. |
| `POST /api/missions/{id}/intervention-type-requests` | `withoutFirm: true` | Troisième réponse à la question de la firme, exclusive de `requestedFirmId` / `proposedFirmName` (422 `FIRM_AMBIGUOUS`). Réponse et liste manager (`GET /api/intervention-type-requests`) : `withoutFirm`. |
| `POST /api/intervention-type-requests/{id}/resolve` | `withoutFirm: true` (D-183) | Demande sans firme : `firmId` / `newFirmName` refusés (422). **D-183** : pour toute demande (même faite avec une firme), le manager peut choisir « Aucune firme » (`withoutFirm: true`, exclusif de `firmId` / `newFirmName` / `offeringDecision`, sinon 422 `FIRM_AMBIGUOUS`). Type existant sélectionnable sans firme, ou `newInterventionType: { code, label, allowedWithoutFirm? }` — sans prestation, la nouvelle intervention est sélectionnable sans firme ; `allowedWithoutFirm` reste une autorisation facultative, jamais implicite. Code déjà utilisé : 409 `INTERVENTION_TYPE_CODE_EXISTS` (`existingInterventionType` à réutiliser) et transaction annulée (demande toujours en attente). L'intervention créée est `withoutFirm: true`, auteur = auteur de la demande ; la demande garde son lien (`resolvedInterventionType`). |

Lecture : `GET /api/missions/{id}/encoding` → `entries[].withoutFirm` (intervention ou demande).
**D-183 — demandes résolues** : `GET /api/intervention-type-requests` expose, en plus de la firme indiquée par l'instrumentiste (`requestedFirm`, `proposedFirmName`, `withoutFirm`, conservés tels quels), la résolution effective `resolution: { withoutFirm, firm: {id, name} | null } | null`, lue sur l'intervention créée à la résolution (`null` si non résolue ou sans intervention liée). Écran : « Demandée : … » et « Créée sans firme » / « Associée à … ».
Complétude (soumission/validation) : une intervention `withoutFirm` est complète sans firme. Calcul
financier : aucune ligne firme et jamais l'anomalie `MISSING_PRIMARY_FIRM` pour elle (évaluation
`WITHOUT_FIRM`) ; son matériel garde sa propre firme. Facturation firmes : motif `WITHOUT_FIRM`
« Réalisée sans firme » (non facturable).

## 49. « Mes heures » — relevé mensuel personnel de l'instrumentiste (D-179)

### `GET /api/me/hours?month=YYYY-MM[&siteId=]`

**AuthZ :** `MyHoursVoter::SELF_ACCESS` — `ROLE_INSTRUMENTIST` uniquement (`403` pour manager,
admin, chirurgien). Toujours limité à l'utilisateur connecté : aucun identifiant
d'instrumentiste n'est accepté. L'estimation est en plus gardée par
`MyHoursVoter::VIEW_OWN_ESTIMATE` (sujet = soi-même).

**Paramètres :** `month` obligatoire (`422` sinon) ; `siteId` optionnel, entier positif
(`422` sinon). Le filtre `siteId` s'applique à `items`, `summary` et `estimate` ; `sites`
couvre toujours le mois entier.

**Périmètre :** missions de l'instrumentiste dont `startAt` tombe dans le mois (heure de
Bruxelles) et dont l'encodage est soumis (`pending` = `SUBMITTED`) ou validé (`validated` =
`VALIDATED`, ou `CLOSED` / facturée), via `EncodingStateResolver`. Brouillons, missions à
encoder, rejetées (repassées en encodage) et annulées n'apparaissent jamais.

**Réponse — 200 :**

```json
{
  "month": "2026-10",
  "siteId": null,
  "sites": [{ "id": 3, "name": "CHU Brugmann", "count": 3 }],
  "summary": { "count": 10, "encodedMinutes": 4950, "validatedMinutes": 3495, "pendingMinutes": 1455, "validatedPct": 71, "missingHoursCount": 0 },
  "estimate": {
    "currency": "EUR", "encodedAmount": "3482.75", "validatedAmount": "2445.50",
    "hourlyRateMin": "40.00", "hourlyRateMax": "45.00", "unratedCount": 0,
    "lines": [{ "siteName": "CHU Brugmann", "rateType": "HOURLY_RATE", "unitAmount": "42.00", "minutes": 1545, "count": 3, "amount": "1081.50" }]
  },
  "items": [{
    "missionId": 1291, "date": "2026-10-30",
    "start": "2026-10-30T22:00:00+01:00", "end": "2026-10-31T03:00:00+01:00", "endsNextDay": true,
    "minutes": 300, "durationSource": "ACTUAL_TIMES", "missionType": "BLOCK", "status": "validated",
    "surgeonName": "Dr Martin Dubois", "site": { "id": 3, "name": "CHU Brugmann" },
    "estimate": { "rateType": "HOURLY_RATE", "unitAmount": "42.00", "amount": "210.00", "currency": "EUR" }
  }]
}
```

- **Heures** : uniquement les heures réellement encodées
  (`MissionExecutionService::resolveEffectiveDuration`). `ACTUAL_TIMES` = fin − début (le
  passage de minuit est porté par la date de fin, `endsNextDay`) ; `ACTUAL_EXPLICIT` = durée
  déclarée seule (`start`/`end` null). Sans heures réelles : `minutes`, `durationSource`,
  `start`, `end` null, la prestation compte 0 h (`missingHoursCount`). Jamais d'horaire
  planifié, aucune pause.
- **Heures encodées** = en attente + validées ; **heures validées** = `validated` uniquement.
- **Estimation** (indicative, jamais un montant validé) : par prestation,
  `FinancialCalculationService::evaluate($mission, instrumentistOnly: true)` — tarif
  personnel `HOURLY_RATE` × durée pour un bloc, forfait `CONSULTATION_FEE` pour une
  consultation, dates d'effet et arrondis du moteur. Rien n'est persisté. `estimate` vaut
  `null` quand aucune prestation du périmètre n'est valorisable (aucune section financière) ;
  `unratedCount` compte les prestations avec heures mais sans tarif. Jamais de tarif firme, de
  montant facturé ni de statut de paiement.
- **Aucune donnée patient ni texte libre** (commentaires, interventions, matériel).

## 50. Missions ↔ Planning V2 et prestations regroupées multi-salles (D-156)

Voir D-156 dans `docs/decisions.md` pour les règles complètes.

### `GET /api/missions` — bornes de dates (lot 1)

`from` / `to` : instant ISO 8601 avec offset (converti en heure de Bruxelles) ou valeur
sans offset (`2026-11-12`, `2026-11-12T08:00`), lue comme heure locale de Bruxelles. `to`
reste exclusif. Chaque élément porte en plus :

- `roomLabel` (`string|null`) — libellé de salle facultatif ;
- `prestation` (`object|null`) — prestation multi-salles de la mission, `null` si elle est
  seule : `{key, size, missionIds, plannedStartAt, plannedEndAt, plannedUnionMinutes}` ;
- `scheduleConflictMissionIds` (`int[]`) — vrais conflits d'horaire de l'instrumentiste
  (chevauchement qui n'est pas une double salle légitime). Calculés par le serveur ; le
  client ne recalcule jamais de conflit.

Avec `eligibleToMe=true`, chaque élément porte aussi `claimBlock` (BL-136) : `null` si la personne peut prendre
la mission, sinon `{code, message, resolvable}`, calculé avec la règle même de la prise
(`MissionEligibilityService::evaluate()`). `resolvable: true` : elle peut lever l'obstacle (son congé). L'offre
reste listée ; `POST /claim` contrôle toujours tout.

Mêmes champs dans `GET /api/instrumentist/missions/sync`. `GET /api/missions/{id}` expose
`roomLabel`.

### `POST /api/missions` — création et diffusion en une requête (lot 1)

Champs optionnels : `dispatchMode` (`POOL` | `TARGETED` | `DIRECT`) et
`dispatchInstrumentistId`. La diffusion est validée AVANT la création (un choix inéligible
est refusé, rien n'est créé), puis appliquée dans la même requête. Échec résiduel après
création : `409 MISSION_CREATED_NOT_DISPATCHED`, `error.missionId` = la mission créée en
DRAFT (l'ouvrir, ne pas recréer). Sans `dispatchMode` : comportement inchangé (DRAFT).

### `GET /api/missions/{id}/prestation`

Prestation dynamique de la mission (une mission seule = prestation de taille 1). Droit :
`MISSION_VIEW` sur chaque mission du groupe.

```json
{
  "key": "p674-675", "size": 2, "missionIds": [674, 675], "date": "2026-11-04",
  "missions": [
    { "id": 674, "ordinal": 1, "label": "Mission 1/2 · 07h45–13h00 · n° 674", "roomLabel": null,
      "startAt": "…", "endAt": "…", "plannedMinutes": 315, "status": "ENCODING_IN_PROGRESS",
      "imputedMinutes": 315, "effectiveMinutes": 315, "effectiveSource": "PRESENCE_SHARE",
      "linkedToPresence": true, "hasOwnHours": false, "interventionCount": 2,
      "activeMaterialLineCount": 3, "noMaterialComment": null, "allowedActions": ["…"] }
  ],
  "instrumentist": {"id": 18, "name": "…"}, "surgeon": {"id": 8, "name": "Dr …"}, "site": {"id": 1, "name": "…"},
  "planned": { "startAt": "…", "endAt": "…", "unionMinutes": 615 },
  "presence": { "id": 9, "revision": 2, "actualStartAt": "…", "actualEndAt": "…", "totalMinutes": 615,
                "missionIds": [674, 675], "allocationRule": "EARLIEST_END_FIRST" },
  "unlinkedMissionIds": [], "ownHoursMissionIds": [],
  "statuses": ["ENCODING_IN_PROGRESS"], "globalStatus": "ENCODING_IN_PROGRESS",
  "fingerprint": "sha256…", "allowedActions": ["edit_presence", "submit"]
}
```

Complément D-156 (encodage unique, 2026-11-02) : chaque mission porte aussi `isReference` et
`carriesContent` ; la vue porte `referenceMissionId` (mission qui reçoit tout nouvel
encodage, décidée par le serveur : plus petit id parmi les missions qui portent des
interventions, du matériel ou des demandes au catalogue, sinon plus petit id),
`otherEncodedMissionIds` (autres missions portant du contenu historique, jamais déplacé),
`encoding` (`{interventionCount, encodedInterventionCount, materialLineCount}` de toute la
prestation, même requête que le suivi) et `noMaterialJustificationRequired` (aucune ligne de
matériel active sur toute la prestation).

`globalStatus` = le statut commun, ou `MIXED`. `allowedActions` : `edit_presence` si
`MISSION_EXECUTION_UPDATE` est accordé sur chaque mission, `submit` si `MISSION_SUBMIT` est
accordé sur chaque mission encore à soumettre. `hoursLockedByMissionIds` (`int[]`) : missions
pour lesquelles le lecteur n'a pas `MISSION_EXECUTION_UPDATE` (soumise, validée…) — une seule
suffit à verrouiller les heures communes ; sert à l'expliquer, jamais à décider côté client.

### `PUT /api/missions/{id}/prestation/presence`

Heures réelles de la prestation, saisies une fois. Corps : `actualStartAt` (requis),
`actualEndAt` (optionnel = brouillon, D-143), `expectedMissionIds` (requis),
`expectedRevision` (si une présence existe), `convertOwnHours` (confirmation explicite de
remplacer des heures propres déjà saisies). Droit : `MISSION_EXECUTION_UPDATE` sur chaque
mission. Prestation d'une seule mission sans présence : identique à
`PATCH /api/missions/{id}/execution`. Réponse : la vue `GET …/prestation`.

Erreurs `409` (`error.code`) : `PRESTATION_CHANGED` (composition différente, avec
`currentMissionIds`), `PRESENCE_REVISION_CHANGED`, `PRESTATION_HAS_OWN_HOURS` (avec
`missionIds`), `PRESTATION_PRESENCE_CONFLICT`, `PRESENCE_ENCODING_LOCKED`,
`PRESENCE_FINANCIALLY_SETTLED`. `422` : fin ≤ début.

### `POST /api/missions/{id}/prestation/submit`

Soumission commune. Corps : `fingerprint` (requis, celui de la vue), `noMaterialComment`
(une justification pour toute la prestation — complément D-156 : exigée seulement si
aucune mission ne porte de matériel actif, et alors posée sur chaque mission ; sinon aucune
mission n'est marquée « sans matériel »). Droit :
`MISSION_SUBMIT` sur chaque mission encore à soumettre. Tout ou rien, dans une transaction ;
les missions déjà `SUBMITTED` sont laissées telles quelles. Erreurs : `409 PRESTATION_CHANGED`
(empreinte différente), `422 ENCODING_INCOMPLETE` (avec `missing`), `422` sans matériel ni
justification.

Dans une prestation de 2+ missions, `PATCH /api/missions/{id}/execution`,
`PATCH /api/missions/{id}/service`, `POST /api/missions/{id}/encoding/complete` et
`POST /api/missions/{id}/submit` répondent `409 PRESTATION_REQUIRES_COMMON_HOURS` /
`PRESTATION_REQUIRES_COMMON_SUBMIT` (avec `prestationMissionIds`).

`GET /api/missions/{id}/execution` expose en plus `presence` (`{id, revision, actualStartAt,
actualEndAt, totalMinutes, missionIds}` ou `null`) et `prestationMissionIds`. Pour une
mission liée, `actualStartAt` / `actualEndAt` sont `null` et `actualDurationMinutes` est la
part imputée (`effectiveDurationSource = PRESENCE_SHARE`).

### Complément D-156 — encodage unique et décisions sur toute la prestation (2026-11-02)

- `POST /api/missions/{id}/interventions`, `…/material-lines`, `…/intervention-type-requests`
  et `…/material-item-requests` sur une mission d'une prestation de 2+ missions qui n'est pas
  sa mission de référence : `409 PRESTATION_REFERENCE_REQUIRED` (`error.referenceMissionId`,
  `missionId`, `prestationMissionIds`), rien n'est créé — jamais une redirection. Exception :
  `…/material-lines` et `…/material-item-requests` dont `missionInterventionId` (ou
  `interventionDraftId`) désigne une intervention (ou demande) historique de CETTE mission sont
  acceptés — le matériel reste sur la mission de son intervention. Modifier ou supprimer un
  élément existant reste possible sur sa mission d'origine.
- `GET /api/missions/{id}/prestation/encoding` : l'encodage de toute la prestation en une
  liste, même contrat que `GET /api/missions/{id}/encoding`. `mission`, `catalog`,
  `coherenceSummary`, `encodingComments` et `prestation` : ceux de la mission de référence ;
  `entries` / `interventions` / `interventionTypeRequests` : ceux de la référence et des
  missions portant du contenu historique (historique d'abord) ; `progress` : toutes les entrées
  servies. Chaque entrée porte `missionId` : le client y adresse toute modification de
  l'élément et de son matériel. Droit : `MISSION_VIEW` sur chaque mission du groupe et
  `MISSION_VIEW_ENCODING` sur chaque mission dont le contenu est servi. Les entrées de
  `GET /api/missions/{id}/encoding` portent aussi `missionId`.
- `GET /api/missions/{id}/encoding` porte `prestation` : `null` pour une mission seule, sinon
  `{size, missionIds, referenceMissionId, acceptsNewContent}`.
- `GET /api/missions/{id}` porte `prestation` (`{key, size, missionIds, plannedStartAt,
  plannedEndAt, plannedUnionMinutes}` ou `null`) ; pour une mission d'une prestation,
  `encodingRevision` est l'empreinte de TOUTE la prestation.
- `POST /api/missions/{id}/encoding/validate`, `…/reject`, `…/reopen` et
  `…/complete-and-validate` sur une mission d'une prestation s'appliquent à toute la
  prestation, tout ou rien (verrou de chaque mission, composition revérifiée →
  `409 PRESTATION_CHANGED`). Valider : toutes les missions non validées doivent être
  `SUBMITTED`. Renvoyer en correction : refusé si une mission est déjà validée (rouvrir).
  Rouvrir : les missions `VALIDATED` sont rouvertes, celles encore `SUBMITTED` renvoyées en
  correction ; une mission clôturée ou un calcul verrouillé bloque tout. Sinon
  `409 PRESTATION_STATUS_MISMATCH` (`statuses` par mission). Audit et message de cycle de vie
  par mission (`prestationKey`, `prestationMissionIds`), une seule notification par prestation.

### `POST /api/missions/{id}/encoding/detach-presence`

Correction contrôlée, manager (`MISSION_PRESENCE_DETACH`). Corps : `reason` (requis). La
mission quitte la présence (sans heures réelles ; rien n'est transféré ni effacé), les autres
missions sont réimputées, audit sur chaque mission. Erreurs : `409 PRESENCE_LAST_MISSION`,
`PRESENCE_ENCODING_LOCKED`, `PRESENCE_FINANCIALLY_SETTLED` ; `403` si la mission est
verrouillée ou non liée.

### `PATCH /api/missions/{id}/room-label`

Manager (`MISSION_EDIT_ROOM_LABEL`, mission ni annulée ni refusée). Corps : `roomLabel`
(≤ 60 caractères ; vide ou `null` = retiré). Audit `MISSION_ROOM_LABEL_CHANGED`. Purement
descriptif.

### Données encodées — `409 MISSION_HAS_ENCODING_DATA`

`reassign`, `release`, `cancel`, `updateSchedule` (et `assign` remplaçant un instrumentiste)
refusent une mission qui porte des heures, une présence, des interventions, du matériel ou
des demandes. `error` : `missionId`, `operation`, `confirmable`, `hasOwnHours`, `presenceId`,
`interventionCount`, `materialLineCount`, `interventionRequestCount`. Si `confirmable` est
vrai (interventions / matériel seuls), `POST /api/missions/{id}/reassign` accepte
`confirmEncodingData: true` et `encodingDataReason` (requis) ; les données restent sur la
mission.

### Valorisation — anomalies D-156

`SHARED_PRESENCE_STALE`, `SHARED_PRESENCE_SETTLED`, `OVERLAPPING_HOURS_IN_PRESTATION`
(catégorie ENCODING, action « Corriger les heures communes de la prestation »). Le snapshot
d'une ligne `INSTRUMENTIST_HOURLY` valorisée sur une présence porte `presenceId`,
`presenceRevision`, `presenceTotalMinutes`, `presenceTotalAmount`, `prestationMissionIds`,
`imputedMinutesByMission`, `imputedAmountByMission`, `allocationRule`. L'approbation d'un tel
calcul est refusée si la présence a changé depuis.

### Suivi des encodages

Chaque élément de `GET /api/billing/encoding-tracking` porte `prestation`
(`{key, missionIds, plannedUnionMinutes}` ou `null`) : un total d'heures planifiées compte
chaque prestation une fois.

### Planning V2 — identité stable des lignes (intégration 2026-11-02)

- Chaque ligne d'aperçu / de brouillon porte `occurrenceDate` (`YYYY-MM-DD`) : avec
  `postId`, l'occurrence du poste qu'elle représente (date d'origine pour une occurrence
  déplacée). L'éditeur la renvoie telle quelle dans `lines` de `POST /api/planning/v2/generate`
  et `PATCH /api/planning/v2/drafts/{id}` ; absente, la date de la ligne est utilisée.
- `GET|POST /api/planning/v2/eligible-instrumentists` : paramètre facultatif `missionType`
  (type du créneau d'une ligne pas encore enregistrée) et champ `missionType` de chaque
  proposition. Une proposition BLOC du même chirurgien et du même site, simultanée, n'est
  jamais un `SCHEDULE_CONFLICT` (prestation multi-salles).
- Une mission liée à une présence commune n'expose jamais `edit_hours` dans
  `allowedActions` : ses heures se corrigent par `PUT /api/missions/{id}/prestation/presence`.

### Console — `app:mission:link-schedule-posts`

`--from=YYYY-MM --to=YYYY-MM [--site=ID ...] [--apply]` : rattache les missions générées
avant le lien stable à leur occurrence de poste, telle que le générateur les rapproche
aujourd'hui. Sans `--apply` : liste seule, code 1 s'il reste des liens à écrire. Classes :
`CLEAR`, `INTERCHANGEABLE` (missions équivalentes que rien ne distingue — rattachées),
`TO_REVIEW` (missions équivalentes qui diffèrent — jamais rattachées). Écrit uniquement
`mission.schedule_post_id` et `mission.schedule_occurrence_date`, en une transaction.
### `PUT /api/missions/{id}/prestation/presence` — correction par un manager (2026-11-02)

Champ `reason` obligatoire quand l'appelant est manager / admin (422 sinon) : correction
motivée des heures communes de toute la prestation, historisée (motif, heures et parts
avant/après). Les calculs `CALCULATED` des missions deviennent obsolètes
(`obsoleteFinancialCalculationIds` dans l'audit) ; `409 PRESENCE_FINANCIALLY_SETTLED` si un
calcul est approuvé ou verrouillé, `403` si une mission n'est plus corrigeable (Voters).

## 51. Suivi manager des heures instrumentistes (D-180)

**AuthZ :** `InstrumentistHoursVoter::VIEW` — `ROLE_MANAGER` ou `ROLE_ADMIN` actif (`403` pour
instrumentiste et chirurgien, `401` sans jeton). Lecture seule. Le serveur calcule tout
(périmètre, durées, montants, totaux, filtres, pourcentages, tri) : le client n'affiche que ces
valeurs. Handoff figé : `docs/design/Instruction design/handoff-heures-instrumentistes/`.

**Règles (reprises de D-179, jamais réimplémentées)** : chaque prestation passe par
`MyHoursService::prestationRow()` — périmètre et statut (`EncodingStateResolver` : soumise →
`pending`, validée ou clôturée → `validated`), durée réelle (`resolveEffectiveDuration`,
parts imputées `PRESENCE_SHARE` D-156 comprises, sans double comptage), estimation
(`FinancialCalculationService::evaluate($mission, true)`, tarif personnel horaire ou forfait
consultation). Une ligne de liste est, à la minute et au centime, le relevé `GET /api/me/hours`
de l'instrumentiste pour le même mois et le même site. Mois d'appartenance = `startAt` planifié,
heure de Bruxelles.

### `GET /api/manager/instrumentist-hours?month=YYYY-MM[&siteId=][&q=][&sort=][&direction=][&limit=]`

**Paramètres** (`422` si invalides) : `month` obligatoire, jamais dans le futur ; `siteId` et
`limit` entiers positifs ; `q` ≤ 100 caractères (prénom/nom, insensible à la casse et aux
accents) ; `sort` ∈ `name`, `encodedMinutes`, `validatedMinutes` (défaut), `encodedAmount`,
`validatedAmount`, `previousMonthPct`, `personalAveragePct` ; `direction` ∈ `asc`, `desc`
(défaut). Les valeurs indisponibles (`null`) sont toujours en fin de liste ; égalité → nom.
`limit` = classement : les `limit` premières lignes ayant des heures validées (carte Top 5 :
`limit=5`, sans site ni recherche).

**Lignes** : toutes les instrumentistes actives (même à 0h00) + les inactives ayant au moins
une prestation dans le mois et le site. `totals` porte sur le périmètre filtré (site + `q`),
jamais limité par `limit`, sans évolution globale. `sites` couvre le mois entier.

```json
{
  "month": "2026-10", "provisional": false, "asOfDay": null, "siteId": null, "q": null,
  "sort": "validatedMinutes", "direction": "desc",
  "sites": [{ "id": 3, "name": "CHU Brugmann" }],
  "reference": { "previousMonth": "2026-09" },
  "totals": { "instrumentistCount": 10, "count": 78, "pendingCount": 9, "encodedMinutes": 36195,
    "validatedMinutes": 32280, "pendingMinutes": 3915, "validatedPct": 89, "currency": "EUR",
    "encodedAmount": "23183.50", "validatedAmount": "20975.00", "unratedInstrumentistCount": 1, "unratedCount": 8 },
  "items": [{
    "instrumentist": { "id": 41, "firstname": "Nadia", "lastname": "Benali", "active": true },
    "count": 12, "pendingCount": 1, "missingHoursCount": 1,
    "encodedMinutes": 4230, "validatedMinutes": 4080, "pendingMinutes": 150,
    "estimateState": "RATED",
    "estimate": { "currency": "EUR", "encodedAmount": "3419.00", "validatedAmount": "3304.00", "consultationFeeCount": 3, "unratedCount": 0 },
    "ratio": 0.654,
    "comparison": {
      "previousMonth": { "validatedMinutes": 4320, "pct": -6, "available": true, "reason": null },
      "personalAverage": { "validatedMinutes": 3960, "pct": 3, "available": true, "reason": null,
        "monthsCounted": 6, "from": "2026-04", "to": "2026-09", "observableSince": "2025-03" }
    }
  }]
}
```

- `estimateState` : `RATED` (au moins une prestation valorisée), `UNRATED` (prestations
  valorisables sans tarif personnel : « Tarif manquant »), `NO_PRESTATION` (rien à valoriser :
  aucune prestation, ou prestations sans heures). `estimate.validatedAmount` vaut `"0.00"`
  quand un tarif s'applique mais qu'aucune prestation n'est validée (« ≈ 0,00 € », comme les
  totaux et le tiroir), et `null` (« — ») seulement quand des prestations validées n'ont aucune
  estimation ; `unratedCount` > 0 avec `RATED` = tarif
  partiellement manquant.
- `ratio` = heures validées / maximum du périmètre (barre du Top 5).
- **Comparaisons** (heures validées, pourcentages arrondis par le serveur — `round()` PHP,
  demi-unité loin de zéro, jamais réarrondis côté client) :
  - `previousMonth` : (M − M-1) / M-1. M-1 antérieur à l'historique observable →
    `reason: NO_REFERENCE` ; M-1 = 0 → `ZERO_REFERENCE` ; `pct` alors `null` (« — »).
  - `personalAverage` : moyenne des mois M-6 … M-1 restreints à l'**historique observable**
    (`observableSince` = mois de la première prestation connue, périmètre D-179, **tous
    sites**) ; mois sans prestation = 0 h ; le mois M n'en fait jamais partie ; `monthsCounted`
    < 6 = période raccourcie. Aucun mois → `NO_REFERENCE` ; moyenne nulle → `ZERO_REFERENCE`.
    `observableSince` n'est **jamais** une date d'entrée en activité : le modèle n'en a pas
    (une première prestation connue ne la prouve pas).
  - Filtre `siteId` : heures comparées du site ; `observableSince` et la période restent
    calculés tous sites.
  - Mois en cours : `provisional: true`, `asOfDay` = J ; M et chaque mois de référence sont
    comparés sur les jours 1→J (les heures affichées restent celles du mois).

### `GET /api/manager/instrumentists/{id}/hours?month=YYYY-MM[&siteId=]`

`404` si `{id}` n'est pas une instrumentiste. Réponse = relevé `GET /api/me/hours` de
l'instrumentiste (estimation comprise : `sites`, `summary`, `estimate`, `items`, mêmes champs
et mêmes valeurs) + `instrumentist` (`id`, `firstname`, `lastname`, `active`,
`profilePicturePath`), `comparison` (identique à sa ligne de liste), `provisional`, `asOfDay`.

Aucune donnée patient, aucun texte libre, aucun e-mail, aucun tarif firme, aucune heure planifiée.

**D-189 — `instrumentist.profilePicturePath`** (liste et tiroir) : chemin brut de la photo de
profil existante (`ProfilePictureStorage`, ex. `/uploads/profile-pictures/user-41-….jpg`), `null`
sans photo ; résolu par le client (`resolveApiAssetUrl`), jamais une URL construite par le serveur.

### `GET /api/manager/instrumentist-hours/export?month=YYYY-MM[&siteId=][&q=][&sort=][&direction=]` (D-189)

Synthèse PDF (A4 paysage) de la page : mêmes paramètres, mêmes contrôles (`422`) et mêmes
données que la liste ci-dessus (`InstrumentistHoursService::overview()` tel quel), **toutes** les
lignes (`limit` non accepté), les 4 indicateurs et la ligne de total du serveur. Évolutions
imprimées en vert ▲ (hausse), rouge ▼ (baisse), gris (0 %), « — » sans historique.
Si `totals.unratedInstrumentistCount > 0` (au moins une instrumentiste a des prestations sans tarif),
le total financier est déclaré **partiel** : mention « total partiel » sous les deux coûts de la
ligne de total, dans l'indicateur « Coût estimé validé », et encadré « Total financier partiel :
N instrumentiste(s) sans tarif, M prestation(s) non valorisée(s) » (`totals.unratedCount`).
Réponse `200 application/pdf`, `Content-Disposition: attachment; filename="heures-instrumentistes-YYYY-MM.pdf"`,
`Cache-Control: private, no-store`. Même autorisation (`InstrumentistHoursVoter::VIEW`).

### `GET /api/manager/instrumentists/{id}/hours/export?month=YYYY-MM[&siteId=]` (D-189)

« Décompte de prestations et d'honoraires » (A4 portrait) d'une instrumentiste indépendante.
`404` si `{id}` n'est pas une instrumentiste, `422` comme le tiroir. Contenu = prestations
**validées** du tiroir (`MyHoursService::statement()`), **une ligne par prestation**, ordre
chronologique (date, début, mission) : date, site, chirurgien, type (bloc / consultation),
début et fin réels (« — » pour une durée déclarée seule ou une part de présence commune D-156),
durée validée, tarif (horaire ou forfait) et montant de la prestation
(`FinancialCalculationService::evaluate()`). Les prestations en attente ne sont pas reprises
(seulement comptées). Récapitulatif : nombre de prestations validées, total des heures validées,
montant total = Σ des montants imprimés au centime (= `estimate.validatedAmount` du tiroir et
de la ligne de liste ; incohérence → erreur, jamais un PDF faux).

En-tête : SurgicalHub, période, numéro, date d'émission, nom, photo de profil si elle existe
(sinon initiales), dénomination, n° d'entreprise / TVA, e-mail et téléphone **seulement s'ils
sont renseignés** sur le compte. Ni émetteur, ni régime de TVA, ni statut de paiement : aucune
de ces informations n'est configurée — rien n'est inventé. Statut imprimé : « non émis » (le
document n'est pas un `InstrumentistStatement` du module Décomptes et n'en modifie aucun).

Référence du relevé (imprimée sous ce libellé, jamais « numéro de décompte ») : `DPH-YYYYMM-<id instrumentiste sur 4 chiffres>[-S<siteId>]-<empreinte>` où l'empreinte
= 6 premiers caractères hexadécimaux du SHA-256 des prestations imprimées (mission, minutes,
montant). Recalculée, jamais stockée : même contenu → même référence ; contenu modifié → autre référence.
Le document reste un relevé informatif, distinct du module comptable « Décomptes ».
Nom de fichier : `decompte-YYYY-MM-<nom-prenom>.pdf`. Aucune donnée patient ni texte libre.



## 52. Postes libres récurrents (D-194, Batch 02)

Un poste libre est un créneau récurrent **sans chirurgien**. Ses dates, sur un horizon glissant de
13 semaines, sont des lignes de « Salles disponibles » de source `FREE_POST` ; **aucune mission n'existe
avant une réservation**. Architecture et règles : ADR D-194 (`docs/decisions.md`) et
`docs/planning-v2-free-posts-spec.md` §18.

**AuthZ :** `PlanningVoter::PLANNING_MANAGE` sur toutes les routes (`403` sinon). Au Batch 02, aucune
route chirurgien ne montre ces dates : `GET /api/me/available-rooms*` se limite à `ABSENCE_RELEASE`,
et `POST /api/available-rooms/{id}/take-over` répond `403` sur une date `FREE_POST`. **Le Batch 03 ouvre
la réservation aux chirurgiens affiliés : voir §53.**

### Forme d'un poste

```json
{
  "id": 7, "title": "Mercredi – Delta", "site": {"id": 1, "name": "Delta"}, "type": "BLOCK",
  "period": "JOURNEE", "startTime": "08:00", "endTime": "18:00",
  "startDate": "2026-12-21", "endDate": null, "status": "ACTIVE",
  "recurrence": {"frequency": "WEEKLY", "interval": 2, "weekdays": [3], "anchorDate": "2026-12-23",
                 "monthWeeks": [], "weekPattern": "ALTERNATING", "effectiveWeekPattern": "ALTERNATING",
                 "effectiveAnchorDate": "2026-12-23", "effectiveInterval": 2, "referenceDate": "2026-12-23"},
  "counters": {"available": 7, "reserved": 0, "withdrawn": 0, "nextAvailable": "2026-12-23"},
  "horizonEnd": "2027-03-21", "createdAt": "…", "createdBy": {"id": 3, "name": "…"},
  "allowedActions": {"edit": true, "deactivate": true, "reactivate": false}
}
```

**Récurrence :** mêmes règles que les postes nominatifs (`RecurrenceRuleBuilder`, D-197).
- `weekPattern` doit valoir `EVERY_WEEK` ou `ALTERNATING` en `WEEKLY`. `ISO_EVEN` et `ISO_ODD` sont refusés (`400`).
- En `ALTERNATING`, `anchorDate` est la date de référence de la rotation et doit tomber un jour du poste (`400` sinon).

**Horaires :** `startTime` et `endTime` sont au format `HH:MM`. Par défaut, ce sont ceux de la période active
du site. Une période non configurée sur le site donne `422`.

### Impact

Toute écriture renvoie `impact`, avec `created`, `withdrawn`, `restored`, `retimed`, `reservedKept` et `horizonEnd`.
- `reservedKept` liste les dates **réservées** que la configuration ne produit plus (`[{date, reservedBy}]`).
- Ces dates sont conservées telles quelles : une réservation n'est jamais retirée ni re-horodatée par une
  modification du poste (D-15).

### Routes

| Méthode et chemin | Rôle |
|---|---|
| `GET /api/planning/free-posts?siteId=&status=` | Liste : `{items, horizonEnd}`, postes actifs d'abord. |
| `POST /api/planning/free-posts` | Création (`201`). Corps : `title` (120 car. max), `siteId`, `period`, `startTime?`, `endTime?`, `startDate`, `endDate?`, `recurrence`. Les dates de l'horizon sont matérialisées dans la même transaction. |
| `POST /api/planning/free-posts/preview` | Aucune écriture. Même corps, plus `postId?`. Renvoie `occurrences` (les 6 prochaines dates), `occurrencesInHorizon`, `horizonEnd`, `referenceDate`, `suggestedTitle` (« Mercredi matin – Delta »), `defaultHours` et `impact` (pour un poste existant). |
| `GET /api/planning/free-posts/{id}` | Détail. |
| `PATCH /api/planning/free-posts/{id}` | Modification partielle : poste plus `impact`. `status` / `active` sont refusés (`400`, transitions dédiées), un changement de site aussi (`400`). |
| `POST /api/planning/free-posts/{id}/deactivate` | Retire les dates **disponibles** futures (`POST_DEACTIVATED`) et conserve les réservées. Renvoie `409 FREE_POST_INVALID_TRANSITION` si le poste est déjà inactif. |
| `POST /api/planning/free-posts/{id}/reactivate` | Remet à disposition ce que la désactivation avait retiré, jamais une exception du manager. Renvoie `409 FREE_POST_INVALID_TRANSITION` si le poste est déjà actif. |
| `GET /api/planning/free-posts/{id}/occurrences?from=&to=` | Dates matérialisées, tous statuts. Par défaut, d'aujourd'hui à la fin de l'horizon ; 400 jours au plus. |
| `POST /api/planning/free-post-occurrences/{slotId}/withdraw` | Exception ponctuelle (`MANAGER_EXCEPTION`). Renvoie `409 FREE_POST_OCCURRENCE_RESERVED` si la date est réservée, `409 FREE_POST_INVALID_TRANSITION` si elle est déjà retirée. |
| `POST /api/planning/free-post-occurrences/{slotId}/restore` | Remise à disposition. Seulement si le poste est actif et que la règle produit encore cette date (`409` sinon). |
| `PATCH /api/planning/free-post-occurrences/{slotId}/schedule` | `{startTime, endTime}` pour cette seule date. Renvoie `409 FREE_POST_OCCURRENCE_RESERVED` si elle est réservée. |

**Convertir un poste nominatif (Batch 02b, `PLANNING_MANAGE`) :**

| Route | Effet |
|---|---|
| `GET /api/planning/surgeon-posts/{id}/convert-to-free-post/preview?effectiveDate=` | Aucune écriture. Renvoie `nominativeEnd`, `suggestedTitle`, `hours`, `horizonEnd`, `offeredDates`, `withheld [{date, reason (MISSION, RELEASED_ROOM, EXCEPTION), mission}]`, `manualExceptions`, `blockingDrafts` et `fingerprint`. |
| `POST /api/planning/surgeon-posts/{id}/convert-to-free-post` | `{effectiveDate, fingerprint, title?}`. Renvoie `201` et le poste libre. `409 FREE_POST_CONVERSION_DRAFT` si un planning en construction couvre les dates ; `409 FREE_POST_CONVERSION_CHANGED` si la situation a changé depuis l'aperçu ; `422` si la date ou le poste ne le permet pas. |

Le poste libre expose `convertedFrom {postId, surgeonName}`. Une date conservée expose
`occupiedBy {mission}` (`mission` nulle pour une salle déjà libérée par une absence) ; la remettre à disposition donne
`409 FREE_POST_ROOM_OCCUPIED`.

**Préaffecter une instrumentiste (Batch 04) :**

| Route | Effet |
|---|---|
| `GET /api/planning/free-posts/{id}/preassignment-candidates` | `{dates [{occurrenceId, date, selectable, reason}], candidates [{id, name, eligibleCount, total, dates}]}`. Manager. |
| `POST /api/planning/free-posts/{id}/preassignment-offers` | `{instrumentistId, occurrenceIds}`. Renvoie `201 {offered, skipped [{occurrenceId, date, message}]}` : une date devenue impossible n'empêche pas les autres. Manager. |
| `POST /api/planning/free-post-preassignments/{id}/release` | Retire la proposition ou libère l'instrumentiste ; la date reste proposée. Manager. |
| `GET /api/me/free-post-preassignments` | `{items}` : propositions, dates acceptées et missions issues d'une préaffectation, avec `respondBy`, `releaseOn`, `withdrawUntil`, `allowedActions {answer, withdraw}`. |
| `POST /api/me/free-post-preassignments/accept`, `/refuse` | `{ids}`. Renvoie `{done, rejected [{id, date, message}]}`. Renvoyer la même réponse est sans effet. |
| `POST /api/me/free-post-preassignments/{id}/withdraw` | Désistement jusqu'à J-14, réservé ou non ; `409` ensuite. Ne touche jamais la réservation du chirurgien. |

Le poste expose et accepte `releaseLeadDays` (0 à 60, 14 par défaut). Une occurrence expose `preassignment {id, status,
instrumentist, respondBy, releaseOn, missionId}` et `allowedActions.releaseInstrumentist`. Le réglage
`announceFreePosts` (§ réglages de communication par site) annonce les nouveaux postes aux chirurgiens.

Pour les routes d'occurrence :
- une date passée donne `409 FREE_POST_OCCURRENCE_PAST` ;
- une ligne qui n'est pas une date de poste libre, par exemple une salle libérée par absence, donne `404`.

**Occurrence :** `{id, occurrenceDate, period, startTime, endTime, status (AVAILABLE | CLAIMED | WITHDRAWN),
withdrawnReason, reservedBy, reservedAt, mission, allowedActions {withdraw, restore, reschedule}}`.

**Journal :** le poste passe par l'historique gouverné (`FREE_SCHEDULE_POST_*`). Les exceptions sont des
événements d'audit `ROOM_SLOT_WITHDRAWN`, `ROOM_SLOT_RESTORED` et `ROOM_SLOT_RESCHEDULED`, dans le domaine Salles.

**Console :** `app:free-posts:materialize [--dry-run]` prolonge l'horizon de tous les postes actifs. La commande
est idempotente et sérialisée par poste. Son activation en cron de production demande une autorisation distincte
(D-9).

## 53. Réservation ferme d'une date de poste libre (D-194, Batch 03 ; D-2, D-4)

Les dates `FREE_POST` sont visibles des chirurgiens affiliés au site
(`ReleasedOperatingRoomSlotRepository::SURGEON_VISIBLE_SOURCES` = `ABSENCE_RELEASE`, `FREE_POST`) dans
`GET /api/me/available-rooms*`, avec les mêmes règles de site et de date que les salles libérées (§26.3a-E). Aucune notification n'annonce
une nouvelle date de poste libre. ADR D-194 (`docs/decisions.md`, section Batch 03).

### Réserver — `POST /api/available-rooms/{id}/take-over`

Même route et même `ReleasedRoomSlotVoter::TAKE_OVER` que la reprise D-124 (chirurgien actif, affilié au site,
date non passée). Pour une date `FREE_POST` :

- **Corps obligatoire** : `{"firmCommitmentAcknowledged": true}`. L'écran l'envoie après avoir affiché
  l'avertissement d'engagement ferme (D-2). Toute autre valeur (absente, `false`, chaîne…) donne
  `409 FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED` sans rien écrire : un frontend ancien en cache ne réserve jamais
  sans avoir montré l'avertissement. Le corps est ignoré pour une salle `ABSENCE_RELEASE`.
- **Effet (une transaction, verrou pessimiste sur la date)** : `AVAILABLE → CLAIMED` et **une** mission `OPEN`
  au pool, sans instrumentiste, publiée aussitôt (D-4), rattachée à la version `ACTIVE` du mois du site si elle
  existe, sans version sinon. Pas de priorité 48 h (D-177) : la mission part directement au pool.
  `takeover_mission_id` est `UNIQUE` : une seule mission par réservation.
- **Rejeu idempotent** : la même réservation rejouée par le même chirurgien (double clic, requête relancée)
  renvoie `200` avec la date, sans rien créer ni notifier à nouveau.
- **Conflits** : ceux de la reprise (§26.3a-E) : `ROOM_SLOT_ALREADY_TAKEN` avec le message « Cette salle vient d'être réservée par
  Dr X. », `ROOM_SLOT_SURGEON_CONFLICT`, `ROOM_SLOT_SURGEON_ABSENT`, `ROOM_SLOT_NOT_AVAILABLE`. Le contrôle de
  conflit couvre aussi, sur les autres sites, les postes nominatifs non encore générés et les brouillons. Une
  double salle sur le même site reste permise (D-119). Une demande D-177 n'est jamais rapprochée d'une date de
  poste libre (`ROOM_SLOT_NOT_AVAILABLE`).

`POST /api/available-rooms/{id}/release` est refusé (`403`) sur une date de poste libre : la réservation est
ferme.

**Champs additifs d'un élément** (`GET /api/me/available-rooms*`, `GET /api/available-rooms`) :
`cancellationRequest` (dernière demande de la réservation en cours, ou `null`) et
`allowedActions.requestCancellation` / `allowedActions.cancelReservation`.

```json
"cancellationRequest": {
  "id": 5, "status": "PENDING", "reason": "…", "requestedBy": {"id": 3, "name": "Dr Arnaud"},
  "createdAt": "…", "decidedBy": null, "decidedAt": null, "decisionComment": null, "reopenRoom": null
}
```

### Demander l'annulation — `POST /api/available-rooms/{id}/cancellation-request`

**AuthZ :** `ReleasedRoomSlotVoter::REQUEST_CANCELLATION` — le chirurgien titulaire de la réservation, mission
`OPEN` ou `ASSIGNED`. Corps : `{"reason": "…"}`, obligatoire, 1 000 caractères au plus (`422` sinon). Réponse
`201` : l'élément de la date. **Rien ne change** tant qu'un manager n'a pas décidé : salle `CLAIMED`, mission et
affectation intactes. Les managers sont notifiés (`ROOM_CANCELLATION_REQUESTED`, lien
`/app/m/planning/v2?tab=rooms`). Erreurs `409` : `FREE_POST_CANCELLATION_PENDING` (une demande attend déjà),
`FREE_POST_MISSION_STARTED`, `FREE_POST_INVALID_TRANSITION`, `FREE_POST_OCCURRENCE_PAST`.

### Décider — routes manager (`PlanningVoter::PLANNING_MANAGE`)

| Route | Effet |
|---|---|
| `GET /api/planning/room-cancellation-requests?status=` | `PENDING` par défaut, `ACCEPTED`, `REFUSED` ou `ALL` (`400` sinon). `items[]` : la demande, plus `room {id, status, occurrenceDate, startTime, endTime, site, freePost}`, `mission {id, status, instrumentist}` et `allowedActions.decide`. |
| `POST /api/planning/room-cancellation-requests/{id}/accept` | Corps : `reopenRoom` (booléen obligatoire, `422` sinon), `comment?`. La mission est annulée par le workflow existant, et l'instrumentiste éventuelle est prévenue. La date redevient `AVAILABLE` (`reopenRoom: true`) ou passe `WITHDRAWN` / `RESERVATION_CANCELLED`. Le chirurgien est notifié (`ROOM_CANCELLATION_DECIDED`). |
| `POST /api/planning/room-cancellation-requests/{id}/refuse` | Corps : `comment?`. Rien ne change ; le chirurgien est notifié (`ROOM_CANCELLATION_DECIDED`). |
| `POST /api/available-rooms/{id}/cancel-reservation` | Annulation directe par un manager (`ReleasedRoomSlotVoter::CANCEL_RESERVATION`). Corps : `reason` obligatoire, `reopenRoom` obligatoire. Une demande en attente est acceptée avec. Le chirurgien est prévenu par l'annulation de la mission (`PLANNING_MISSION_CANCELLED`). |

Une décision déjà prise donne `409 FREE_POST_CANCELLATION_DECIDED`, et une mission commencée
`409 FREE_POST_MISSION_STARTED`. Une mission annulée par le chemin générique laisse la date `CLAIMED` : le
manager décide ensuite de son sort par `cancel-reservation`.

**Journal :** événements d'audit `ROOM_SLOT_CANCELLATION_REQUESTED`, `ROOM_SLOT_CANCELLATION_REFUSED` et
`ROOM_SLOT_RESERVATION_CANCELLED` (motif, demandeur, décideur, dates), dans le domaine Salles.

**Codes `FREE_POST_*` ajoutés au Batch 03 :** `FREE_POST_MISSION_STARTED`, `FREE_POST_CANCELLATION_PENDING`,
`FREE_POST_CANCELLATION_DECIDED`, `FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED`.
