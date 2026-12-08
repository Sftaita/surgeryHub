# Batch 01 — Sécurisation des affectations : affiliations, disponibilité globale, concurrence

> **Statut : arbitrages B01-1 à B01-5 validés (2026-12-07), complétés le 2026-12-08 (conflit
> horaire bloquant y compris en mode Modification, exceptions des activités réellement prestées,
> listes d'instrumentistes affiliés par défaut). Implémentation : PR #106, ADR D-196 (fait foi) —
> ni fusionnée ni déployée.** Ce document conserve l'audit de préparation.
>
> *Préparation :*
> Rédigé le 2026-12-07 sur `origin/main` @ `0e5f22f7` (production v2026.12.05-prod).
> Données de production lues **en lecture seule** (`SET SESSION TRANSACTION READ ONLY`, `SELECT`
> uniquement) le 2026-12-07. Aucune règle modifiée, aucune migration, aucun déploiement.
> Identifiants seulement dans ce document. Chantier indépendant, applicable aux missions
> existantes, préalable aux préaffectations (`docs/planning-v2-free-posts-spec.md`).
> Chemins relatifs à `backend/src/`.

---

## 1. Décision métier validée (2026-12-07)

- Le manager détermine explicitement les sites sur lesquels **chaque** instrumentiste est autorisé à
  travailler (`SiteMembership`). La règle vaut pour tous, **quel que soit le statut professionnel** :
  le statut freelance n'exempte jamais de l'affiliation.
- Un instrumentiste non affilié à un site ne peut pas, sur ce site :
  - être **nouvellement** affecté à une mission ;
  - prendre une mission ouverte ;
  - recevoir une proposition de mission ;
  - être préaffecté à un poste libre ;
  - accepter une préaffectation.
- L'affiliation est nécessaire mais **pas suffisante** : compte actif, absences, conflits horaires et
  autres engagements restent contrôlés, **globalement, tous sites confondus**.
- Toute distinction d'éligibilité fondée uniquement sur freelance/salarié disparaît.
- Transition : aucune suppression, aucune annulation automatique de mission existante.

---

## 2. Les quatre comportements incohérents actuels

### C1 — Parcours en libre-service : affiliation exigée, **sauf freelance**

| Où | Service / méthode | Rôle |
|---|---|---|
| `Service/MissionEligibilityService.php:77`, `:326-331` (`lacksSiteMembership`) | `evaluate()` | garde du claim (pool, offre nominative, priorité D-177) |
| `:168` | `evaluateForOffer()` | envoi d'une demande nominative (D-125) |
| `:475-510` | `findEligibleByMission()` | destinataires du pool (`OpenMissionPoolNotifier`, D-129) |
| `Security/Voter/MissionVoter.php:486-523` | `isEligibleInstrumentistForOpenMission()` | visibilité / droit de claim |
| `Service/MissionActionsService.php:155`, `:305-312` | `allowedActions` | bouton « Prendre » |
| `Service/MissionService.php:520-545`, `:746` | liste `eligibleToMe` / compteur d'offres | écran Offres |

Règle appliquée : `affilié OU employmentType = FREELANCER`.
Règle copiée **trois fois** hors du service d'éligibilité (voter, actions, liste).

### C2 — Affectations par le manager : **aucune** vérification d'affiliation, pour personne

| Où | Service / méthode | Parcours |
|---|---|---|
| `MissionEligibilityService.php:100-135` (`evaluateForReassignment`, D-101) | via `MissionPostDeployService::guardEligibility()` | `assign`, `reassign`, `relay`, `assignDirectly`, `createPostDeploy`, `updateSchedule`, `restoreAfterCancellation` ; `PlanningModificationService` ; garde `guardInstrumentist()` du générateur ; restauration après absence ; CAS B des absences |

Règle appliquée : actif + non absent + sans conflit. Un salarié non affilié peut donc être affecté
directement par un manager sur n'importe quel site. La docblock l'assume (« separate business/UX
decision, not decided by this lot »).

### C3 — Sélecteurs de candidats du manager : deux listes différentes

| Où | Méthode | Liste |
|---|---|---|
| `MissionEligibilityService.php:640-651` (INNER JOIN `u.siteMemberships`) | `evaluateAllCandidates()` → `GET /missions/{id}/eligible-instrumentists`, `/missions/dispatch-candidates`, sélecteur d'alerte | **affiliés seulement** : un freelance non affilié est invisible, alors qu'il peut prendre la mission lui-même (C1) |
| `:812-835`, `:899-902` | `evaluateRoster()` → éditeur V2, planning vivant | **tous** les actifs ; `NO_SITE_MEMBERSHIP` affiché mais **non bloquant** (D-102 : bloquant sous aucune politique), freelances jamais marqués |

### C4 — Gardes strictes, **sans** exemption freelance

| Où | Règle |
|---|---|
| `Service/PlanningAlertActionService.php:196-251` (`assertEligible`, moteur parallèle : rôle, affiliation, absence) | affiliation exigée pour tous, freelance compris — contraire à D-101 et à la docblock du même fichier (« duplication supprimée ») |
| `Service/SurgeonSchedulePostService.php:213-242` | binôme d'un poste : affiliation exigée, sans exemption |

### Conséquences opérationnelles (situation théorique)

- Un freelance non affilié reçoit les notifications du pool et peut prendre la mission (C1), mais le
  manager ne le voit pas dans son sélecteur (C3) et ne peut pas l'affecter depuis une alerte (C4).
  Il peut en revanche l'affecter directement depuis la fiche mission ou le planning vivant (C2).
- Un salarié non affilié ne peut rien prendre lui-même (C1), mais peut être affecté directement par
  un manager (C2), sauf depuis une alerte (C4).
- Le même manager obtient donc des réponses différentes selon l'écran.

---

## 3. Situation réelle en production (2026-12-07)

| Mesure | Résultat |
|---|---|
| Instrumentistes (rôle) | 14 (10 actifs, 4 inactifs) |
| `employment_type` renseigné | **0 / 14** (tous `NULL` → aucun n'est freelance pour le code) |
| Exemption freelance effectivement utilisée | **jamais** |
| Missions (toutes dates, tous statuts) dont l'instrumentiste n'est pas affilié au site | **0** |
| Affectations `mission_assignment` vers un non-affilié | **0** |
| Demandes nominatives actives vers un non-affilié | **0** |
| Binômes de poste non affiliés | **0** |
| Affiliations instrumentiste par site | Delta (1) : 12 ; Basilique (3) : **0** ; Edith Cavell (8) : **0** ; Braine-l'Alleud (12) : **0** |
| Affiliations chirurgien par site | Delta : 12 ; Basilique : 1 ; Cavell : **0** ; Braine : 1 |

**Conséquences** :

1. L'harmonisation **ne retire aucune autorisation réellement utilisée** et ne rend **aucune mission
   future** incompatible (0 mission concernée).
2. **Constat préexistant** : à la Basilique (3), aucun instrumentiste n'est affilié ; ses 9 missions
   (toutes OPEN, dont une future) n'ont jamais pu être prises en libre-service. Seule une affectation
   manager directe (C2) le permettrait aujourd'hui, et la nouvelle règle la bloquera aussi tant
   qu'aucune affiliation n'est créée.
3. **Prérequis de janvier 2027** : aucune affiliation n'existe pour Edith Cavell, ni chirurgien ni
   instrumentiste. Toute activité à Cavell, postes libres compris, suppose que les managers créent
   d'abord les affiliations.

---

## 4. Règle unique recommandée

```
peutTravaillerSur(instrumentiste, site) :=
    instrumentiste.actif
    ET instrumentiste a le rôle INSTRUMENTIST
    ET SiteMembership(instrumentiste, site) existe
```

- Implémentée **une seule fois** dans `MissionEligibilityService` (requête existante
  `lacksSiteMembership`, sans branche freelance) et lue par tous les parcours, y compris le voter,
  `MissionActionsService`, la liste des offres, `PlanningAlertActionService` (qui délègue) et la
  validation du binôme de poste.
- `NO_SITE_MEMBERSHIP` devient **bloquant sous toutes les politiques** (`STRICT_ASSIGNMENT`,
  `PLANNING_MODIFICATION`) et est ajouté à `evaluateForReassignment()` → amende D-101 et D-102.
- **« Nouvellement »** : l'affiliation est vérifiée quand une personne **devient** l'instrumentiste
  d'une mission (claim, affectation, réaffectation, relais, ajout, restauration, déploiement d'un
  brouillon, générateur). Une modification d'horaire d'une mission déjà affectée à la même personne
  ne revérifie pas l'affiliation (conflits et absences, si) ; une affectation existante non conforme
  est signalée (§5), jamais annulée.
- Sélecteurs : `evaluateAllCandidates()` liste **tous** les instrumentistes actifs (LEFT JOIN), les
  non-affiliés grisés avec le motif « Non affilié à ce site » (UX fantôme D-102), jamais
  sélectionnables. Même rendu dans `evaluateRoster()`.
- `User.employmentType` est **conservé** (donnée administrative : relevés, TVA, société) mais n'est
  plus lu par aucune règle d'éligibilité. Test d'architecture : aucune référence à
  `EmploymentType::FREELANCER` dans `MissionEligibilityService`, `MissionVoter`,
  `MissionActionsService`, `MissionService`.

---

## 5. Stratégie de transition (sans suppression ni annulation)

1. **Rapport préalable** (commande en lecture seule, `app:eligibility:affiliation-report`) : missions
   futures non annulées dont l'instrumentiste n'est pas affilié au site ; demandes nominatives
   actives ; binômes de poste ; préaffectations (plus tard). Résultat attendu aujourd'hui : 0 ligne.
2. **Prérequis manager** : créer les affiliations nécessaires (Cavell, Basilique…) **avant**
   l'activation. La liste des sites sans aucun instrumentiste affilié est remise au métier.
3. **Activation** : déploiement du code, règle unique effective. Aucune donnée modifiée.
4. **Écarts résiduels** (affectation existante non conforme, ou retrait ultérieur d'une
   affiliation) : alerte de planning non bloquante portée par la mission (`PlanningAlert`, nouveau
   type `INSTRUMENTIST_NOT_AFFILIATED`, actions « réaffecter » / « ouvrir au pool » / « affilier »).
   Jamais d'annulation automatique.
5. **Réaction au retrait d'une affiliation** (nouveau, aujourd'hui inexistant) :
   `InstrumentistServiceManager::deleteSiteMembership()` / `UserAdministrationService::removeSiteMembership()`
   listent les missions futures de la personne sur ce site, créent les alertes du point 4, puis
   (Batch 04) libèrent les préaffectations de ce site. Même logique pour la **suspension** d'un
   compte (missions futures → alertes ; préaffectations → libérées).
