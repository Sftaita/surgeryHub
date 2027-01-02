# SurgicalHub — Backlog central

> **Registre central de tous les travaux restants de SurgicalHub** (tous modules, pas seulement le
> Planning V2). Créé par l'audit global du 2026-12-12 (`docs/audits/2026-12-12-audit-global.md`).
> Règles de tenue : `CLAUDE.md` § « Gouvernance du backlog ».
>
> - **Mise à jour du 2027-01-01 (`v2027.01.01-prod-2`)** : PR #142 à #151 fusionnées et déployées (`f6173de0`,
>   OFFICIAL). BL-005, BL-115, BL-130, BL-134, BL-136 et BL-143 clos ; BL-142 phase A livrée, phase B en cours.
>   BL-141 reste ouvert jusqu'à la validation finale de l'utilisateur. Lot 02b de D-194 en PR (#152).
> - **Mise à jour du 2027-01-01 (`v2027.01.01-prod`)** : PR #139 fusionnée et déployée (`426e33d1`, OFFICIAL) ;
>   BL-135 et BL-137 clos ; PR #141 fusionnée, la recette navigateur est un contrôle obligatoire sur `main`.
>   BL-141 reste ouvert jusqu'à la validation finale de l'utilisateur. En PR, non déployés : BL-005 (#142),
>   BL-142 phase A (#143), BL-130 (#144).
> - **Mise à jour du 2026-12-31 (`v2026.12.31-prod`)** : PR #138 fusionnée et déployée (`59ea1ff6`,
>   OFFICIAL). BL-141 reste ouvert jusqu'à la validation explicite de l'utilisateur.
> - **Mise à jour du 2026-12-30** : BL-141 (D-198, éditeur de construction du planning) ouvert,
>   implémenté sur `feat/planning-construction-editor`, non fusionné.
> - **Mise à jour du 2026-12-28 (mise en production)** : #134, #135 et #136 fusionnées, `v2026.12.28-prod`
>   (`962d4f54`, OFFICIAL) ; BL-138 clos (DEPLOYED) ; D-194 (BL-074) reste ouvert pour les Batches 02b,
>   04 et 05 ; cron des postes libres activé ; BL-140 noté (le cron du serveur ignore `CRON_TZ`).
> - **Mise à jour du 2026-12-28 (D-194, PR #135 et #136)** : recette complémentaire ; correctif O-3
>   dans #135 ; O-1, O-2, O-4 et une observation de recette notés (BL-134 à BL-137) ; extension de D-2
>   aux reprises D-124 proposée (BL-139). A-06 (BL-138) arbitré par l'utilisateur et corrigé dans la PR
>   dédiée #136 ; release de repli actualisée (`a30d375a`).
> - **Mise à jour du 2026-12-22 (`v2026.12.22-prod`)** : BL-131 et BL-132 (relances congés, PR #127)
>   déployés et clos.
> - **Mise à jour du 2026-12-20 (`v2026.12.20-prod`)** : BL-123 (P0) et BL-124 clos et déployés ;
>   BL-060 (D-196) et BL-062 (D-193) déployés avec `main` ; BL-003 clos par décision de l'utilisateur.
> - **Mise à jour du 2026-12-13 (clôture de l'audit, décisions de l'utilisateur)** : PR #120 et
>   #119 fusionnées ; PR docs #90 à #102 consolidées dans la PR #121 (BL-026, clos) ; classement
>   P2 de BL-002 validé ; branches locales non poussées sauvegardées sur `origin` après contrôle
>   (BL-058, BL-075) ; D-170 maintenu en attente d'une décision fonctionnelle (BL-075) ; design
>   SurgicalHub et MedClick séparés (BL-121) ; dépôt GitHub public signalé (proposition BL-122).
> - **Mise à jour du 2026-12-12 (validation finale, PR #120)** : BL-002 reproduit en test isolé
>   (passe en P2), BL-005 confirmé par lecture de Traefik, prérequis de BL-061 vérifiés,
>   inventaire du dossier principal (BL-058, BL-121), D-170 analysé (BL-075), état des PR docs
>   (BL-026), décision BL-110 appliquée et contrôlée en CI (`backlog-check.mjs`).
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

**Format contrôlé** (`deploy/work-inventory/backlog-check.mjs`, job CI `inventory`).
- Une entrée détaillée commence par `### BL-NNN — titre` et porte `**Statut** : \`XXX\``.
- Une entrée de table commence par `| BL-NNN |`, et son statut est le premier mot de la colonne
  « Statut ».
- Sans colonne « Statut », la section fixe le statut : 5 → `BLOCKED`, 6 →
  `IMPLEMENTED_NOT_DEPLOYED`, 8 → `PROPOSED`.
- La section 7 n'admet que `DONE`, `DEPLOYED` ou `OBSOLETE`, et `DONE` / `DEPLOYED` n'existent
  qu'en section 7.

**Preuve « déployé ».** `git merge-base --is-ancestor <commit> <SHA de current>` est vrai, et le
SHA de `current` a été lu sur le serveur. Un tag ou un document ne suffit pas.

---

## 1. Chantiers critiques P0

Aucun chantier P0 ouvert au 2026-12-20 (BL-123 clos : voir la section 7).

Candidats P0 examinés le 2026-12-12 et écartés, avec leurs preuves :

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

### BL-004 — Génération du planning de janvier 2027
- **Module** : Planning V2. **Statut** : `PARTIAL` (action manager, jamais automatique).
  **Priorité** : P1, à cause de l'échéance.
- **Réf.** Registre `D-195`, opération en attente.
- **Constat.** Les 11 postes historiques ont été classés en production le 08/12 (9 `ISO_ODD`,
  2 `ISO_EVEN`). Janvier a été généré et publié pour le site Delta le 2026-12-14 (version 24)
  avec des rotations inversées, corrigées en production le 2026-12-20 (**BL-123**, clos). La Basilique n'est pas générée (aucune
  instrumentiste affiliée, décision du 2026-12-20, BL-003).
- **Prochaine action.** Générer la Basilique quand le manager le
  décide (ses missions restent ouvertes sans instrumentiste tant qu'aucune affiliation n'existe) ; générer février (correctif D-197 déployé le 2026-12-20).

### BL-125 — Compte instrumentiste #62 : identité, légitimité et autorisations à vérifier
- **Module** : comptes et sécurité. **Statut** : `TODO`. **Priorité** : P1 (proposée).
- **Origine.** Décision de l'utilisateur du 2026-12-18 (incident des rotations de janvier 2027, PR #124) : le compte #62 est
  **exclu de toutes les communications de cet incident**, et son cas est suivi ici, à part
  de BL-079.
- **Constat (lecture seule de la production, 2026-12-18).** `ROLE_INSTRUMENTIST`, actif, sans
  prénom ni nom, créé le 2026-07-29, affilié au site Delta, une seule mission dans tout
  l'historique (mission de test, D-149), aucune mission future. Adresse générique du domaine de
  l'application, propriétaire non confirmé (D-149, 2026-10-13). En tant qu'instrumentiste actif
  et affilié, il reçoit les offres du pool (`OPEN_MISSION_AVAILABLE`, e-mail et push) et peut
  prendre une mission ouverte.
- **À vérifier.** Qui détient le compte et sa boîte ; s'il doit exister ; ses autorisations
  réelles (pool, prise de mission, affiliation, appareils push) ; les connexions récentes.
- **Prochaine action.** Décision de l'utilisateur sur la base de cette vérification. Aucune
  désactivation ni modification sans accord explicite.

---

### BL-074 — D-194 : postes libres récurrents sans chirurgien et préaffectation (Batches 02 à 05)
- **Module** : Planning V2. **Statut** : `IN_PROGRESS` depuis le 2026-12-24. Batches 02 (#134) et 03 (#135)
  et BL-138 (#136) **déployés le 2026-12-28** (`v2026.12.28-prod`, `962d4f54`, OFFICIAL) ; restent les
  Batches 02b, 04 et 05. **Priorité** : P1 (décision de l'utilisateur du 2026-12-23).
- **Réf.** :
  - registre `D-194` ;
  - ADR D-194 (`docs/decisions.md`) ;
  - spec `docs/planning-v2-free-posts-spec.md` (PR #104, actualisée §17 et §18) ;
  - audit `docs/audits/2026-12-23-reprise-d194-postes-libres.md`.
- **Besoin.** Depuis Planning → Configuration → Postes, créer un poste libre récurrent sans chirurgien.
  Exemple : à Cavell, le mercredi matin, toutes les semaines ou une semaine sur deux depuis une date de
  référence. Le poste doit :
  - apparaître dans « Salles disponibles » ;
  - pouvoir être réservé par un chirurgien affilié ;
  - permettre, facultativement, de préaffecter une instrumentiste.

  Jamais de faux chirurgien, jamais de mission avant la réservation.
- **État réel.**
  - Batches 00 (D-195 → D-197) et 01 (D-196) déployés (`v2026.12.20-prod`).
  - Arbitrages rendus le 2026-12-24 : D-4 (publication immédiate), D-2 (réservation ferme, annulation validée
    par un manager), D-7, D-9 et D-15 (spec §18.1).
  - Batch 02 (PR #134) et Batch 03 (PR #135) fusionnés et déployés le 2026-12-28. Recette de 110 scénarios : GO sous réserves. Recette
    complémentaire du 2026-12-28 : encodage, validation, facturation, heures, affiliations, planning
    personnel, modification du planning, D-177.
  - Correctif O-3 dans #135 : hors ligne, une réservation ferme échoue tout de suite avec un message ; elle ne
    part jamais d'elle-même au retour du réseau.
  - BL-138 (A-06, retrait d'affiliation d'un chirurgien) : PR dédiée #136, déployée avec D-194.
  - Mise en production du 2026-12-28 selon `docs/deploy-plan-d194.md` : release de repli
    `a30d375a` (jamais fusionnée) activée puis migrations 102 et 103 (fenêtre de 30 s), puis
    `v2026.12.28-prod`. Données métier inchangées (empreintes identiques). Détail : `docs/production.md`.
  - Cron `app:free-posts:materialize` activé le 2026-12-28 (00:20 Europe/Brussels). Alerte par
    fichier d'état et syslog, sans e-mail (décision du 2026-12-29). Premier passage réel le
    2026-12-29 à 00:20 Bruxelles (23:20 UTC le 28) : `OK — exit=0`.
  - Aucun poste libre n'existe encore : le premier est créé par un manager quand il le décide.
  - Batch 02b (conversion d'un poste nominatif) : développé et testé, en PR, non déployé (ADR D-194, « Batch 02b »).
  - Arbitrages D-3, D-5, D-11 et D-13 rendus le 2027-01-01, trois points complémentaires compris (spec §18.4, §18.5).
  - Batches 04 et 05 (préaffectation, libération automatique, désistement, annonce) : développés et testés, en PR, non
    déployés (ADR D-194, « Batches 04 et 05 »).
- **Prochaine action.**
  1. Validation fonctionnelle de la mise en production par l'utilisateur, avec son compte manager réel.
  2. Affiliation à Edith Cavell des chirurgiens qui y opèrent, par les managers (aucune affiliation automatique).
  3. Fusion et mise en production du Batch 02b, sur accord.
  4. Fusion et mise en production des Batches 04 et 05, sur accord, après une release de repli D-187.
  5. À trancher : indiquer ou non « Instrumentiste pressenti » aux chirurgiens (D-14).

  Chaque batch fait l'objet d'une PR distincte. Aucune fusion, migration de production, activation de cron ni
  déploiement sans accord explicite.

### BL-141 — D-198 : éditeur de construction du planning, modification complète et postes ponctuels
- **Module** : Planning V2. **Statut** : `IN_PROGRESS` depuis le 2026-12-30 ; déployé le 2026-12-31
  (`v2026.12.31-prod`, `59ea1ff6`), correctifs déployés le 2027-01-01 (`v2027.01.01-prod`, `426e33d1`), non clos. **Priorité** : P1 (demande de l'utilisateur).
- **Réf.** : registre `D-198` ; ADR D-198 (`docs/decisions.md`) ; PR #138 (fusionnée), PR #139 (correctifs
  de recette, fusionnée), PR #141 (suite de recette, fusionnée).
- **Besoin.** Avant publication, modifier chirurgien, site, instrumentiste et horaires d'une seule date, et
  ajouter un poste ponctuel, sans toucher aux postes récurrents.
- **État réel.** Backend, interface, tests et recette navigateur locale terminés. Migration additive
  `Version20261230100000` (deux colonnes JSON nullables).
- **Prochaine action.** Validation finale des contrôles de production par l'utilisateur, puis clôture sur son
  accord explicite.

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
  - Plusieurs entrées n'ont pas été relues depuis plus de 14 jours.
- **Fait le 2026-12-12.**
  - D-169 est suivi par BL-101 (outillage : `fusionne` = terminé).
  - BL-110 est tranché, et `backlog-check.mjs` garantit désormais qu'aucun élément ouvert du
    registre n'échappe au backlog.
- **Prochaine action.** Compléter les ADR déployés antérieurs, si l'inventaire de release en a
  besoin, et relire les entrées anciennes.

### BL-002 — Notifications de pool envoyées alors qu'une demande nominative réserve la mission
- **Module** : Planning V2 / notifications. **Statut** : `TODO`. Anomalie **reproduite** le
  2026-12-12 dans une base de test isolée. **Priorité** : P2 (P1 à l'audit initial), **classement
  validé par l'utilisateur le 2026-12-13**. Elle est descendue parce qu'aucun cas réel n'existe
  en production, voir « Exposition ». Même classe de
  défaut que l'ancien P1 « non éligibles », corrigé : voir BL-091.
- **Reproduction.** Test fonctionnel jetable, non versionné dans la suite. Son code figure dans
  `docs/audits/2026-12-12-audit-global.md`, annexe A. Il a tourné sur MySQL 8.3 local, port
  3338, schéma construit par les 101 migrations, sur `origin/main` `5822ab6e`.
  - **Scénario A.** Demande nominative à X, acceptée par X, puis libérée par le manager. Le pool
    notifie Y (`OPEN_MISSION_AVAILABLE` = 1), mais Y reçoit **403** à la prise. X est exclu de
    l'épisode (`REMOVED_BY_MANAGER`) et **n'est pas notifié**, alors qu'il est **le seul à
    pouvoir prendre** la mission (X : 200).
  - **Scénario B.** Demande en attente, mission annulée puis restaurée : aucun message de cycle
    de vie, donc aucune notification. Pas d'anomalie.
  - **Scénario C (témoin).** Publication POOL, prise, libération : Y est notifié et peut prendre
    (200). Comportement correct.
- **Cause.** `OpenMissionPoolNotifier` (`backend/src/Notification/OpenMissionPoolNotifier.php:88`)
  s'appuie sur `MissionEligibilityService::findEligibleByMission()`, qui ignore
  `MissionPublication`. Or `MissionVoter::isEligibleInstrumentistForOpenMission()`
  (`backend/src/Security/Voter/MissionVoter.php:483-517`) réserve à sa seule cible une mission
  qui porte une publication `TARGETED` active.
- **Exposition en production.** Lue en SELECT seulement, le 2026-12-12 :
  - 0 notification `OPEN_MISSION_AVAILABLE` envoyée à un non-destinataire pendant qu'une
    demande `TARGETED` était active sans POOL, sur 147 envoyées depuis le 2026-10-11 ;
  - 8 publications `TARGETED` au total, dont 6 actives ;
  - 0 mission future OPEN réservée par une demande.
- **Risque.** Fausse alerte pour Y. La personne qui peut couvrir la mission n'est pas prévenue,
  et la mission peut rester non couverte.
- **Prochaine action.** Aligner la sélection du notifier sur les règles de publication du voter.
  C'est un correctif métier : ADR (D-197 ou suivant) et validation avant tout développement. Le
  test de l'annexe A devient le test de non-régression.

### BL-126 — E-mails « demande de mission acceptée / refusée » : heure de la mission décalée
- **Module** : notifications / fuseau horaire. **Statut** : `TODO`. **Priorité** : P2 (proposée).
- **Origine.** Audit en lecture seule des fuseaux horaires du 2026-12-17 (PR #124, PDF de planning) ; ticket séparé par décision de
  l'utilisateur du 2026-12-18, **hors PR #124**.
- **Preuve.** `backend/templates/emails/surgeon_mission_request_accepted.html.twig:23` et
  `surgeon_mission_request_rejected.html.twig:23` : `startAt|date('d/m/Y H:i')`. Le filtre
  convertit dans le fuseau PHP par défaut, `UTC` en production : l'heure affichée au chirurgien
  est fausse d'une heure en hiver et de deux en été (heure de Bruxelles en base).
- **Prochaine action.** Formater dans le fuseau métier de la mission (`|date(…, false)`, comme
  les PDF de planning corrigés par la PR #124), avec un test sous PHP UTC en hiver et en été.

### BL-127 — E-mails d'invitation : heure d'expiration décalée
- **Module** : comptes / fuseau horaire. **Statut** : `TODO`. **Priorité** : P2 (proposée).
- **Origine.** Audit des fuseaux horaires (2026-12-17), décision du 2026-12-18, hors PR #124.
- **Preuve.** `backend/templates/emails/instrumentist_invitation.html.twig:71` et
  `instrumentist_invitation.txt.twig:10` : `expiresAt|date('d/m/Y H:i')`, affiché en UTC en
  production (une à deux heures plus tôt que l'heure de Bruxelles).
- **Prochaine action.** Afficher l'expiration en `Europe/Brussels` ; test sous PHP UTC.

### BL-128 — PDF de facture firme et de décompte : heure de génération et dates proches de minuit
- **Module** : facturation / fuseau horaire. **Statut** : `TODO`. **Priorité** : P2 (proposée).
- **Origine.** Audit des fuseaux horaires (2026-12-17), décision du 2026-12-18, hors PR #124.
- **Preuve.**
  - Faux à coup sûr : pied « Document généré par SurgicalHub — … » de
    `backend/templates/pdf/firm_invoice.html.twig:174` et
    `instrumentist_statement.html.twig:192` (`"now"|date(…)`, en UTC).
  - Faux seulement entre minuit et 01:00 / 02:00 : dates d'émission de `firm_invoice` (63, 89, 92)
    et de `instrumentist_statement` (67, 93) ; date d'une mission commençant avant 01:00 / 02:00
    dans `firm_invoice` (113).
- **Contrainte.** Pas de fuseau global (`twig.date.timezone` ou `date.timezone`) : il décalerait
  `FirmInvoice.periodEnd` (23:59:59 UTC) au lendemain. Correctif gabarit par gabarit.
- **Attention.** Un document déjà envoyé est figé (`frozenDocument`, mêmes octets à chaque
  renvoi) : le correctif ne vaut que pour les nouveaux documents, sauf décision contraire.
- **Prochaine action.** Corriger les gabarits ; tests sous PHP UTC, dont un document émis à 00:30.

### BL-129 — Journal d'activité : valeurs date-heure affichées en UTC
- **Module** : journal d'activité / fuseau horaire. **Statut** : `TODO`. **Priorité** : P2
  (proposée).
- **Origine.** Audit des fuseaux horaires (2026-12-17), décision du 2026-12-18, hors PR #124.
- **Preuve.** `backend/src/Activity/Governed/GovernedEntityActivityListener.php:207` : une valeur
  `DateTimeInterface` sans type date ou heure est écrite par `format('Y-m-d H:i')` dans son propre
  fuseau. Pour un champ `datetime_immutable` (UTC en production), p. ex. « Invalidée le », le
  journal montre l'heure UTC.
- **Attention.** Les événements déjà écrits gardent leur valeur (journal append-only) : ne pas
  les réécrire ; le correctif vaut pour les nouveaux événements.
- **Prochaine action.** Convertir en `Europe/Brussels` avant formatage ; test sous PHP UTC.

### BL-133 — Maintenance du stockage du VPS (disque à 82 % → 64 %)
- **Module** : infrastructure / exploitation. **Statut** : `IN_PROGRESS` (nettoyage autorisé fait le
  2026-12-23 ; reste ouvert jusqu'à la validation finale de la maintenance). **Priorité** : P2.
- **Réf.** Registre `OPS-STOCKAGE-VPS` ; audit `docs/audits/2026-12-22-audit-stockage-vps.md` (PR #129,
  `dd38eb5f`) ; exécution `docs/audits/2026-12-23-maintenance-stockage-vps.md`.
- **Origine.** Rapport de déploiement `v2026.12.22-prod` : disque à 81-82 % (18 Go libres).
- **Fait le 2026-12-23** (sur autorisation explicite, uniquement SurgicalHub, suppressions par nom ou
  identifiant, contrôle d'éligibilité par ressource, `df` et santé après chaque étape) :
  - 26 images `rollback-<sha>` d'avant D-163 (5,58 Go) ;
  - 52 images de 26 anciennes releases (11,27 Go) ;
  - leurs `releases/` et `incoming/` (0,86 Go) ;
  - 49 entrées de cache de build nginx SurgicalHub de plus de 30 jours (0,25 Go).

  **Gain total 17,95 Go : 82 % → 64 %, 37,1 Go libres.**
  - Conservées : la release active `a9f84655` ; les officielles `aa18f356`, `b075c029`, `0e5f22f7`,
    `fb82cd47` ; la corrective `ae04c57a` ; les replis documentés `38b4469a` (D-178) et `be3e4f19`
    (D-177) ; `rollback-legacy`.
  - Après nettoyage, `deploy.sh compat aa18f356` répond « compatible ».
  - Santé : 41/41 conteneurs identiques ; SurgicalHub 200 / healthz 200 ; mêmes codes HTTP pour les
    autres applications.
  - Aucun prune global, aucun volume ni aucune sauvegarde supprimés, aucun redémarrage, aucune configuration modifiée.
- **Prochaine action.** Validations explicites (rapport du 2026-12-23, §7) :
  - 5 volumes SurgicalHub orphelins (≈ 0,54 Go) ;
  - cache de build SurgicalHub de moins de 30 jours (≈ 3,4 Go) ;
  - sort des replis `38b4469a` / `be3e4f19` et du legacy ;
  - `backups/code` ;
  - rotation Traefik (root) et limites de journaux ;
  - politique automatisée (§6), à intégrer au script de rotation de D-164 (BL-061).

  Les autres applications (images, 17 volumes MariaDB de tests de restauration, cache de build) ne se
  traitent qu'avec l'accord de leur propriétaire.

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
| BL-058 | Poste de travail | **Dossier principal `SurgicalHub`.** `main` local a 426 commits de retard. Inventaire du 2026-12-12 : **364 entrées** non commitées (157 modifiées, 8 supprimées, 199 non suivies). Toutes sont dans `origin/main`, via l'instantané `05d5b39e` (H1–H8, fusionné par `f66d2fe5`) ou ses suites, **sauf 50 fichiers de design (BL-121, recompte du 2026-12-13 ; mis à l'abri)**. Aucune migration absente de `origin/main`, aucun changement de fins de ligne seulement. **75 worktrees** : 62 propres ; 11 n'ont qu'un `config/reference.php` régénéré (bruit). Branches locales qui n'étaient pas poussées : `backup/firm-billing-pre-rebase-c9c25e1` (4 commits sans équivalent), `backup/pre-push-history-fix` (2), `fix/manager-notification-test-accounts` (1 commit, D-149, version retouchée dans `c2a6bd62`), `feat/intervention-type-deactivation` (D-170, BL-075) et 2 commits de `feat/encodage-suggestions-recherche` (divergente de sa branche distante). **Sauvegardées sur `origin` le 2026-12-13**, sans rebase ni fusion, après contrôle des lignes ajoutées (aucun secret ; seuls des mots de passe de fixtures de test, comme sur `main`) ; la dernière sous le nom `backup/encodage-suggestions-recherche-local`. Aucun stash. Registre : `WT-MAIN-H1H8`, `WT-DETACHED`, `BR-OBSOLETE` | TODO | `git --no-optional-locks status`, `hash-object` comparé à `origin/main` et à `05d5b39e` | Décider du nettoyage (remettre le dossier principal sur `origin/main`, supprimer les worktrees). Aucune suppression sans accord |
| BL-140 | Exploitation | Le cron du serveur (Ubuntu `cron 3.0pl1`) ignore `CRON_TZ` : `check_uncovered_escalations.sh`, prévu à 07:00 Europe/Brussels (D-110), part à 07:00 UTC (08:00 à Bruxelles en hiver, 09:00 en été). Constaté au déploiement de D-194 (2026-12-28) ; le cron D-194 en tient compte (garde horaire) | TODO | fichier journal modifié à 07:00:11 UTC le 2026-12-28 ; `dpkg -l cron` | Décider de l'heure voulue, puis appliquer la même garde horaire ou une heure UTC explicite ; aucun changement sans accord |
| BL-142 | Encodage | Recette D-198 (M-13, N-15) : réseau coupé pendant l'encodage, aucun message ; un geste en attente est perdu si la page est fermée ou rechargée avant le retour du réseau. Page restée ouverte : il part seul, une fois (N-14) | IN_PROGRESS | `docs/audits/2027-01-01-recette-d198-complements.md` §4 | Phase A (prévenir) déployée le 2027-01-01 (PR #143). Phase B (conserver sur l'appareil) : décisions B-1 à B-5 validées par l'utilisateur le 2027-01-01 (`docs/encodage-hors-connexion-architecture.md`) ; partie serveur développée, en branche |
| BL-144 | API | Lot 02b (D-194) : une date impossible (« 2027-02-30 ») est décalée au lieu d'être refusée. Corrigé pour les postes libres ; reste dans les postes des chirurgiens, leurs exceptions, l'exécution des missions, les tarifs et les journaux. Les écrans, qui passent par un sélecteur de date, n'en produisent pas | TODO | `parseDate()` de `SurgeonSchedulePostController`, `PlanningOccurrenceExceptionController`, `MissionExecutionController`, `InstrumentistRateController`, `AdminAuditController` | Refuser toute date qui ne se relit pas à l'identique |
| BL-145 | Planning V2 | Lot 02b (D-194) : sur les écrans du planning, un refus 422 affichait « Validation failed » au lieu de l'explication du serveur ; antérieur à D-194 | IN_PROGRESS | `extractErrorV2` ; `extractErrorV2.test.ts` ; scénario G-28 | Corrigé dans la PR du lot 02b |
| BL-146 | Sécurité | Déploiement du 2027-01-01 : une attente ouverte par la limitation des connexions n'est pas écrite dans les journaux. Trouvé en la corrigeant : des mesures envoyées à Sentry (10 % des requêtes) pouvaient contenir un mot de passe ou un jeton | IN_PROGRESS | `monolog.yaml`, `sentry.yaml`, `AuthThrottle::report()`, `SentryIntegrationSecretScrubber` | Journal immédiat et borné, alerte, filtre complet : PR #154, fusion et déploiement validés par l'utilisateur |
| BL-147 | Sécurité | Le jeton d'une invitation fait partie de l'adresse (`/api/invitations/{token}`) : il est donc écrit dans les journaux d'accès du serveur. Usage unique, mais valable tant que l'invitation n'est pas acceptée | TODO | `InvitationController`, journaux nginx | Le passer dans le corps ou après `#`, comme le mot de passe oublié (D-200) |
| BL-148 | Missions | Une offre impossible à prendre perd son avertissement (« Vous êtes déjà occupé(e) ») dès la synchronisation périodique, qui renvoie la mission sans ce motif. Le refus du serveur, lui, reste entier. Défaut antérieur (BL-136), criticité faible, trouvé par O-13 | IN_PROGRESS | `InstrumentistMissionSyncService` ; test `MissionDispatchFunctionalTest` | Corrigé dans la PR #158 : la synchronisation calcule le motif avec la règle de la prise |

---

## 5. Chantiers bloqués

| ID | Module | Chantier | Prio | Bloqué par | Preuve / réf. | Prochaine action |
|---|---|---|---|---|---|---|
| BL-070 | Absences / communications | **Envois programmés « gestion du bloc » (D-114 Lot B) jamais activés** : code et migration en production depuis v2026.09.06-prod, aucune entrée crontab | P2 | Autorisation explicite d'activation | `docs/production.md` § « Tâche planifiée… PAS ENCORE ACTIVÉE » ; crontab lue le 2026-12-12 : `app:absences:send-scheduled-communications` absente | Compter en lecture seule les communications en attente, puis décider |
| BL-071 | Infrastructure | `/healthz` qui teste les dépendances, et alerte sur la file `failed` | P2 | Option de supervision (BL-001) | `HealthController.php:12` | À traiter avec BL-001 |
| BL-072 | Encodage | Suppression d'une intervention liée à des demandes ou signalements (#101) : 409 `ENCODING_DELETION_LINKED_REQUESTS` provisoire | P2 | Décision métier, non tranchée (`decisions.md` ≈ l.17363) | `EncodingDeletionService.php:149-170` | Proposer le workflow (annulation tracée, historique conservé) |
| BL-073 | Base de données | Audit des index Doctrine (#115) : 4 contraintes d'unicité et 1 index réellement absents (dont `uniq_site_user`, affiliations) ; `doctrine:schema` inutilisable (introspection de `SlotPeriod`) | P2 (`uniq_site_user` : P1 selon l'issue) | Migrations interdites sans validation | issue #115 | Décider des migrations une à une |
| BL-075 | Catalogue | **D-170, désactivation d'une intervention** : 2 commits, branche `feat/intervention-type-deactivation`, **sauvegardée sur `origin` le 2026-12-13** (sans PR, ni rebase, ni fusion), worktree `SurgicalHub-intervention-inactive` propre. `aec17625` : 22 fichiers, +780/−16, ADR D-170 compris. `6e0d984c` : tests des exceptions manager. Aucune migration : repose sur `InterventionType.active`, déjà sur `main`. Base `5784f00c` (25/10), **241 commits de retard**. Simulation de fusion : **9 conflits**, avec D-172, D-178, D-183, D-185 et D-192 (`InterventionService`, `InterventionRequirementsService`, `api.md`, `decisions.md`, 5 fichiers frontend). Le numéro D-170 est toujours libre sur `main` | P2 | **En attente d'une décision fonctionnelle** (décision de l'utilisateur du 2026-12-13) : reprendre (rebase avec résolution des 9 conflits, tests, PR) ou abandonner | `git log origin/main..feat/intervention-type-deactivation` ; `git merge-tree --write-tree` ; `branch -r --contains` vide | Décision fonctionnelle. Rien d'autre à faire d'ici là : le travail est à l'abri sur `origin` |
| BL-076 | Données absences | Salles libérées des absences #66/#67, postes #3–#7 (registre `D-159-ABSENCES-66-67`) | P2 | Validation métier | registre | Dry-run `--absence=66,67`, puis exécution réelle sur accord |
| BL-077 | Données catalogue | Environ 40 éléments `UNSPECIFIED` sans décision de facturation (registre `D-142-DATA`, chiffre du 2026-10-11) | P2 | Décisions de facturation | registre | Recompter en lecture seule |
| BL-078 | Données encodage | Missions 434, 435, 451, 1224 et 1225 sans horaires réels (registre `D-143-DATA`) | P2 | Régularisation par l'interface non autorisée | registre | Le manager renvoie ou rouvre les missions |
| BL-079 | Données comptes | Compte générique #62 (suivi à part depuis le 2026-12-18 : BL-125) et missions OPEN passées 396, 490, 491, 492 et 1052 (registre `D-149-DATA`) | P2 | Question à l'utilisateur | registre | Décision |
| BL-080 | Données planning | `app:mission:link-schedule-posts --apply` : 221 liens simulés CLEAR le 2026-11-03 (registre `D-156`) | P2 | Accord distinct | registre | Nouvelle simulation, puis exécution sur accord |
| BL-081 | Données planning | 26 alertes de conflit OPEN obsolètes (registre `D-167`) | P3 | Décision de réconciliation | registre (recompté le 2026-10-24) | Recompter, puis décider |
| BL-082 | Données catalogue | « Aucune firme » à autoriser pour CLE (54) et SUT-PLAS-TEND-QUAD (58) ; contrôle de 8 interventions historiques sans firme (registre `D-178`) | P3 | Action utilisateur dans l'interface | registre | Action utilisateur |
| BL-083 | Push | D-175 : test réel sur un appareil dédié, puis décision d'activer `PUSH_AUTO_RENEW_*` (à `0` aujourd'hui) | P3 | Décision sur mesures | `config/services.yaml:18-19` | Ne pas activer sans mesure |
| BL-084 | Recettes | Réserves de recette utilisateur non closes : D-157 (suivi des refresh), D-156 (prestation 426/427), D-171 (#1079 « Terminer et valider »), D-179, D-180, STATS-RECETTES-DEPENSES, NOTIFICATION-CENTER, UX-MANAGER-MOBILE | P3 | Retours de l'utilisateur | registre, `pendingOps` | Faire confirmer ou clore chaque réserve |
| BL-085 | API | Routes sans documentation ni appel frontend : `POST /api/missions/{id}/instrumentist-rating` et `/surgeon-rating` (`RatingController.php:28,41`), `GET /api/instrumentists/with-rates` (`InstrumentistController.php:415`), `POST /api/exports/surgeon-activity` (`ExportController.php:25`), `POST /api/sites/{id}/photo` (`SiteController.php:165`), `POST /api/missions/{id}/encoding/start` | P3 | Décision : documenter ou retirer | contrôleurs cités | Décision |

---

## 6. Chantiers implémentés mais non déployés

Depuis le 2026-12-20, la production exécute `origin/main` `aa18f356` (`v2026.12.20-prod`) : BL-060
et BL-062 sont déployés (section 7). BL-061 : code fusionné, rien n'est installé sur le serveur.

| ID | Chantier | Fusion | Prio | Tests | Dépendances | Prochaine action |
|---|---|---|---|---|---|---|
| BL-061 | **D-164 : sauvegardes chiffrées, copie hors serveur, rotation, restauration distante** | PR #36 `d02d6ec7`, PR #38 `7cc1e828` | P1 | `deploy/server/backup/tests/*`, workflow `backup-d164.yml` | La passphrase est créée par l'utilisateur dans son propre terminal ; décision sur `archive_mysql_weekly.sh` ; installation (`install.sh --apply-scripts`, puis `--apply-crontab`) | **Aucun script D-164 installé.** Prérequis vérifiés en lecture seule le 2026-12-12 : passphrase `~/.surgicalhub-backup-passphrase` (600, 65 o, 25/10) **présente** ; gpg 2.4.4 ; rclone 1.74.3 (`~/bin`, dans le `PATH` de la crontab) avec le remote `gdrive:` ; conteneur `mysql` et `/opt/stack/mysql/.env` (`MYSQL_ROOT_PASSWORD` renseigné) ; images `mysql:8.0` (test de restauration) et `alpine:latest` ; volumes `surgicalhub_uploads`, `surgicalhub_var`, `medatwork_uploads` (`medclick_uploads` absent, ignoré par le script) ; 22 Go libres (78 %). **Manquent** : `/home/deploy/scripts/surgicalhub-backup/` ; `~/.config/surgicalhub-backup.conf` (facultatif, valeurs par défaut) ; dossier Drive `surgicalhub-chiffre` (créé à la première copie) ; lignes de crontab D-164 (4 anciennes lignes actives). **Décisions** : confirmer qu'une copie de la passphrase existe hors serveur ; sort de `archive_mysql_weekly.sh`, qui recopie chaque semaine les dumps en clair ; `deploy/remote.sh` appelle encore l'ancien `backup_mysql.sh` |

Hors périmètre de déploiement : la CI backend (#112, #114, #117, voir BL-092) agit sur GitHub
seulement.

---

## 7. Chantiers récemment clôturés (avec preuve)

| ID | Chantier | Statut | Preuve |
|---|---|---|---|
| BL-115 | Mot de passe oublié et changement de mot de passe (D-200) | DEPLOYED (2027-01-01) | PR #150 fusionnée, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`. |
| BL-134 | Offre prise par une autre personne : le message le dit | DEPLOYED (2027-01-01) | PR #147 fusionnée, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`. |
| BL-136 | Offre impossible à prendre : la raison remplace le bouton | DEPLOYED (2027-01-01) | PR #148 fusionnée, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`. |
| BL-143 | Montants au format français partout | DEPLOYED (2027-01-01) | PR #149 fusionnée, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`. |
| BL-135 | Refus de prise d'une offre pour conflit sur un autre site : message du serveur affiché au lieu de « Request failed with status code 409 » | DEPLOYED (2027-01-01) | PR #139 fusionnée (`426e33d1`), `v2027.01.01-prod` (OFFICIAL) ; scénarios de la recette navigateur (PR #141). |
| BL-137 | Mission annulée affichée « À couvrir » dans le planning personnel du chirurgien | DEPLOYED (2027-01-01) | PR #139 fusionnée (`426e33d1`), `v2027.01.01-prod` (OFFICIAL) ; scénarios de la recette navigateur (PR #141). |
| BL-138 | Retrait de l'affiliation d'un chirurgien : engagements maintenus, alerte manager (A-06) | DEPLOYED (2026-12-28) | Décision de l'utilisateur du 2026-12-28 ; registre `BL-138-AFFILIATION-CHIRURGIEN` ; PR #136 fusionnée (`962d4f54`, arbre identique à la tête testée `6902d1cf`), `v2026.12.28-prod` (OFFICIAL). Alerte `SURGEON_UNAFFILIATED` par le circuit D-196, aucune migration ; salles reprises visibles et annulation demandable (D-2) après le retrait ; aucune nouvelle réservation sur le site. Recette navigateur B-00 à B-13 et repli RB-01 à RB-04 PASS (base isolée). En production : 0 alerte `SURGEON_UNAFFILIATED` au déploiement, affiliations inchangées (28). Détail : `docs/production.md`, ligne `v2026.12.28-prod`. |
| BL-131 | Relance « Demander les congés » : encodage dans l'application au lieu de la réponse par e-mail | DEPLOYED (2026-12-22) | D-051 (4e amendement), registre `D-051-RELANCE-ENCODAGE`, PR #127 fusionnée (`a9f84655`), `v2026.12.22-prod` (OFFICIAL). Nouveau message par défaut avec tutoriel aux intitulés réels des écrans, source unique backend (`missing-preview` → `defaultMessage`), lien cliquable et texte brut lisible (`email_text_to_html`) ; aucune migration. Contrôle en production (aucun envoi) : `missing-preview` par l'API publique avec un compte manager jetable (supprimé), `defaultMessage` identique au code déployé (5 étapes, lien, sans « À terme » ni ancienne adresse) ; rendu HTML / texte brut dans l'image déployée ; compteurs d'envois et d'audit inchangés. Détail : `docs/production.md`, ligne `v2026.12.22-prod`. |
| BL-132 | « Confirmer les congés encodés » : message aligné sur l'encodage dans l'application | DEPLOYED (2026-12-22) | D-051 (5e amendement), registre `D-051-CONFIRMATION-ENCODAGE`, même PR #127 / `v2026.12.22-prod` que BL-131. Nouveau message (vérifier les dates, onglet « À venir », icônes crayon / corbeille, « + Ajouter »), liste dynamique des dates sous « Vos absences enregistrées : » ; contrôle en production identique (`encoded-preview`, 4 étapes, rendu avec dates fictives), aucun envoi. |
| BL-123 | P0 : rotations « une semaine sur deux » inversées à partir de janvier 2027 (semaine ISO 53) | DEPLOYED (2026-12-20) | D-197, PR #124 fusionnée (`aa18f356`), `v2026.12.20-prod` (OFFICIAL). En production : 11 postes restaurés en alternance continue (`restore-alternation --apply`), 12 missions de janvier corrigées (`reconcile-rotation --apply`, hash `2b162df5436fc1e0`, 8 `MOVE`, 4 `RELINK`), nouvelle simulation janvier – mars sans correction, 19 récapitulatifs envoyés (0 échec, 0 doublon, #62 exclu). Détail : `docs/production.md`, ligne `v2026.12.20-prod` ; audit `docs/audits/2026-12-17-rotation-2027-semaine-53.md`. |
| BL-124 | Horaires des PDF de planning décalés d'une heure (PHP en UTC en production) | DEPLOYED (2026-12-20) | Gabarits `planning_surgeon`, `planning_instrumentist`, `planning_global` en fuseau métier (PR #124, `v2026.12.20-prod`) ; les 17 PDF du 14 décembre remplacés par des PDF corrigés (07:45 / 13:00 / 18:00, aucun décalage) et envoyés le 2026-12-20. Hors de ce chantier, non corrigés et sans décision (audit du 2026-12-17) : heures des e-mails `surgeon_mission_request_accepted` / `_rejected` et `instrumentist_invitation`, pieds « généré à » de `firm_invoice` et `instrumentist_statement`, « Invalidée le » du journal d'activité ; cas limites entre minuit et 01:00 / 02:00 (factures firmes, relevés, raisons de verrou). Un fuseau global (`twig.date.timezone` ou `date.timezone`) n'est pas recommandé tel quel : il décalerait `FirmInvoice.periodEnd` et les horodatages techniques. |
| BL-060 | **D-196 : éligibilité et sécurisation des affectations (postes libres, Batch 01)**. Affiliation obligatoire, conflits futurs bloquants, verrous par instrumentiste, multi-salles D-156 encadré (Révision 3) | DEPLOYED (2026-12-20) | PR #106 `7b37b799`, PR #113 `900b88e1`, ancêtres de `aa18f356` = `v2026.12.20-prod` (release active). Prérequis relus en production avant activation (index, données). BL-003 clos par décision (aucune affiliation à la Basilique). Reste ouverte l'opération du registre `D-196` : arbitrage des verrous résiduels (index composite `(instrumentist_id, start_at)`, verrou d'intervalle). |
| BL-062 | D-193 : présence du délégué dans l'en-tête des cartes d'intervention | DEPLOYED (2026-12-20) | PR #103 `1ecfdb1f`, ancêtre de `aa18f356` = `v2026.12.20-prod` (release active). |
| BL-003 | Affiliation des instrumentistes au site Basilique | DONE (2026-12-20, décision de l'utilisateur) | Décision métier volontaire de l'utilisateur (2026-12-20) : **aucune instrumentiste n'est affiliée à la Basilique pour le moment** ; configuration conservée, règles D-196 maintenues ; les missions de la Basilique restent non pourvues tant qu'aucun manager ne crée d'affiliation. Ce n'est pas une anomalie de configuration et ce n'est plus un prérequis du déploiement de D-196 ni du correctif BL-123. Contrôle du 2026-12-20 (lecture seule) : seul membre du site 3, le chirurgien #10 ; #1195 (18/12) passée `OPEN`, sans instrumentiste. |
| BL-026 | Historique des déploiements incomplet dans `docs/production.md` (v2026.11.10 → v2026.12.05) | DONE (2026-12-13) | Les contrôles de version et lignes d'historique des PR #90, #92, #94, #99 et #102 (en conflit, 57 à 70 commits de retard) sont reportés tels quels, une seule fois, dans `docs/production.md` par la PR #121 (clôture de l'audit) ; les cinq PR sont fermées en y renvoyant, leurs branches conservées ; leurs entrées de registre étaient déjà reprises par #120. #119 (incident DNS) fusionnée : `cd5fdc94` |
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
| BL-100 | Incident P0 du 10–12/12 : DNS / CDN Hostinger | DONE (résolu, le code n'était pas en cause) | Zone corrigée le 2026-12-12 à 08:31 UTC ; documentation : PR #119, fusionnée le 2026-12-13 (`cd5fdc94`) ; suite BL-001 |
| BL-101 | D-169 : registre des travaux et inventaire de release (outillage, rien à déployer sur le serveur) | DONE | PR #44 `adf4439` ; `deploy/work-inventory/inventory.mjs` ; job CI `inventory` (contrôle requis) ; registre `D-169` = `fusionne` |
| BL-110 | Gouvernance : rôles de `docs/BACKLOG.md` et de `docs/work-registry.json` | DONE (décision de l'utilisateur, 2026-12-12) | `BACKLOG.md` est la référence fonctionnelle et opérationnelle ; le registre est le support technique structuré des contrôles automatisés ; les feuilles de route ne font pas foi pour les statuts. Contrôle `deploy/work-inventory/backlog-check.mjs` et ses tests `tests/backlog-check.test.mjs`, lancés par le job `inventory` ; règles dans `CLAUDE.md` |
| BL-121 | Fichiers de design non versionnés du dossier principal : séparation SurgicalHub / MedClick | DONE (2026-12-13, décision de l'utilisateur) | Recompte du 2026-12-13 : **50 fichiers** non versionnés, et non 64 (les 14 de `handoff-mes-heures` sont sur `main` depuis D-179, `ab6546a2`). SurgicalHub : 28 fichiers (handoffs « heures dans le suivi des encodages », tiroir mission D-168, pastille de statut D-173/D-174) versionnés tels quels sous `docs/design/` par la PR #122. MedClick : les 21 fichiers `medclick-inami` rangés dans le dépôt privé MedClick (`pwa-medclick`, branche `docs/design-handoff-recherche-inami`, `2a10a0d`, sous `docs/design/handoff-recherche-inami/`). Le cache Vitest n'est pas repris. Copies vérifiées à l'identique (md5) ; le dossier principal n'est pas modifié. Restent hors Git, volontairement ignorés : `backend/public/uploads/**`, `.env.local`, clés JWT locales |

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

### BL-005 — Aucune limitation de débit sur l'authentification
- **Module** : authentification et sécurité. **Statut** : `DEPLOYED` (2027-01-01, `v2027.01.01-prod-2`). **Priorité** : P1.
  **Confirmé le 2026-12-12** par lecture seule du serveur : aucune limitation à aucun niveau.
- **Constat.** Aucune limitation n'existe dans l'application :
  - `backend/config/packages/security.yaml` ne déclare pas de `login_throttling` ;
  - `rate_limiter.yaml` ne couvre que MedVue et le push.

  Sont donc exposés `json_login`, `/api/auth/google`, le refresh et les invitations, sur une API
  publique.
- **Traefik** (`/opt/stack/traefik`, lu le 2026-12-12).
  - `dynamic/middlewares.yml` ne définit que `secure-headers` et `compress`.
  - Les routeurs `surgicalhub-api` (`api.surgicalhub.be`) et `surgicalhub-web` n'utilisent que
    `secure-headers@file,compress@file`.
  - Aucun middleware `rateLimit` ni `inFlightReq` n'existe dans la configuration statique ou
    dynamique.
- **Autres niveaux.**
  - Nginx du conteneur `surgicalhub-nginx` : aucun `limit_req` ni `limit_conn`.
  - Application servie (`b075c029`) : pas de `login_throttling`. `rate_limiter.yaml` ne couvre
    que MedVue et le push.
- **Risque.** Force brute sur les mots de passe.
- **Contrainte de conception.** `rate_limiter.yaml` (D-175) note qu'il n'y a pas d'adresse
  client fiable derrière Traefik puis nginx. Une limite par IP suppose de régler
  `trusted_proxies` et les en-têtes transmis. Sinon, limiter par identifiant de compte.
- **Prochaine action.** Lot sécurité dédié : `login_throttling` sur `json_login`, limiteurs sur
  `/api/auth/google`, le refresh et les invitations, ou un middleware Traefik `rateLimit`. ADR
  et validation d'abord.
- **Mise à jour du 2027-01-01** : correctif prêt (D-199), PR dédiée, à déployer après accord. Seuils, limites et
  procédure : ADR D-199 et `docs/production.md`.

  **Livré** : PR #142, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`.

### BL-130 — E-mail d'envoi du décompte instrumentiste : filtre Twig inexistant `string_pad`
- **Module** : décomptes / e-mails. **Statut** : `DEPLOYED` (2027-01-01, `v2027.01.01-prod-2`). **Priorité** : P2 (proposée).
- **Origine.** Audit des fuseaux horaires (2026-12-17), décision du 2026-12-18, hors PR #124.
- **Preuve.** `backend/templates/emails/instrumentist_statement_sent.html.twig:16` et `:19` :
  `statement.periodMonth|string_pad(2, '0', 'left')`. Ce filtre n'existe ni dans Twig ni dans
  l'application : le rendu échoue, donc l'envoi et le renvoi d'un décompte par
  `BillingDocumentMailer` (l. 87) échouent.
- **Production (lecture seule, 2026-12-18).** Un seul décompte créé (2026-11-12) ; aucun
  événement d'envoi ni de renvoi : l'erreur n'a encore touché personne.
- **Lien.** BL-054 (aucun test fonctionnel de `InstrumentistStatementController`) l'aurait
  détecté.
- **Production (lecture seule, 2027-01-01).** Toujours un seul décompte (10/2026), généré et jamais envoyé. Aucun
  e-mail en échec ni en attente : rien à renvoyer.
- **Correctif (PR dédiée).** Gabarit réparé et rendu **avant** la mise en file ; sort réel de l'e-mail affiché sur
  le décompte ; renvoi avec confirmation, refusé tant que le précédent est en cours ; adresse invalide refusée.
  Tests : `InstrumentistStatementDeliveryTest`, scénarios L-112 et L-127 (serveur d'e-mail en panne).
- **Prochaine action.** Accord de l'utilisateur, puis déploiement (aucune migration).

  **Livré** : PR #144, `v2027.01.01-prod-2` (`f6173de0`, OFFICIAL) ; recette exhaustive `recette-rapport/2027-01-01-f6173de0-65`.

---

## 8. Propositions en attente de validation

Ce sont des idées, **pas des développements approuvés** : aucune implémentation sans validation
explicite ni ADR.

| ID | Module | Proposition | Origine | Décision attendue |
|---|---|---|---|---|
| BL-111 | Planning V2 | Batch 15I : indicateurs (délai de prise, charge, taux de couverture dans le temps) | `planning-v2-roadmap.md` (« Future ») | Valider ou abandonner |
| BL-112 | Planning V2 | Suivi quotidien des missions non couvertes, regroupé par chirurgien à J-7, et nouvelle notification du pool à T+24 h | `planning-v2-roadmap.md` | Valider ou abandonner |
| BL-113 | Planning V2 | Annuler / rétablir dans l'éditeur de preview | roadmap 14.5 (« nice-to-have ») | Valider ou abandonner |
| BL-114 | Sécurité | Jetons en cookie `HttpOnly` au lieu de `localStorage` | `decisions.md` ≈ l.14340 (D-157) ; `frontend/src/auth/authStore.ts:9,15` | Planifier ou non |
| BL-116 | Qualité | Analyse statique en CI : PHPStan, ESLint, `doctrine:schema:validate`, `composer audit`, tous absents aujourd'hui | Audit 2026-12-12 | Valider le niveau d'exigence |
| BL-117 | Sécurité | En-têtes de sécurité (HSTS, CSP, X-Frame-Options) : portés par le middleware Traefik `secure-headers@file`, hors dépôt | `docker/nginx/prod.conf` (aucun en-tête) | Versionner ou documenter la configuration Traefik |
| BL-118 | PWA | Mode hors ligne : le service worker ne met en cache que les icônes et le manifeste | `frontend/public/sw.js:137` ; spec « Planning Instrumentiste v1.0 » §8 | Décision produit |
| BL-119 | Administration | Écrans d'administration absents : révocation de sessions (ligne de commande seulement), file `failed` et relances, informations de release, anonymisation, renvoi des notifications sortantes | `AdminUserController.php`, `AdminOutboundNotificationController.php` (lecture seule) | Décision produit |
| BL-120 | Tests | Tests de bout en bout (Playwright ou équivalent) : aucun n'existe | Audit 2026-12-12 | Valider le périmètre |
| BL-122 | Confidentialité / dépôt | Le dépôt GitHub `surgeryHub` est **public** (vérifié le 2026-12-13). `main` contient déjà les noms réels de membres du personnel et de chirurgiens (fixtures de tests, documents, maquettes) et l'adresse e-mail personnelle de l'utilisateur (`docs/decisions.md`, `docs/production.md`, `docs/deployment-versioning.md`). Les secrets de production ne sont pas versionnés (BL-057 pour la valeur de développement) | Clôture de l'audit, 2026-12-13 | Décider : passer le dépôt en privé, ou pseudonymiser les fixtures et documents (l'historique Git garde les anciennes valeurs) |
| BL-139 | Planning V2 | Étendre D-2 (réservation ferme, annulation validée par un manager) aux reprises de salles libérées par absence (D-124) : le repreneur ne libérerait plus la salle seul | ADR D-194, « Analyse (non implémentée) : étendre D-2 aux reprises D-124 » ; hors #134 et #135 | Valider ou abandonner ; PR distincte |

---

## Correspondance avec le registre D-169

Table lue par `node deploy/work-inventory/backlog-check.mjs` (BL-110), contrôle requis en CI
(job `inventory`). Une ligne par lien. **livraison** : le chantier BL est la livraison du
registre, et leurs statuts doivent être compatibles. **suite** : le chantier BL suit une
opération en attente (`pendingOps`) de l'élément du registre ; il reste ouvert tant qu'elle
l'est. Tout élément ouvert du registre doit avoir au moins un lien.

| Registre (`docs/work-registry.json`) | Backlog | Lien |
|---|---|---|
| `D-164` | BL-061 | livraison |
| `D-196` | BL-060 | livraison |
| `D-194` | BL-074 | livraison |
| `BL-138-AFFILIATION-CHIRURGIEN` | BL-138 | livraison |
| `D-198` | BL-141 | suite |
| `D-199` | BL-005 | suite |
| `D-200` | BL-115 | suite |
| `D-193` | BL-062 | livraison |
| `D-195` | BL-093 | livraison |
| `D-197` | BL-123 | livraison |
| `D-051-RELANCE-ENCODAGE` | BL-131 | livraison |
| `D-051-CONFIRMATION-ENCODAGE` | BL-132 | livraison |
| `OPS-STOCKAGE-VPS` | BL-133 | livraison |
| `D-195` | BL-004 | suite |
| `D-159-ABSENCES-66-67` | BL-076 | livraison |
| `D-142-DATA` | BL-077 | livraison |
| `D-143-DATA` | BL-078 | livraison |
| `D-149-DATA` | BL-079 | livraison |
| `D-156` | BL-080 | suite |
| `D-167` | BL-081 | suite |
| `D-178` | BL-082 | suite |
| `D-175` | BL-083 | suite |
| `D-157` | BL-084 | suite |
| `D-171` | BL-084 | suite |
| `D-179` | BL-084 | suite |
| `D-180` | BL-084 | suite |
| `STATS-RECETTES-DEPENSES` | BL-084 | suite |
| `NOTIFICATION-CENTER` | BL-084 | suite |
| `UX-MANAGER-MOBILE` | BL-084 | suite |
| `OPS-SERVER-SCRIPTS` | BL-027 | livraison |
| `OPS-ROTATE-2026-10-23` | BL-027 | livraison |
| `WT-MAIN-H1H8` | BL-058 | livraison |
| `WT-DETACHED` | BL-058 | livraison |
| `BR-OBSOLETE` | BL-058 | livraison |
| `NOTIF-ACTION-WINDOW` | BL-040 | livraison |
| `UX-ENCODING-403` | BL-041 | livraison |
| `DEBT-MUI-TOOLTIP` | BL-042 | livraison |
| `TEST-MEMLIMIT` | BL-043 | livraison |
| `TEST-TIMELIMIT` | BL-044 | livraison |
| `TEST-TIMEZONE` | BL-045 | livraison |
| `TEST-DST` | BL-045 | livraison |
| `TEST-VITEST-TIMEOUTS` | BL-046 | livraison |
| `TEST-OVERNIGHT-LABEL` | BL-023 | livraison |
| `DOC-HEALTHZ` | BL-048 | livraison |
| `H-D114-SHIFTPERIOD` | BL-049 | livraison |
| `D-169` | BL-101 | livraison |
| `D-189` | BL-097 | livraison |
| `UX-NOTIF-MOBILE` | BL-098 | livraison |
| `D-190` | BL-096 | livraison |
| `D-191` | BL-095 | livraison |
| `D-192` | BL-094 | livraison |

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

PR ouvertes : #104 → BL-074. Le 2026-12-13 : #120 et #119 fusionnées ; #90, #92, #94, #99 et #102 consolidées dans #121 (BL-026) et fermées.
