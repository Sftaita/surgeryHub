# D-194 — Postes libres récurrents : audit de reprise et plan (2026-12-23)

Audit en lecture seule, sans code, sans migration et sans écriture en production, demandé par l'utilisateur
le 2026-12-23. Constat de départ : depuis Planning → Configuration → Postes, on ne peut toujours pas créer de
poste libre sans chirurgien.

Sources relues :

- la PR #104 en entier : `docs/planning-v2-free-posts-spec.md`, `docs/planning-week-parity-iso.md`,
  `docs/instrumentist-assignment-safety-audit.md`, 6 commits du 2026-12-07 au 2026-12-10 ;
- `docs/decisions.md` D-195, D-196 et D-197 ;
- `docs/BACKLOG.md`, `docs/work-registry.json` et le code de `origin/main` `34b396dc` ;
- toutes les branches distantes et locales, et les 74 worktrees ;
- en production (`v2026.12.22-prod`), des comptages par site, sans aucun nom.

La conception n'est pas refaite : elle est actualisée par le §17 de la spécification.

## 1. Résumé

- **La conception est complète et reste valable** :
  - architecture B validée le 2026-12-07 : entité `FreeSchedulePost`, occurrences dans les Salles disponibles,
    réservation par le workflow existant, préaffectation hors `Mission` ;
  - modèle de données, machines d'états, workflows, API, UX, notifications, 25 familles de tests (§13), découpage en
    Batches 00 à 05.
- **Les Batches 00 et 01 sont en production**, sous une forme qui a évolué :
  - Batch 00 = D-195, puis **D-197**, qui remplace la parité ISO par une alternance continue depuis une date de
    référence ;
  - Batch 01 = **D-196**.
- Les briques transverses dont D-194 a besoin existent donc déjà : moteur de récurrence unique, lecteur
  d'engagements avec point d'extension pour les préaffectations, verrou par instrumentiste, affiliation obligatoire.
- **Les Batches 02 à 05, c'est-à-dire tout ce qui rend la fonctionnalité visible, n'ont aucune ligne de code**, sur
  aucune branche. Il n'y a rien à récupérer, à part la spécification.
- Pourquoi le chantier s'est arrêté et ne se voyait plus : §5.
- **Chemin le plus court vers un usage réel à Cavell** : Batch 02 (postes libres côté manager), puis Batch 03
  (réservation par un chirurgien, mission à pourvoir). La préaffectation (Batches 04-05) suit.
  - Avant le Batch 02, trois arbitrages sont à valider : D-7, D-9, D-15.
  - Avant le Batch 03, cinq : D-2, D-4, D-6b, D-10, D-14.
  - Deux prérequis de données à Cavell ne relèvent pas du code (§7).

## 2. Décisions déjà validées (et ce qu'elles deviennent)

| Réf. | Décision | État au 2026-12-23 |
|---|---|---|
| A-B | Architecture B : `FreeSchedulePost` dédiée, moteur de récurrence mutualisé, table et module Salles disponibles réutilisés | **valide** |
| A-H | Horizon glissant de 13 semaines (modalités : D-9) | valide, modalités ouvertes |
| D-0, B00-1, B00-2 | Parité ISO 8601 stricte, reclassement des anciens presets, ancres 2027 | **annulées par D-197** : alternance `ALTERNATING` depuis une `anchorDate`, ISO refusé à l'écriture |
| D-1 | Réservation immédiate par un chirurgien autorisé, sans validation manager | valide |
| R-1 | Une réservation effective par occurrence, une mission par réservation, aucune mission avant réservation | valide (garantit qu'un poste libre n'est jamais une mission ouverte) |
| P-1 | Préaffectation distincte d'une mission, acceptation sélective par date, bloquante une fois acceptée, jamais facturée | valide |
| C-1 | Conflits globaux, tous sites, toutes versions | valide, **implémenté par D-196** |
| D-6a | Aucune priorité au chirurgien historiquement titulaire | valide |
| D-8 | Affiliation obligatoire pour tous les instrumentistes | **implémentée par D-196** (déployée) |
| D-12 | Sécurisation des affectations en lot indépendant, verrou par instrumentiste | **implémentée par D-196** (déployée) |
| B01-1 à B01-5, B01-UX | Vérification complète à tout changement futur ; conflits futurs bloquants partout ; alertes de retrait d'affiliation ; statuts bloquants ; affiliations par les managers ; sélecteurs | **déployées** (D-196, `v2026.12.20-prod`) |
| D-156 (D-196 Révision 3) | Prestation multi-salles : exception encadrée, groupe confirmé par un manager | déployée ; à appliquer à la réservation de postes libres (spec §17.3) |
| BL-003 | Basilique : aucune instrumentiste affiliée, par décision de l'utilisateur | clos ; sans effet sur Cavell |