6. **Repli (D-187)** : l'ancien code ne lit que des données existantes ; la seule donnée nouvelle est
   le type d'alerte (VARCHAR) — prévoir l'enum-compat avant bascule, comme D-187.

---

## 6. Disponibilité globale

### 6.1 État actuel

- La requête de conflit de `MissionEligibilityService` (`:394-418`, et ses variantes en lot `:575`,
  `:686`, `:862`) filtre **par personne uniquement** → déjà globale (tous sites, toutes versions de
  planning, missions ad hoc comprises).
- Écarts :

| Copie | Écart |
|---|---|
| `PlanningConflictDetectionService` (`ACTIVE_STATUSES`, `:61-70`) | CLOSED n'est pas bloquant (il l'est dans l'éligibilité) |
| Preview du générateur (`loadExistingMissionsPool`, `hasConflictFast`, `:1103-1151`) | limitée aux **sites de la génération** ; CANCELLED compte comme conflit |
| `PlanningAlertActionService::assertEligible` | moteur parallèle (absence, affiliation) |
| `Prestation/MissionListAnnotator.php:95-120` | requête d'affichage propre |

### 6.2 Cible

- `InstrumentistCommitmentReader` : **source unique** des engagements bloquants d'une ou plusieurs
  personnes sur une fenêtre (missions ; plus tard préaffectations acceptées). Ensemble de statuts
  unique : **tous sauf CANCELLED et REJECTED** (l'ensemble actuel de l'éligibilité ; CLOSED ne
  concerne en pratique que le passé).
