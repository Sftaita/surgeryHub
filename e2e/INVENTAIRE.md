# SurgicalHub functional inventory, excluding "Générer planning"

I read the source only; nothing was executed. Labels were extracted from the TSX files. A few dialogs, marked **[verify]**, I only read partially.

**Path prefixes** (all under ``)
- `F/` = `frontend\src\app\features\`
- `P/` = `frontend\src\app\pages\`
- `S/` = `backend\src\Service\`
- `C/` = `backend\src\Controller\Api\`
- `V/` = `backend\src\Security\Voter\`

An untracked `e2e\` folder already exists, with `lib\config.mjs`, `stack\build-front.mjs`, `stack\start.mjs` and an empty `tests\`.

## 0. Cross-cutting facts

**Guards** (`frontend\src\app\router\AppRouter.tsx`)

| Prefix | Role | If the role is wrong |
|---|---|---|
| `/app/i/*` | INSTRUMENTIST | redirect to own home |
| `/app/s/*` | SURGEON | redirect to own home |
| `/app/m/*` | MANAGER or ADMIN | redirect to own home |
| `/app/admin/*` | ADMIN | `/app/forbidden` |

- `/app` redirects to the role's home, and unknown URLs go to `/`.
- `/app/m/billing/config` redirects to `/app/m/catalogue/prestations`.
- `/app/m/planning` redirects to `/app/m/planning/v2`.
- `/app/m/missions/:id` goes through `ManagerMissionRedirect` (D-168: one mission model, the drawer of the missions list).

**Mission statuses:** DRAFT, OPEN, ASSIGNED, IN_PROGRESS, ENCODING_IN_PROGRESS, SUBMITTED, VALIDATED, CLOSED, DECLARED, REJECTED, CANCELLED.

**Refresh and cron**
- Many lists poll every 60 s; Suivi des encodages polls every 45 s.
- `ASSIGNED → IN_PROGRESS` at start time comes from the cron `app:missions:start-due`.
- Other time-driven commands in `backend\src\Command`: expiry of the 48 h priority, J-14 escalation, encoding reminders, free-post materialisation, scheduled absence communications.
- Many e-mails and pushes are asynchronous, so the test stack needs a Messenger worker.

**Eligibility labels** (`F/planning-v2/api/eligibilityReasons.ts`)
- "Compte inactif", "Non affiliée à ce site", "Absente", "Conflit d'horaire", "Déjà assignée", "Statut incompatible"
- "Refusée par le chirurgien pour cette mission", "Mission déjà commencée", "Bloqué par le chirurgien"
- Picker toggle: "Afficher les instrumentistes non affiliés" (`show-non-affiliated-toggle`)

**Default channels** (`S/DefaultNotificationPreferenceResolver.php`)
- In-app is on for every type.
- Push is on by default only for OPEN_MISSION_AVAILABLE, ENCODING_REMINDER(_D1), MISSION_HOURS_REMINDER, ROOM_SLOT_AVAILABLE and ROOM_TAKEOVER_MISSION_OFFER.
- E-mail is on for most types, but off for ROOM_SLOT_AVAILABLE.
- Some flows ignore preferences (mandatory e-mails).

## 1. Planning V2 (tabs other than Générer) and Planning publié

**Route and role:** `/app/m/planning/v2?tab=rooms|generate|alerts|settings` (default is Postes). MANAGER/ADMIN via `PlanningVoter::PLANNING_MANAGE`.
**Files:** `P/manager/planning/PlanningV2Page.tsx`, `F/planning-v2/{tabs,components,api}`.
**Tabs:** "Postes", "Générer planning", "Alertes", "Salles disponibles", "Paramètres". Header button: "Planning publié".

### 1a. Postes récurrents
Files: `tabs/SurgeonPostsTab.tsx`, `components/PostFormDialog.tsx`, `PostCard.tsx`

- **Sections:** accordions "Chirurgiens" and "Postes libres".
- **Layout buttons** (by `title`): "Cartes par chir…" (truncated in my extract), "Liste compacte", "Vue détaillée".
- **Add buttons:** "Ajouter un poste", "Ajouter un poste pour {prénom}", "Créer le premier poste".
- **Dialog** "Ajouter un poste" / "Modifier le poste":
  - "Chirurgien", "Site"
  - Activité: "Bloc" / "Consultation"
  - Période: "Matin" / "Après-midi" / "Journée"
  - "Récurrence", "Jours", "Date de début", end date ("Sans fin"), "Instrumentiste"
  - Weekday chips: "Lun" to "Ven"
- **Save buttons:** "Enregistrer le poste" (create), "Enregistrer" (edit). The form previews "Prochaines occurrences".
- **Recurrence options, exactly three:**
  - "Toutes les semaines"
  - "Une semaine sur deux": requires "Date de référence de la rotation"
  - "Certains jours du mois": "1er", "2e", "3e", "4e", "5e"
- **ISO parity:** even/odd weeks are no longer offered and the backend refuses them (D-197). Alternation is continuous across year ends.
- **Card menu:** "Modifier", "Exceptions", "Désactiver" / "Réactiver", plus "Prolonger" when a post ends soon. Chips: "À assigner", "Désactivé", "Bloqué — instrumentiste incompatible" (`post-{id}-blocked`).
- **Toasts:** "Poste créé", "Poste mis à jour", "Poste désactivé", "Poste réactivé".
- **Refusals** (`S/SurgeonSchedulePostService.php`, `S/RecurrenceRuleBuilder.php`):
  - "Aucune configuration active pour la période %s sur ce site."
  - "L'instrumentiste n'est pas affilié au site sélectionné."
  - "L'instrumentiste sélectionné est inactif."
  - "Cet instrumentiste est incompatible avec ce chirurgien : il ne peut pas lui être associé."
  - "La date de référence de la rotation (…) doit être un jour où le poste est prévu (…)."

### 1b. Exceptions of an occurrence
File: `components/ExceptionsSheet.tsx`

- Flow: "Ajouter une exception" → type, "Date de l'occurrence", then "Ajouter".
- **Types:** "Annulé", "Déplacé" ("Nouvelle date", "Début", "Fin"), "Horaire modifié" ("Début", "Fin" required), "Instrumentiste remplacée" ("Nouvelle instrumentiste").
- **Toasts:** "Exception ajoutée", "Exception supprimée".
- **Refusal on a duplicate:** "Une exception existe déjà pour cette occurrence (poste + date) — utilisez PATCH pour la modifier."

### 1c. Postes libres (D-194)
Files: `components/FreePostFormDialog.tsx`, `FreePostDetail.tsx`, `S/FreeSchedulePostService.php`

- **Dialog** "Ajouter un poste libre" / "Modifier le poste libre":
  - "Site" (immutable on edit), "Titre du poste" (max 120)
  - Période, "Heure de début", "Heure de fin"
  - same three recurrences, days Lun to Dim
  - "Date de début", "Date de fin"
- **Buttons:** "Créer le poste libre", "Enregistrer".
- **Test ids:** `free-post-item-{id}`, `free-post-occurrence-{YYYY-MM-DD}`, `free-post-impact`, `free-post-reserved-kept`.
- **Per date:** "Horaires", "Retirer" (dialog "Retirer cette date ?" → "Retirer la date"), "Remettre à disposition".
- **Post toggle dialogs:** "Désactiver ce poste libre ?", "Réactiver ce poste libre ?".
- **Toasts:** "Poste libre créé · N date(s) proposée(s) dans les salles disponibles", "Poste libre mis à jour…", "Date retirée", "Date remise à disposition", "Horaires de la date modifiés".
- **Rules:**
  - Rolling 13-week horizon.
  - Several free posts may coexist at the same site and time (one per room).
  - No mission exists before a reservation.
  - Reserved dates are never altered by an edit.
- **409 codes:** `FREE_POST_INVALID_TRANSITION`, `FREE_POST_OCCURRENCE_RESERVED`, `FREE_POST_OCCURRENCE_PAST`.
- **Messages:**
  - "Cette date est réservée par un chirurgien : elle ne peut pas être retirée. Son annulation suit la procédure validée par un manager."
  - "Cette date est passée : elle ne se modifie plus."
- **Notifications:** none when a free post or date is published.

### 1d. Alertes
Files: `tabs/PlanningAlertsTab.tsx`, `components/AlertCard.tsx`, `ReassignDialog.tsx`

- **Filters:** "Toutes", "À traiter", "Prioritaires".
- **Types:** "Absence chirurgien", "Absence instrumentiste", "Conflit chirurgien", "Conflit instrumentiste", "Réassignation nécessaire", "Mission annulée", "Instrumentiste inactif", "Incompatibilité chirurgien–instrumentiste", "Affiliation au site retirée", "Affiliation du chirurgien retirée".
- **Actions and toasts:**
  - "Réassigner" → "Mission réassignée"
  - "Ouvrir comme mission" → "Mission ouverte au pool"
  - "Résoudre" → "Alerte résolue"
  - "Ignorer" → "Alerte ignorée"
  - acknowledge → "Alerte acquittée"
- **Reassign dialog:** "Réassigner une instrumentiste", views "Liste classée" / "Comparer", `reassign-section-*`, `reassign-candidate-{id}`, `reassign-candidate-compare-{id}`, "Confirmer la réassignation".
- **Refusals** (`S/PlanningAlertActionService.php`):
  - "Cette action nécessite une alerte active (OPEN/ACKNOWLEDGED) — statut actuel : %s."
  - "L'instrumentiste est absent durant cette mission."
  - "L'instrumentiste a déjà une mission en conflit sur ce créneau."
- **Notification:** PLANNING_ALERT to active managers and admins.

### 1e. Paramètres
Files: `tabs/PlanningSettingsTab.tsx`, `ShiftPeriodSettings.tsx`, `SiteGroupSettings.tsx`, `AbsenceCommunication*.tsx`

- **"Périodes"** ("Périodes horaires par site"): "Ajouter", dialog "Nouvelle période horaire" / "Modifier la période", "Désactiver".
  - Toasts: "Période créée", "Période mise à jour", "Période désactivée".
  - Refusals: "L'heure de début doit être avant l'heure de fin.", "Une configuration active existe déjà pour la période %s sur ce site."
- **"Groupes de sites":** "Nouveau groupe de sites" ("Nom du groupe", "Créer"), "Renommer", "Supprimer le groupe", "Ajouter un site".
  - Toasts: "Groupe créé", "Groupe renommé", "Groupe supprimé", "Site ajouté", "Site retiré".
- **"Communication des absences":**
  - "Configuration", per site: "Libération de salle", "Prévenir automatiquement la gestion du bloc", "Envoyer X jours avant le début du congé" (0 to 365). Toast "Réglage enregistré". Refused if the site has no valid block address.
  - "Journal": filters, "Actualiser", "Traiter les absences existantes" (wizard: "Absences créées à partir du", preview, execute).
- **"Notifications":** purely decorative. The switches do nothing and "Push mobile" is marked "Bientôt".

### 1f. Planning publié (living schedule)
Route `/app/m/planning/living`; `P/manager/planning/PlanningSchedulePage.tsx`

- **Load:** "Du", "Au", site, "Version (optionnel)", then "Charger le planning".
- **Status filter:** "Tous", "Ouverts", "Assignés", "Annulés".
- **Draft notice:** `schedule-draft-notice`, link "Voir les brouillons dans Missions".
- **Row controls:**
  - instrumentist select, options `schedule-instrumentist-option-{id}`, toast "Instrumentiste affecté"
  - "Remettre au pool" (ASSIGNED only), dialog "Remettre au pool ?", toast "Mission remise au pool"
  - `cancel-mission-{id}`, tooltip "Annulation impossible : …"
  - "Changer d'instrumentiste"
- **Batch reassignment:** `schedule-select-{id}` → `schedule-selection-bar` → `schedule-batch-reassign` ("Réaffecter la sélection").
- **Mission history drawer:** "Historique de la mission".

### 1g. Versions and modification mode
- The UI lives inside `GeneratePlanningTab`, which you own. The endpoints are in `C/PlanningVersionController.php`: apply-modifications, cancel-all, verify-conflicts, resend/{userId}, coverage-summary, history.
- The version history has **no screen** (backlog BL-025).
- A stale version is refused with: "This planning version is %s, not the active one — reload the page…". A non-editable mission in a batch fails the whole batch: "… Rien n'a été enregistré."
- **Notifications:**
  - Deploy sends PLANNING_DEPLOYED_* to instrumentists and surgeons (personal PDF) and to the deploying manager (global PDF).
  - Modification sends one PLANNING_CHANGE_SUMMARY per affected person, with PDF.
  - Manual resend ignores preferences.

## 2. Absences

### Manager
Route `/app/m/planning/absences`; `P/manager/planning/AbsencesPage.tsx`, `C/AbsenceController.php`

- **Buttons:** "Demander les congés", "Confirmer les congés encodés", "Nouvelle absence".
- **Filters:** "Rechercher (nom, email, rôle)…", chips "Tous (n)", "Instrumentistes (n)", "Chirurgiens (n)", "Afficher l'historique".
- **Create dialog:** "Personne", "Période" ("Du", "Au") or "Jours isolés" ("Ajouter une date", "Ajouter"), "Motif (optionnel)", "Enregistrer".
- **Toasts:** "Absence enregistrée", "N absences enregistrées", "Absence supprimée", "Veuillez sélectionner une personne".
- **No edit button on this screen.** The PATCH endpoint exists, but only "Supprimer" is shown.
- **Delete:** "Confirmer la suppression". If the block was already informed, a second choice "Oui, prévenir le bloc et supprimer" appears.
- **Reminder dialog** (`F/planning-manager/components/AbsenceReminderDialog.tsx`): person selection, "Message personnalisé", "Envoyer". Toasts "N email(s) individuel(s) en cours d'envoi", "Non envoyé à : …". "Missing" means no absence recorded for the next 3 months. These e-mails ignore preferences.

### Self-service
Routes `/app/i/absences` and `/app/s/absences`; `F/self-absences`, `C/SelfAbsenceController.php`, `V/AbsenceVoter.php`

- **List:** "À venir" / "Passées", "Ajouter une absence", icons with aria-label "Modifier" / "Supprimer".
- **Form** "Nouvelle absence" / "Modifier l'absence": "Jour unique" ("Date") or "Période" ("Du", "Au"), "Motif (optionnel)", suggestion chips ("Congé", "Congrès / formation", "Garde / récupération", "Indisponibilité", "Autre"), "Créer l'absence" / "Enregistrer".
- **Impact preview:** informative only, never blocking.
- **Validation:** "La date de fin doit être postérieure ou égale à la date de début."
- **Toasts:** "Absence enregistrée" (with an impacted-mission count when relevant), "Absence modifiée", "Absence supprimée".
- **Ownership:** only the owner may edit, and only while the end date is today or later. Any `userId` in the payload is ignored.
- **Granularity is whole days only.** There is no half-day absence. "Partial" means removing one day from a period (`/remove-day`), offered when claiming an offer (section 4).

### Effects on missions
D-062, D-104; `S/AbsenceMissionReactionService.php`, `S/AbsenceMissionProtectionPolicy.php`

- **Instrumentist absent:** ASSIGNED becomes OPEN.
- **Surgeon absent:** OPEN or ASSIGNED becomes CANCELLED, and the room is released.
- **Never auto-changed:** DRAFT missions, missions already started (`MISSION_STARTED`), missions with encoded activity (`ACTIVITY_ENCODED`).
- **Deleting or shortening an absence** restores the mission, unless a manager acted on it in between.

**Notifications**
- Affected people: ABSENCE_INSTRUMENTIST_RELEASED, ABSENCE_MISSION_CANCELLED, ABSENCE_INSTRUMENTIST_REASSIGNED, ABSENCE_OCCURRENCE_*, MISSION_RESTORED.
- Managers: ABSENCE_SELF_DECLARED, ABSENCE_IMPACT_SUMMARY.
- Colleagues at the site: ROOM_SLOT_AVAILABLE, if enabled for the site.
- External block-management address: creation, modification and cancellation e-mails, if configured.
- There is **no "absence enregistrée" confirmation** to the person.

## 3. Available rooms

**Files:** `P/surgeon/SurgeonAvailableRoomsPage.tsx`, `F/mobile-planning/ReleasedRoomCard.tsx`, `F/planning-v2/tabs/AvailableRoomsTab.tsx`, `components/RoomCancellationDialogs.tsx`, `F/room-takeover`, `S/ReleasedRoomSlotTakeoverService.php`, `S/FreePostReservationService.php`, `S/RoomTakeoverPriorityService.php`, `V/ReleasedRoomSlotVoter.php`

### Surgeon: `/app/s/planning/salles-disponibles` (from Planning → "Salles disponibles")
- **Filters:** "Aujourd'hui", "Cette semaine", "30 prochains jours", "À venir"; "Établissement"; period. Paging through `available-rooms-more`.
- **Card:** `available-room-row-{slotId}`; own rooms: `released-room-mine-{id}`.

**Absence release (D-124)**
- "Reprendre cette salle" → "Reprendre cette salle ?" → "Reprendre la salle". Toast "Salle reprise — la mission instrumentiste est créée."
- The surgeon can release it alone: "Libérer la salle". Toast "Salle libérée — elle est de nouveau disponible pour vos confrères."

**Free post (D-194), firm commitment**
- "Réserver cette salle" → "Réserver cette salle ?" with `firm-reservation-warning` → "Confirmer la réservation".
- Warning: "La réservation de cette salle constitue un engagement ferme. Toute annulation ultérieure devra être soumise à l'approbation d'un manager."
- Toast "Salle réservée — la mission instrumentiste est créée."
- Cancellation: "Demander l'annulation", "Motif" (required), "Envoyer la demande". State: `released-room-cancellation-pending-{id}` / `released-room-cancellation-refused-{id}`.

**Rules**
- Only surgeons affiliated to the site, never the absent surgeon, never a past date.
- First come, first served under a lock.
- Same-site double room is allowed; a conflict at another site is refused.

**Refusals**
- 409 `ROOM_SLOT_ALREADY_TAKEN`: "Cette salle vient d'être reprise par Dr X." (or "réservée par", for a free post)
- `ROOM_SLOT_UNAVAILABLE`: "Cette salle n'est plus disponible."
- "Vous êtes absent ce jour-là."
- "Vous avez déjà une mission à %s sur ce créneau."
- "Une demande d'annulation est déjà en attente de décision pour cette salle."
- "La mission de cette salle a déjà commencé : elle ne peut plus être libérée."

### Manager: Planning tab "Salles disponibles"
- **Filters:** site, surgeon, "Origine" ("Libérées par absence", "Postes libres"), "Du", "Au".
- **Row actions:** `room-history-{id}`, `cancel-reservation-{id}`, `lift-priority-{id}`.
- **Pending requests:** `room-cancellation-requests`, `room-cancellation-request-{id}`, "Accepter" / "Refuser".
  - Accept: "Remettre la salle à disposition des chirurgiens" or "Retirer cette date (…)", then "Accepter et annuler".
  - Refuse: "Refuser la demande", optional comment visible to the surgeon.
- **Direct cancellation:** "Annuler la réservation", "Motif" required.

### 48 h priority (D-177), absence takeovers only
- The usual instrumentist gets an exclusive 48 h offer. Refusal or expiry sends the same mission to the pool.
- If she is absent, ineligible or unknown, the mission goes straight to the pool.
- The manager lifts it with "Lever la priorité", `lift-priority-justification`, "Lever et ouvrir le pool".
- Free-post reservations skip the priority and go directly to the pool.

**Notifications**
- ROOM_TAKEOVER_MISSION_OFFER → usual instrumentist
- OPEN_MISSION_AVAILABLE → eligible instrumentists
- ROOM_CANCELLATION_REQUESTED → managers
- ROOM_CANCELLATION_DECIDED → surgeon

## 4. Missions

### List: `/app/m/missions`, `/to-validate`, `/requests`
`P/manager/MissionsListPage.tsx`, `F/missions/components/MissionsFiltersBar.tsx`

- **Tabs:** "Toutes", "À approuver", "Demandes chirurgien". Button "Nouvelle mission".
- **Filters:**
  - search "Chirurgien, instrumentiste, site, #id…"
  - "Par jour" / "Tableau"
  - period "À venir", "Aujourd'hui", "7 prochains jours", "Passées", "Toutes les dates"
  - "Statut", "Type", "Site"
  - `filter-without-instrumentist`, `filter-show-cancelled`, "Réinitialiser"
- **Test ids:** `mission-row`, `missions-total`, `mission-status` (with `data-status-key`), `mission-lock`.

### Create: `/app/m/missions/new`
`P/manager/MissionCreatePage.tsx`, `MissionCreateWizard.tsx`

- **Steps:** "Contexte" (Site, Chirurgien, Type), "Horaire" (Précision, Début, Fin), "Confirmation".
- **Buttons:** "Continuer", "Retour", "Créer en brouillon", "Créer et diffuser".
- **Validation:** "La fin doit être strictement après le début.", "La mission doit commencer et finir le même jour."
- **Dispatch modes** (D-125): "Proposer au pool", "Demander à un instrumentiste", "Attribuer directement".
- **Toasts:** "Mission enregistrée en brouillon.", "Mission créée et attribuée.", "Mission créée — demande envoyée à l'instrumentiste."
- The publish dialog uses the same modes, with buttons "Proposer au pool", "Envoyer la demande", "Attribuer".
- API refusal: "A request is already pending for this mission — …".

### Drawer
`F/missions/drawer`, `F/missions/hooks/useMissionManagerActions.tsx`

- **Containers:** `mission-drawer`, `drawer-hours`, `drawer-encoding`, `drawer-finance`, `drawer-room-priority`, `drawer-lift-priority`.
- **Actions, driven by `allowedActions`:**
  - Mission: "Modifier" (DRAFT only), "Changer", "Annuler la mission", "Approuver", "Rejeter"
  - Encoding: "Valider l'encodage", "Rejeter l'encodage", "Rouvrir l'encodage", "Terminer et valider", "Corriger les heures" (`manager-edit-hours`), "Corriger l'encodage"
  - No instrumentist: "Déclarer l'activité réalisée sans instrumentiste", "Annuler la déclaration"
  - Finance: `drawer-calculate`, `drawer-approve-calculation`, `drawer-lock-calculation`, `drawer-recalculate`, `drawer-instrumentist-supplement`, `drawer-approve-supplement`

### Reassignment (D-181)
`F/missions/reassignment`, `S/MissionReassignmentPolicy.php`

- **Dialog** "Changer d'instrumentiste": `mode-direct` ("Remplacer pour toute la mission"), `mode-relay` ("Relais en cours de mission") with `relay-time`, `candidate-{id}`, `reassign-comment`, `confirm-reassignment`, `change-instrumentist-done`.
- **Batch:** `batch-row-{id}`, `batch-select-{id}`, `batch-to-recap`, `batch-confirm`, `batch-result-{id}`.
- **Allowed** in ASSIGNED, IN_PROGRESS and ENCODING_IN_PROGRESS. Once the mission has started or carries an encoding, only relay mode is possible, and it creates a second mission.
- **Codes:** `REASSIGNMENT_ENCODING_SUBMITTED`, `_ENCODING_VALIDATED`, `_MISSION_CLOSED`, `_SHARED_PRESENCE`, `_RELAY_TIME_INVALID`, `_ASSIGNMENT_CHANGED`, `_NO_CHANGE`.
- **Notifications:** old and new instrumentists plus the surgeon. A batch sends one summary e-mail per person.

### Cancellation and replacement (D-182, D-190)
`F/missions/cancellation/CancelMissionDialog.tsx`, `S/MissionCancellationPolicy.php`

- **Reasons:** `reason-program-cancelled` or `reason-replaced` (then `replacement-{id}`, optional `approve-replacement`).
- **Other fields:** `cancel-message`, `cancel-comment`, `confirm-cancel-mission`, `cancel-mission-done`.
- **Submitted or validated encoding:** requires ticking `confirm-correction` first; it is sent back or reopened, then cancelled.
- **Never cancellable:** billed (LOCKED calculation), CLOSED, shared presence, or carrying the content of a multi-room prestation. A DECLARED mission must be rejected instead.
- **A replacement** must be the same day, site and surgeon, with overlapping hours.
- **Notification:** PLANNING_MISSION_CANCELLED to surgeon and instrumentist, **only if the mission has not ended yet**. A finished mission sends nothing.

### Instrumentist offers: `/app/i/offers`
`P/instrumentist/OffersPage.tsx`

- **Filters:** "Toutes", "Bloc opératoire", "Consultation".
- **Buttons:** "Prendre la mission", "Accepter la mission" (personal request), "Refuser". `offer-priority-deadline` shows the 48 h limit.
- **Toasts:** "Mission attribuée.…", "Demande refusée. Le manager est prévenu.", "Priorité refusée. La mission est proposée aux autres instrumentistes."
- **Absent that day:** dialog "Impossible de prendre cette mission". For a longer absence it offers to remove only that day.
- **Claim rules:** OPEN, no instrumentist, affiliated, no conflict, not refused or blocked, not started.
- **Known defects:** the loser of a concurrent claim sees "Accès refusé" (BL-134); a conflict at another site shows a raw 409 message (BL-135); conflicting offers stay listed (BL-136).

### Declare: `/app/i/missions/declare`
`P/instrumentist/DeclareMissionPage.tsx`

- **Fields:** "Site *", "Chirurgien *", "Type", "Date", "Début", "Fin", "Se termine le lendemain", comment. Button "Déclarer la mission".
- **Toast:** "Mission déclarée. En cours de validation."
- **Manager:** approve leads to ASSIGNED per D-013; reject is final and deletes the encoding. `declaration-review-notice` lists eligibility problems but does not block.
- **Notifications:** MISSION_DECLARED → managers; MISSION_DECLARED_APPROVED / _REJECTED → instrumentist.

### Surgeon refusal of an assignment (D-151)
`F/missions/components/SurgeonAssignmentCard.tsx`, on `/app/s/missions/:id`

- `surgeon-assignment-card`: "Refuser cet instrumentiste" → "Refuser pour cette mission" or "Refuser et bloquer pour mes futures missions". Alternative: "Demander l'intervention du manager".
- **Window:** 24 h after acceptance at most, and never within 12 h of the start. Only voluntary acceptances can be refused.
- **Codes:** `REFUSAL_WINDOW_EXPIRED`, `REFUSAL_REQUIRES_MANAGER`, `ASSIGNMENT_NOT_REFUSABLE`.
- **Notifications:** managers get ASSIGNMENT_REFUSED_BY_SURGEON or ASSIGNMENT_REVIEW_REQUESTED. The instrumentist gets a neutral message without mention of the refusal.

### Surgeon mission requests
- **Surgeon:** `/app/s/mission-requests/new` ("Demander une mission") and `/app/s/requests` ("Nouvelle demande"; statuses "En attente", "Acceptée", "Refusée"). If a released room matches: `request-room-match-{id}`, "Reprendre la salle →".
- **Manager:** `/app/m/missions/requests`, `F/manager-mission-requests/SurgeonMissionRequestsPanel.tsx`. Tabs "En attente", "Acceptées", "Refusées", "Historique".
  - Accept: "Accepter et créer", or "Accepter comme reprise" on an exact room match.
  - Ambiguous match: choose the room, or "Aucune de ces salles" plus a reason.
  - Refuse: "Motif du refus *".
- **Refusals:**
  - "Le chirurgien a déjà une autre mission active sur cette période."
  - "Cette demande correspond exactement à une salle libérée : elle ne peut être acceptée que comme reprise de cette salle."
- **Notifications:** _CREATED → managers; _ACCEPTED / _REJECTED → surgeon.

**Other lifecycle notifications**
- Claim: SURGEON_POST_COVERED → surgeon
- Release: PLANNING_MISSION_RELEASED → instrumentist, SURGEON_POST_UNCOVERED → surgeon
- Published open mission: SURGEON_MISSION_OPEN_PUBLISHED → surgeon
- Still uncovered at J-14: MISSION_UNCOVERED_ESCALATION → surgeon

## 5. Encoding, hours, catalogue, billing, statistics

### Instrumentist encoding: `/app/i/missions/:id/encoding`
`P/instrumentist/MissionEncodingPage.tsx`, `F/encoding/components`

- **Interventions:** "Ajouter une intervention" → firm (recent firms, "Toutes les firmes", "Aucune firme", "Ma firme n'est pas dans la liste") → type (or "Intervention absente du catalogue") → "Ajouter" or "Envoyer la demande". Some types require answering `representative-question`: "Délégué présent", "Aucun délégué".
- **Material:** "Ajouter du matériel" (3 steps: Marque, Matériel, Détails) → "Ajouter à l'intervention". Missing item: "Je ne trouve pas le matériel" → "Envoyer la demande".
- **Hours:** "Heures prestées" (`worked-hours-detail`). A start time alone is a valid draft.
- **Submit:** "Terminer l'encodage — x/y" → "Récapitulatif avant validation" → "Valider et clôturer la mission". `submit-incomplete` explains what is missing.
- **Toasts:** "Intervention ajoutée", "Intervention mise à jour", "Intervention supprimée", "Matériel ajouté", "Matériel supprimé", "Demande envoyée au manager."
- **Rules:** no encoding before the real start; still editable while SUBMITTED; actual start and end are mandatory to submit; without material, a description is required.
- **Messages:**
  - "Il reste une petite étape avant de terminer : pensez à renseigner vos heures prestées (début et fin)."
  - "Certaines interventions sont incomplètes : complétez-les avant de terminer l'encodage."
- **Concurrent edits** are protected by a version check, with a reload message.

**Multi-room prestation (D-156):** `prestation-panel`, one set of hours for all rooms, "Soumettre la prestation". Saving hours on a single mission is refused: "Cette mission fait partie d'une prestation multi-salles : …". Validation, rejection and reopening apply to the whole prestation. The manager can detach a mission or correct common hours (`correct-common-hours`).

### Surgeon encoding view: `/app/s/missions/:id/encoding`
`F/surgeon-encoding/SurgeonEncodingPage.tsx`

- `surgeon-encoding-state` banner. In some states the surgeon can also edit interventions and material (`surgeon-encoding-editable`), never the hours.
- If nobody covered the mission: `declare-without-instrumentist` → `confirm-declare-without-instrumentist`, then encode and "Soumettre l'encodage".
- "Signaler un problème" → type, "Description", "Envoyer le signalement". One open report per mission.

### Suivi des encodages: `/app/m/billing/encodings`
`P/manager/billing/EncodingTrackingPage.tsx`, `F/encoding-tracking/components`

- **Views:** "Toutes les missions", "Par instrumentiste" and a to-treat view. Period buttons "Aujourd'hui", "Hier", "Ce mois"; filters; `show-cancelled-toggle`.
- **Drawer** `mission-tracking-drawer`:
  - "Valider l'encodage", "Renvoyer en correction" / "Rouvrir l'encodage" ("Motif de la correction")
  - `drawer-complete-and-validate`; with an unsubmitted instrumentist encoding, tick `complete-and-validate-takeover-confirm`, then `confirm-complete-and-validate`
  - `drawer-edit-hours`, `drawer-edit-encoding`
  - "Relancer" (10-minute cooldown), "Rappeler les heures"
- **Financial anomalies:** `financial-anomalies`, `financial-anomaly`, "Relancer le calcul".

**Encoding notifications**
- Automatic reminders J+1, J+2, J+4 to the instrumentist, sent from 09:00 Brussels. J+4 also alerts managers.
- ENCODING_SUBMITTED → surgeon
- ENCODING_CORRECTION_REQUESTED, ENCODING_TAKEN_OVER, ENCODING_UPDATED_BY_SURGEON, ENCODING_ANOMALY_INSTRUMENTIST → instrumentist
- ENCODING_ANOMALY_REPORTED → managers; ENCODING_ANOMALY_RESOLVED → surgeon

### Hours
- **Instrumentist** `/app/i/hours` ("Mes heures"): month navigation, site chips, "Heures encodées" / "Heures validées", indicative estimate.
- **Manager** `/app/m/billing/hours`: search, site, sort, row opens the detail drawer. "Exporter PDF", "Télécharger le décompte PDF".

### Catalogue
| Route | Main actions | Notable rules or toasts |
|---|---|---|
| `/app/m/firms` | create, edit, logo, delete | "Firme créée"; "Une firme avec ce nom existe déjà." |
| `/app/m/intervention-types` | "Ajouter un type", edit, merge, delete | near-duplicate dialog "Un type proche existe déjà"; "Types fusionnés" |
| `/app/m/catalogue` | create and edit material | "Matériel créé.", "Matériel mis à jour." |
| `/app/m/catalogue/prestations` | firm list, offerings, forfait, options, suggested material, tariffs, `category-without-firm`, `nav-regularisation` | tariffs are versioned: "Remplacer à partir d'une date"; undecided material blocks the calculation |
| `/app/m/catalogue/requests` | "En attente", "Résolues", "Ignorées"; "Résoudre", "Ignorer" | duplicate check, "Créer quand même" |

Requests notify managers on creation and the instrumentist when resolved or ignored.

### Firm invoices: `/app/m/billing/firm-invoices`
`P/manager/billing/FirmInvoicesPage.tsx`, `FirmInvoiceDetailPage.tsx`, `S/FirmInvoiceService.php`

- **Prerequisite chain:** mission VALIDATED → calculation → approved → invoice draft → generated → sent or issued → paid.
- **Tabs:** "Prestations", "À corriger", "Factures". Rows `row-{key}`.
- **Selection:** "Exporter PDF", "Exporter Excel", "Créer un brouillon {firme}", "Ajouter au brouillon…", "Déplacer vers…".
- **Draft:** add prestations (`candidate-{key}`), "Retirer", "Générer la facture", "Abandonner le brouillon".
- **Generated:** "Télécharger PDF", "Envoyer", "Émettre sans email", "Marquer comme payée". Payments, refunds, credit and debit notes sit in the shared finance panel; "Émettre la correction" is on the correction page.
- **Codes:** `DRAFT_EMPTY`, `FINANCIAL_LINE_STALE`, `FINANCIAL_LINE_IN_DRAFT`, `FINANCIAL_LINE_ALREADY_ASSIGNED`, `FINANCIAL_CALCULATION_NOT_APPROVED`, `FINANCIAL_CALCULATION_OBSOLETE`, `MISSION_NOT_VALIDATED`, `INVOICE_STATUS_TRANSITION_INVALID`.
- **Payments:** "Le paiement de … dépasse le solde restant de …".
- **E-mail:** the invoice PDF goes to the firm's billing address plus CC.

### Instrumentist statements: `/app/m/billing/statements`
- "Nouveau décompte" → instrumentist, month, currency → "Prévisualiser" → "Générer le décompte". Toast "Décompte généré depuis les calculs financiers".
- Detail: "Télécharger PDF", "Envoyer", "Marquer payé". Empty previews explain why (no validated missions, missing pricing, already invoiced…).
- Known open defect BL-130: the sending e-mail template uses a Twig filter that does not exist.

### Statistics: `/app/m/finance/statistics`
- **Tabs:** "Vue d'ensemble", "Séries temporelles", "Pipeline", "Par firme", "Par instrumentiste", "Par chirurgien", "Par intervention", "Top matériels", "Missions", "Calculs", "Documents".
- "Exporter en PDF". The "Au (exclusif)" end date is exclusive. Totals show revenue, expenses and net.

## 6. People, sites, administration

### Incompatibilities
`F/incompatibilities`, `S/SurgeonInstrumentistIncompatibilityService.php`

- **Surgeon** (profile): `blocked-instrumentists-card`, `blockable-option-{id}`, "Bloquer", `block-{id}`, "Débloquer". Manager-made blocks show "Géré par la coordination".
- **Manager** (both people drawers): `incompatibilities-{mode}`, `incompatibility-candidate-{id}`, "Ajouter l'incompatibilité", "Lever", `incompatibility-history-{id}`. Toast "Incompatibilité levée."
- **Effect:** the blocked person no longer sees offers and cannot be assigned. Missions already assigned are **not** removed; they are flagged "N mission(s) future(s) encore affectée(s) — à traiter" and raise an alert.

### Instrumentists and surgeons: `/app/m/instrumentists`, `/app/m/surgeons`
- **List:** "Rechercher", "Statut" (instrumentists), "Ouvrir". Chips "Actif" / "Suspendu", "Tarif configuré" / "Tarif manquant".
- **Create:** "Prénom", "Nom", "Email", "Téléphone", "Sites d'activité" (at least one). Toasts "Instrumentiste créé.", "Chirurgien créé." Sends the invitation e-mail.
- **Instrumentist drawer tabs:** "Informations", "Sites", "Tarifs", "Statut", "Compétences", "Planning". **Surgeon drawer:** "Informations", "Sites", "Planning".
- **E-mail change:** confirmation dialog; both the old and new addresses are notified. "Adresse email modifiée".
- **Removing an affiliation** ("Retirer cette affiliation ?") keeps existing engagements and raises alerts for future ones.

### Sites: `/app/m/hospitals`
- "Ajouter un établissement": name, address, time zone, photo, "Contacts du bloc opératoire" (main address and CC).
- Refusal: "Impossible de supprimer un établissement lié à des missions."

### Admin only
| Route | Content |
|---|---|
| `/app/admin/users` | "Créer un utilisateur" (Instrumentiste, Chirurgien, Manager), drawer: role change, suspend or reactivate, sites, resend invitation, MedVue |
| `/app/admin/sites` | read-only list |
| `/app/admin/invitations` | statuses "En attente", "Expiré", "Email non envoyé", "Activé" |
| `/app/admin/audit` | user events, filter by type and date |
| `/app/admin/outbound-notifications` | push, e-mail and in-app log with content preview; useful for asserting e-mails |

- **Refusals (in English):** "An admin cannot change their own role.", "Cannot remove the last site of a %s — …", "Account already activated — invitation cannot be resent."
- Invitations are valid for 48 h.

### Activity journal: `/app/m/journal`
"Aujourd'hui", "7 jours", "30 jours", "Tout"; categories "Missions", "Demandes chirurgien", "Planning", "Encodage", "Tarifs & facturation", "Catalogue"; entries `audit-entry`.

## 7. Notifications, account, dashboards, exports

### Notification centre
Routes `/app/{i,s,m}/notifications`; `F/notifications/NotificationCenter.tsx`

- "Toutes", unread and to-treat filters, "Tout marquer comme lu", "Afficher plus". Unread items have " (non lue)" in the aria-label.

### Profile
- **Instrumentist and surgeon** (`P/common/ProfilePage.tsx`): photo, preferences per category ("Dans l'app", "E-mail"), MedVue link, version line. Instrumentists also have skills and "Revoir" onboarding. Surgeons also have the available-rooms card (push and e-mail switches) and blocked instrumentists.
- **Manager** (`P/manager/ProfilePage.tsx`): photo, preferences, MedVue. Personal data is read-only.
- First login can show the onboarding modal and a photo prompt. Handle both in fixtures.

### Login, session, invitation
- **`/login`:** "E-mail", "Mot de passe", "Rester connecté sur cet appareil", "Se connecter".
- **Session length:** inactivity window of 30 days if ticked, otherwise 1 day and closed with the browser.
- **Errors:** "Email ou mot de passe incorrect.", "Trop de tentatives. Réessaie dans quelques instants.", "Votre session a expiré. Veuillez vous reconnecter."
- **A click handler** shows "Fonctionnalité bientôt disponible."; confirm which control uses it **[verify]**.
- **Logout:** "Se déconnecter".
- **`/complete-account`:** optional photo, name, phone, password twice, "Activer mon compte". Errors for invalid, expired and used links.
- **`/`:** landing page; a signed-in visitor is redirected (managers to `/app/m/missions`, not the dashboard).
- **`/app/forbidden`:** "Accès refusé". An account without a site sees "Accès limité".

### Home screens
- **Manager** `/app/m/dashboard`: clickable counters for missions, alerts, staff, billing pipeline and rankings.
- **Instrumentist** `/app/i/today`: today's mission, offers, "À encoder", "À venir", "Déclarer une mission non prévue".
- **Surgeon** `/app/s`: next mission, shortcut to a mission request, activity. `/app/s/planning`: "Toutes", "Couvertes", uncovered. `/app/s/activity`: "Mois" / "Année", ranking of the surgeon's own validated interventions.

### PDFs and exports
| Output | UI | Endpoint |
|---|---|---|
| Personal or global planning | e-mail attachment only | deploy, modification, resend |
| Firm invoice | "Télécharger PDF" | `GET /api/firm-invoices/{id}/pdf` |
| Statement | "Télécharger PDF" | `GET /api/instrumentist-statements/{id}/pdf` |
| Correction note | "Télécharger PDF" | same routes, with the correction id |
| Firm worklist (PDF, Excel) | "Exporter PDF", "Exporter Excel" | `POST /api/firm-billing/worklist/export` |
| Hours summary, individual | "Exporter PDF", "Télécharger le décompte PDF" | `/api/manager/instrumentist-hours/export`, `/api/manager/instrumentists/{id}/hours/export` |
| Statistics | "Exporter en PDF" | `GET /api/financial-statistics/export` |

**Likely defect, test early:** the invoice, statement and correction buttons are plain links (`target="_blank"` on the invoice page). `/api` requires a JWT, and I found no cookie or query-string token support, so these links probably return 401. The other exports I checked go through the authenticated client. I did not run it.

## 8. Public holidays and unsupported features

**Public holidays: not handled.** There is no code in the backend or frontend. The only mention is in D-197 (`docs\decisions.md`, line 18166), which says a holiday does not shift the alternation. A holiday must be handled with an exception, an absence or a cancellation.

**Not supported or without a screen**
- Password reset: does not exist.
- Google sign-in: backend route only, no button found.
- Ratings, service disputes (creation) and the `/api/exports/surgeon-activity` export: endpoints exist, but I found no UI that calls them. Existing disputes are displayed in the drawer.
- Half-day absences; editing an absence from the manager screen.
- Notifications for: a new free-post date, an absence confirmation to its author, cancelling a finished mission.
- Read receipts for push and e-mail.
- Changing the site of a mission or of a free post.
- Surgeon cancelling a firm reservation alone.
- Planning version history screen.
- D-194 preassignment: listed as later batches in the backlog (BL-074).

**Known open defects that can cause false failures** (`docs\BACKLOG.md`)
- BL-134, BL-135, BL-136: offers, see section 4.
- BL-137: a cancelled mission appears under "À couvrir" in the surgeon's planning.
- BL-126 to BL-129: wrong hours in some e-mails, PDFs and the journal.
- BL-130: statement e-mail.
- BL-041: raw 403 message on encoding.
- BL-021: double submission on double click in encoding.
- BL-002: pool notifications sent although a personal request reserves the mission.

**Not fully read:** the instrumentist statement wizard, parts of `P/manager/PrestationsPage.tsx`, the MedVue dialogs and `docs\api.md`. Confirm exact labels there before writing selectors.