## 3. Décisions encore ouvertes

Les recommandations de la spécification (§15.2) restent celles par défaut. Elles sont à valider explicitement
avant le batch indiqué.

| Réf. | Sujet | Recommandation (spec) | Requis avant | Ajustement du 2026-12-23 |
|---|---|---|---|---|
| D-7 | Plusieurs salles simultanées sur un site | un poste libre par salle | 02 | réserver deux plages le même jour sur le même site suit l'exception D-156 encadrée (groupe confirmé), pas une dérogation libre |
| D-9 | Horizon, extension, acceptation permanente | matérialisation synchrone + commande quotidienne idempotente, extension mensuelle groupée, pas d'acceptation permanente | 02 (horizon), 04 (extension) | la commande quotidienne exige une ligne de crontab en production : activation séparée, sur accord |
| D-15 | Déplacer une date d'un poste libre | non : retirer la date et créer un poste ponctuel | 02 | — |
| D-2 | Annulation d'une réservation | chirurgien jusqu'à 72 h avant, puis le manager | 03 | — |
| D-4 | Réservation et cycle de publication | mission publiée si le mois est déployé, brouillon sinon, adoptée par la génération | **03 — décisive** | **à Cavell, aucune version de planning n'existe** : avec (a), une réservation resterait brouillon tant qu'aucun planning de Cavell n'est généré et déployé (R-7). À trancher : (a) avec génération du planning de Cavell, ou (b) publication immédiate (comme D-177) pour les sites sans planning |
| D-6b | Priorité 48 h D-177 | ne s'applique pas aux postes libres | 03 | — |
| D-10 | Chirurgiens qui voient les postes libres | les chirurgiens affiliés au site | 03 | **aucun chirurgien n'est affilié à Cavell** (§7) |
| D-14 | Ce que le chirurgien voit de la préaffectation | « instrumentiste pressenti : oui / non » | 03 | — |
| D-3 | Échéance de réponse, libération, désistement | min(7 j, J-8) ; libération à J-7 ; désistement jusqu'à J-14 | 04 | — |
| D-11 | Affectation issue d'une préaffectation : refusable par le chirurgien (D-151) | oui | 04 | — |
| **D-16** (nouvelle) | Motif `PREASSIGNMENT_CONFLICT` distinct | facultatif depuis D-196 : le blocage est déjà universel ; le motif ne sert plus qu'à l'affichage | 04 | spec §17.3 |
| D-5 | Temps de déplacement entre sites | aucun (point d'extension) | 05 | — |
| D-13 | Annonce des postes libres aux chirurgiens | réglage propre par site | 05 | sans annonce, le chirurgien voit le poste en consultant « Salles disponibles » |

## 4. État réel des travaux

| Élément | Implémenté | Fusionné | Déployé | Où |
|---|---|---|---|---|
| Conception (spec, préparations 00 / 01) | — | **non** (PR #104 ouverte depuis le 2026-12-07) | — | branche `docs/planning-v2-free-posts-spec` ; reprise dans la PR de ce rapport |
| Batch 00 (D-195) | oui | PR #105 `b075c029` | `v2026.12.08-prod` | `main` |
| Correctif D-197 (alternance continue, BL-123) | oui | PR #124 | `v2026.12.20-prod` | `main` |
| Batch 01 (D-196 Révisions 1 à 3, verrous) | oui | PR #106 `7b37b799`, PR #113 `900b88e1` | `v2026.12.20-prod` | `main` |
| Batch 02 (`FreeSchedulePost`, matérialisation, UI manager) | **non** | — | — | — |
| Batch 02b (conversion d'un poste nominatif en poste libre) | non | — | — | — |
| Batch 03 (réservation, création de mission) | non | — | — | — |
| Batch 04 (préaffectations) | non | — | — | — |
| Batch 05 (intégration, notifications, recette, activation) | non | — | — | — |

Vérification sur les branches distantes, les branches locales et les 74 worktrees : aucune ne contient
`FreeSchedulePost`, `free_schedule_post` ni `FreePostPreassignment`, en dehors d'un commentaire de
`RecurrenceExpander.php` sur `main`. Aucun code non fusionné à récupérer.

Briques réutilisables déjà sur `main` :

- `RecurrenceExpander` (prend une `RecurrenceRule`) ;
- `InstrumentistCommitmentReader` (statuts bloquants D-196, point d'extension `InstrumentistCommitmentSource`
  « future accepted pre-assignments ») ;
- `InstrumentistScheduleLock` ;
- `ReleasedRoomSlotTakeoverService` et `ReleasedRoomSlotVoter` (`TAKE_OVER` : chirurgien affilié au site) ;
- `ReleasedOperatingRoomSlotService` ;
- `TakeoverPublication` (D-177).

## 5. Pourquoi D-194 n'a pas été poursuivi, et pourquoi il ne se voyait plus

1. **Ordre voulu** : la spécification imposait d'abord les Batches 00 et 01 (échéance de janvier pour le 00). Le 01
   a demandé trois révisions et une recette, du 2026-12-08 au 2026-12-10. Son déploiement attendait un
   prérequis (affiliations de la Basilique), levé seulement le 2026-12-20 (BL-003).
2. **Arbitrages jamais demandés** : chaque batch suivant exigeait des décisions (D-2 à D-15) avant son
   lancement. Aucune n'a été soumise après la recette du Batch 01.
3. **Priorités imposées par la production** :
   - audit global et gel des chantiers du 2026-12-12 au 2026-12-14 ;
   - **incident P0 BL-123** : rotations de janvier inversées par la parité ISO de D-195, du 2026-12-17 au
     2026-12-20 ;
   - déploiement du 2026-12-20 ;
   - BL-131 et BL-132 les 2026-12-21 et 2026-12-22.
4. **Invisibilité dans le suivi** :
   - BL-074 est classé **P2** dans « Chantiers bloqués », avec « Bloqué par : spec non fusionnée, décisions
     D-2 à D-15, BL-060 déployé d'abord ». BL-060 est déployé depuis le 2026-12-20, mais la ligne n'a pas été
     revue. Sa prochaine action citait « l'ADR D-197 », numéro pris depuis par BL-123.
   - **Aucun élément du registre `docs/work-registry.json` ne porte D-194.** L'inventaire de release
     (`deploy.sh pending`), qui part du registre, ne l'affiche donc jamais. Il présente la PR #104 comme
     « **non suivie** » (rapport du 2026-12-22).
   - Corrigé par ce lot : élément `D-194` (P1) au registre, BL-074 remonté en P1 avec des opérations en attente
     explicites.

## 6. Compatibilité avec les décisions récentes et l'existant

| Sujet | Constat | Conséquence pour D-194 |
|---|---|---|
| D-196 — affiliation, disponibilité globale | en production ; `TAKE_OVER` exige un chirurgien affilié au site ; toute affectation exige une instrumentiste affiliée | préaffectation et affectation après réservation : instrumentistes affiliées seulement. Le chirurgien doit être affilié au site du poste |
| D-197 — alternance continue | `ALTERNATING` + `anchorDate` = « une semaine sur deux à partir de la date de référence » ; ISO refusé | le formulaire propose « Toutes les semaines » / « Une semaine sur deux à partir du … » ; même moteur que les postes nominatifs |
| Conflits horaires | bloquants sous toutes les politiques (D-196) ; contrôles chirurgien `findConflict` + D-119 | préaffectation acceptée = `InstrumentistCommitmentSource` (aucun nouveau chemin de contrôle) |
| Verrous transactionnels | ordre ligne métier → instrumentistes par id croissant (`InstrumentistScheduleLock`) ; verrou pessimiste + relecture de l'occurrence (D-124) | réservation, acceptation et conversion réutilisent cet ordre ; tests de concurrence sur deux connexions réelles (R-6, R-14) |
| Salles disponibles | une table et un service (absences D-124 / D-158–D-161, reprise D-177) | colonne `source` (`ABSENCE_RELEASE` / `FREE_POST`) ; la branche absences reste inchangée ; filtre `source` explicite partout (R-5) |
| Notifications | annonce des salles libérées liée au réglage des absences | Batch 03 : les notifications existantes de réservation suffisent. Annonce propre aux postes libres au Batch 05 (D-13) |
| PDF de planning | lit les missions seulement | un poste libre non réservé n'apparaît pas. Après réservation, sa mission apparaît comme les autres (selon D-4) |
| Statistiques (D-186) | activité = toute mission `status <> 'CANCELLED'` | **une mission de réservation `DRAFT` serait comptée** (R-9) : alignement à prévoir au Batch 03 |
| Facturation, heures | missions validées seulement | un poste libre non réservé ne génère **aucune** prestation. Seule la mission créée à la réservation suit le circuit normal |
| Préaffectation conditionnelle | modélisée hors `Mission` (P-1) ; aucun `MissionStatus` nouveau | jamais confondue avec une mission ouverte ; jamais facturée |
| Missions déjà publiées | D-194 ne modifie aucune mission existante (R-02) | la conversion d'un poste nominatif en poste libre (02b) ne touche que les dates futures, par aperçu puis application |
| Annulations et réservations | libération existante (`RELEASE`, D-124) ; annulation par la voie existante | D-2 fixe le délai ; une préaffectation convertie n'est pas restaurée automatiquement |
| Rollback (D-187) | `ReleasedOperatingRoomSlot::$postId` est un `int` non nullable aujourd'hui | une release de repli compatible est nécessaire avant la première écriture `FREE_POST` (spec §17.5) |
| Faux chirurgien | interdit (spec §4.2) | aucune donnée factice, aucun compte technique |

## 7. Le besoin concret : un poste libre à Cavell le mercredi matin

Comment l'exemple serait traité, une fois les Batches 02 et 03 livrés :

1. **Manager** : Planning → Configuration → Postes, accordéon « Postes libres » → « Ajouter un poste libre ».
   Il choisit le site Edith Cavell, la période Matin (horaires pré-remplis par la configuration du site), la récurrence
   « Une semaine sur deux à partir du 6 janvier 2027 » (ou « Toutes les semaines ») et une date de début. Aucun chirurgien.
   L'instrumentiste préaffectée, facultative, n'arrive qu'avec les Batches 04-05.
2. Les occurrences des 13 prochaines semaines sont créées dans « Salles disponibles », avec la source « Poste
   libre ». Ce ne sont **pas** des missions.
3. **Un chirurgien affilié à Cavell** voit ces dates dans « Salles disponibles » et réserve. Cela crée **une**
   mission à pourvoir (cas B), puis le pool existant prend le relais, avec la publication fixée par D-4.

**Prérequis de données relevés en production (lecture seule, 2026-12-23)** :

- Cavell : **0 chirurgien affilié**, 1 instrumentiste affiliée, 1 poste nominatif actif, **aucune version de planning**.
- Sans affiliation de chirurgiens à Cavell par un manager, personne ne pourra réserver.
- Sans planning de Cavell, D-4 (a) laisserait la mission en brouillon.

Ces deux points relèvent des managers et de D-4, pas du code.

## 8. Plan de reprise par batch

| Ordre | Batch | Périmètre | État réel | Décisions validées | Dépendances | Travaux restants | Tests nécessaires |
|---|---|---|---|---|---|---|---|
| — | 00 | Récurrences, moteur unique | **fait** (D-195, puis D-197) | D-197 | — | aucun | — |
| — | 01 | Sécurisation des affectations | **fait** (D-196) | D-8, D-12, B01-1 à B01-5 | — | aucun (verrous résiduels suivis par D-196) | — |
| **1** | 02 | `FreeSchedulePost` et sa gouvernance ; matérialisation sur 13 semaines dans `released_operating_room_slot` | spec seulement | A-B, A-H, R-1, D-6a | D-197, D-196 ; **D-7, D-9, D-15 à valider** | voir le détail ci-dessous | voir le détail ci-dessous |
| 2 | 03 | Réservation et création de mission | spec seulement | D-1, R-1, C-1 | 02 ; **D-2, D-4, D-6b, D-10, D-14 à valider** ; affiliations des chirurgiens de Cavell | voir le détail ci-dessous | voir le détail ci-dessous |
| 3 | 02b | Conversion d'un poste nominatif en poste libre | spec seulement | R-02 | 02 | aperçu + application, dates futures seulement, missions publiées intactes | dry-run / apply, idempotence, aucune mission publiée modifiée |
| 4 | 04 | Préaffectations (livrées désactivées) | spec seulement | P-1, D-8, C-1 | 01, 03 ; **D-3, D-11, D-16 à valider** | voir le détail ci-dessous | voir le détail ci-dessous |
| 5 | 05 | Intégration complète et activation | spec seulement | — | 04 ; **D-5, D-13 à valider** | voir le détail ci-dessous | voir le détail ci-dessous |

Détail des batches 02 à 05 :

- **Batch 02 — périmètre complet.**
  - Entité `FreeSchedulePost` : CRUD, voter, journal gouverné, transitions dédiées.
  - Matérialisation sur 13 semaines dans `released_operating_room_slot` (`source`, `free_post_id`,
    `WITHDRAWN`, unicités) et exceptions par occurrence.
  - UI : onglet Postes en deux accordéons, fiche, formulaire « Ajouter un poste libre ».
  - Occurrences visibles **du manager seulement**.
- **Batch 02 — travaux restants.**
  - Insérer D-194 dans `decisions.md`.
  - Migration additive.
  - `RecurrenceFields` extrait.
  - Commande `app:free-posts:materialize`.
  - Release de repli compatible.
- **Batch 02 — tests.**
  - Récurrence `EVERY_WEEK` / `ALTERNATING`, ancre quelconque, transition 2026 → 2027.
  - Idempotence de la matérialisation.
  - Unicités.
  - Voter et RBAC.
  - Aucune mission créée.
  - Absences : branche `ABSENCE_RELEASE` inchangée (R-5).
  - Rollback compatible (D-187).
- **Batch 03 — périmètre complet.**
  - Occurrences `FREE_POST` servies aux chirurgiens affiliés.
  - `FreePostReservationService` : exactement une mission, publiée ou brouillon selon D-4.
  - Adoption des brouillons de réservation par la génération.
  - Libération.
  - Cas B uniquement (mission à pourvoir, pool).
- **Batch 03 — travaux restants.**
  - Branche `FREE_POST` de `takeOver`.
  - UNIQUE `takeover_mission_id`.
  - Statistiques sans brouillons (R-9).
  - Libellés selon la source.
- **Batch 03 — tests.**
  - Course de réservation sur deux connexions (une seule mission).
  - D-119 / D-156 chirurgien.
  - Cycle de publication (version ACTIVE, DRAFT ou aucune).
  - Statistiques, PDF, facturation non impactés avant réservation.
  - Libération.
  - D-177 inchangé.
- **Batch 04 — périmètre complet.**
  - Entités offre + ligne par occurrence.
  - Proposition groupée, éligibilité par date, acceptation et refus sélectifs, libération, expiration.
  - Préaffectation acceptée = `InstrumentistCommitmentSource`.
  - Cas A, C et D de la conversion.
- **Batch 04 — travaux restants.**
  - Drapeau de désactivation.
  - Source d'engagement.
  - Unicité « une préaffectation vivante par occurrence » garantie par la base.
- **Batch 04 — tests.**
  - Blocage partout (génération, affectation, réservation).
  - Concurrence acceptation / réservation / claim (R-14).
  - Conversion.
  - Affiliation.
  - Confidentialité (R-12).
- **Batch 05 — périmètre complet.**
  - Notifications du §10 ; réactions aux absences, aux affiliations et aux suspensions.
  - Planning instrumentiste, écran Propositions, annonce aux chirurgiens.
  - Matrice §13 complète ; recette sur copie assainie ; documentation.
  - Release D-187 ; activation du drapeau.
- **Batch 05 — travaux restants.**
  - Crontab d'expiration et de matérialisation : activation séparée.
  - Documentation `api.md`, `architecture.md`.
- **Batch 05 — tests.**
  - Matrice complète.
  - Recette navigateur manager, chirurgien et instrumentiste sur copie assainie.

**Ordre et jalons.**

1. Validation de D-7, D-9 et D-15 → **Batch 02** :
   - PR, CI, recette sur copie assainie ;
   - déploiement sur accord, avec la release de repli prête.
2. Validation de D-2, D-4, D-6b, D-10 et D-14, plus les affiliations des chirurgiens de Cavell par un manager →
   **Batch 03** (même circuit).
3. **À ce stade, Cavell est utilisable** : postes libres créés par le manager, réservés par les chirurgiens,
   missions publiées dans le pool.
4. Puis 02b, 04 et 05, dans cet ordre.

Chaque batch est une PR distincte : aucune fusion ni aucun déploiement sans accord explicite.

## 9. Prochaines actions

1. **Utilisateur** : valider (ou amender) les recommandations D-7, D-9 et D-15, ce qui débloque le Batch 02. Puis
   D-2, D-4 (en tenant compte du cas de Cavell, sans planning), D-6b, D-10 et D-14 pour le Batch 03.
2. **Managers** : affilier à Edith Cavell les chirurgiens qui y opèrent. Vérifier les instrumentistes affiliées.
3. **Ensuite seulement** : implémentation du Batch 02 sur une branche dédiée, en reprenant la spec de la PR #104
   telle qu'actualisée (§17).
4. **PR #104** : sa spécification est reprise intégralement, avec ses 6 commits, dans la PR de ce rapport, puis
   actualisée. Elle pourra être fermée comme remplacée quand cette PR sera fusionnée (décision de l'utilisateur).