- Consommé par l'éligibilité, la détection de conflits, la preview (requête **sans filtre de site**
  sur les instrumentistes du périmètre : fin de l'écart §G du freeze), `assertEligible` (supprimé au
  profit du service) et l'annotateur.
- Test d'architecture : aucune autre requête de chevauchement horaire sur `mission.instrumentist`
  hors de la liste nominative des fichiers autorisés (patron D-150).

---

## 7. Parcours qui créent ou déplacent un engagement (inventaire exhaustif)

Source : `MissionInstrumentistWriteArchitectureTest` (liste figée des écrivains de
`Mission.instrumentist`), appels de `MissionAssignmentService::assign()/openForDeployedVersion()`,
et leurs appelants.

### 7.1 Missions publiées (affectation tracée D-150)

| # | Parcours | Point d'entrée | Appelants | Verrou actuel |
|---|---|---|---|---|
| P1 | Prise d'une mission (pool, demande nominative, priorité D-177) | `MissionPostDeployService::claim()` :691 | `MissionController` `POST /missions/{id}/claim` | mission (+refresh) ; éligibilité **avant** verrou |
| P2 | Affectation manager | `assign()` :818 | `MissionController` (assign-instrumentist), `PlanningModificationService`, `PlanningAlertActionService` (statuts publiés), `AbsenceImpactReconciliationService` (×2), `AbsenceMissionReactionService` (CAS B) | `inLockedChange` (mission) |
| P3 | Réaffectation | `reassign()` :927 | `MissionReassignmentService` (D-181), `PlanningModificationService` | mission |
| P4 | Relais en cours de mission | `relay()` :1050 | `MissionReassignmentService` (D-181) | mission |
| P5 | Attribution directe | `assignDirectly()` :1354 | `MissionDispatchService::dispatch(DIRECT)` (fiche mission, création, acceptation d'une demande chirurgien) | mission (+refresh) |
| P6 | Ajout après déploiement avec instrumentiste | `createPostDeploy()` :1276 | `PlanningModificationService` (sans instrumentiste : `ReleasedRoomSlotTakeoverService`) | aucun (mission neuve) |
| P7 | Restauration après absence | `restoreAfterCancellation()` :614 | `AbsenceImpactReconciliationService` (×3) | mission |
| P8 | Changement d'horaire d'une mission affectée | `updateSchedule()` :1168 | `PlanningModificationService`, édition D-165 | mission |
| P9 | Affectation depuis une alerte | `PlanningAlertActionService` :103 | `PlanningAlertController` | — |
| P10 | Déploiement d'une version | `PlanningDeploymentService::deploy()` → `openForDeployedVersion()` (en masse) | `PlanningV2GenerationController::deploy` | transaction ; revalidation des brouillons |
| P11 | Déclaration d'une mission imprévue / approbation | `MissionService::declareMission()` :139, `approveDeclared()` | `MissionController` | — |

### 7.2 Brouillons (bloquent déjà la disponibilité : DRAFT est un statut bloquant)

| # | Parcours | Écrivain |
|---|---|---|
| P12 | Création manuelle / affectation d'un brouillon | `MissionService::create()`, `assignInstrumentistDraft()` |
| P13 | Éditeur de version brouillon | `PlanningDraftService::update()` |
| P14 | Génération | `PlanningGeneratorServiceV2::generate()` (binôme, surcharges, libérés) |
| P15 | Branches brouillon des actions d'alerte | `PlanningAlertActionService` |

### 7.3 Propositions sans engagement (éligibilité à l'envoi, verrou à l'acceptation)

| # | Parcours | Note |
|---|---|---|
| P16 | Demande nominative | `MissionDispatchService::offerTo()` — l'engagement naît au claim (P1) |
| P17 | Priorité 48 h de reprise de salle | `RoomTakeoverPriorityService` — idem |
| P18 | Binôme d'un poste récurrent | intention ; l'engagement naît à la génération (P14) |

### 7.4 Futurs (postes libres)

| # | Parcours |
|---|---|
| P19 | Acceptation d'une préaffectation |
| P20 | Conversion d'une préaffectation en mission (réservation chirurgien) |

### 7.5 Verrou par instrumentiste

`InstrumentistScheduleLock::acquire(...ids)` : `SELECT id FROM user WHERE id IN (…) ORDER BY id FOR
UPDATE`, dans la transaction de l'appelant, **après** le verrou de la ligne métier (mission,
occurrence), puis relecture des engagements et de l'affiliation sous verrou.

- **Obligatoire** : P1–P15, P19, P20.
- P10 (déploiement) : verrou en lot des instrumentistes de la version, avant la revalidation.
- P11 : verrou et conflit vérifié (une déclaration décrit une activité réelle : conflit signalé au
  manager, pas bloquant — à confirmer).
- P16–P18 : pas de verrou (aucun engagement), éligibilité à l'envoi.
- Ordre global : ligne métier → instrumentistes par id croissant ; jamais l'inverse. Un délai
  d'attente dépassé répond 409 explicite.
- Ferme la course actuelle : deux affectations concurrentes de la même personne sur deux missions
  qui se chevauchent (chacune ne verrouille que sa mission ; la vérification de conflit est faite
  hors verrou).

---

## 8. Tests de non-régression

| # | Test | Niveau |
|---|---|---|
| S1 | Non affilié (salarié **et** freelance) refusé sur P1, P2, P3, P4, P5, P6, P7, P9, P13, P14, P16, P17 ; motif `NO_SITE_MEMBERSHIP` | fonctionnel (base réelle) |
| S2 | Freelance affilié = salarié affilié sur tous les parcours | fonctionnel |
| S3 | `updateSchedule` d'une mission déjà affectée : pas de revérification d'affiliation ; conflits et absences revérifiés | fonctionnel |
| S4 | Sélecteurs : non-affiliés listés grisés avec motif, jamais sélectionnables (`eligible-instrumentists`, `dispatch-candidates`, alerte, roster) | fonctionnel + Vitest |
| S5 | Pool : un non-affilié ne reçoit jamais `OPEN_MISSION_AVAILABLE` et ne voit pas la mission | fonctionnel |
| S6 | Retrait d'affiliation / suspension : alertes créées, aucune mission modifiée | fonctionnel |
| S7 | Conflit inter-sites et inter-versions détecté sur chaque parcours P1–P15 (mission à Delta vs mission ad hoc à Cavell, versions différentes) | fonctionnel |
| S8 | Preview : conflit avec une mission d'un site hors périmètre de génération → `CONFLICT` | fonctionnel |
| S9 | Deux connexions : affectations concurrentes de la même personne sur deux missions qui se chevauchent → une seule réussit (claim/claim, claim/assign, assign/reassign, déploiement/claim) | concurrence |
| S10 | Absence d'interblocage sous l'ordre de verrou (scénarios croisés) | concurrence |
| S11 | Test d'architecture : plus aucune lecture d'`EmploymentType` dans les règles d'éligibilité ; source unique des conflits | unitaire |
| S12 | Rapport d'affiliation : 0 écart sur copie de production ; empreintes missions/affectations identiques avant/après déploiement | copie de production |
| S13 | Budget de requêtes D-036 / `PlanningPreviewPerformanceTest` mis à jour explicitement | unitaire |

---

## 9. Points à valider pour ce lot

1. Règle « nouvellement affecté » (§4) : pas de revérification d'affiliation sur simple changement
   d'horaire. Oui / non.
2. Alerte `INSTRUMENTIST_NOT_AFFILIATED` non bloquante pour les écarts résiduels et les retraits
   d'affiliation (§5.4–5.5).
3. Déclaration d'une mission imprévue (P11) : conflit signalé, pas bloquant.
4. Ensemble unique des statuts bloquants : tous sauf CANCELLED et REJECTED (§6.2).
5. Liste des affiliations à créer avant activation (Cavell, Basilique, Braine) : décision managers.
