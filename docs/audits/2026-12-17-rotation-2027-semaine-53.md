# Incident P0 — rotations « une semaine sur deux » inversées à partir de janvier 2027 (BL-123)

> Audit en lecture seule du 2026-12-17. Code : `origin/main` `0cd2ae59`. Production :
> `current → releases/b075c029…` (`v2026.12.08-prod`), lue par SSH avec des requêtes SELECT
> uniquement. Aucune écriture, aucune notification, aucun déploiement.

## 1. Signalement

Vendredis attendus en janvier 2027 : 15 et 29. Planning publié : 8 et 22.

## 2. Cause racine (confirmée)

Ce n'est pas une erreur de calcul : c'est la règle métier **B00-1 de D-195** (validée le
2026-12-07), appliquée en production le 2026-12-08, puis utilisée pour générer janvier le
2026-12-14.

1. Jusqu'au 2026-12-08, les presets « Semaines paires / impaires » étaient une **alternance
   stricte** (`interval` 2) depuis une ancre fixe : 2024-01-01 (« impaires ») ou 2024-01-08
   (« paires »). En 2024–2026, années ISO de 52 semaines, cette alternance coïncidait avec la
   parité ISO.
2. D-195 a décidé (B00-1) que ces presets signifiaient la **parité ISO 8601**, en acceptant
   explicitement deux semaines impaires consécutives après une année de 53 semaines
   (`RecurrenceWeekPattern` : « that is the validated business rule »).
3. Le 2026-12-08 à 06:17 UTC, `app:recurrence:classify-week-pattern --apply` a reclassé les 11
   postes concernés : `ISO_ODD` (ancre canonique 2027-01-04) et `ISO_EVEN` (2027-01-11).
   Journal : `activity_event` 5566 à 5576, avec l'ancre d'origine de chaque poste.
4. 2026 compte 53 semaines ISO. Après 2026-W53 (impaire), 2027-W01 est encore impaire. Un poste
   `ISO_ODD` travaille W51, W53, W01, W03… : décalage d'une semaine dès janvier 2027.
   `RecurrenceExpander::occursOn()` : `((int) $date->format('W')) % 2`.
5. Le 2026-12-14 à 07:13, le planning de janvier 2027 du site Delta (version 24) a été généré
   puis publié avec cette règle. Notifications envoyées : « Planning publié » à 16 personnes,
   et « Mission disponible » à 10 instrumentistes.

**Ce que dit l'alternance continue.** Calculée depuis l'ancre d'origine, elle reproduit
exactement la rotation réelle de novembre–décembre 2026 : toutes les missions réalisées ou
publiées tombent sur ses semaines. Elle donne les dates attendues, par exemple pour le poste 19
(vendredi) : 18/12, 01/01, 15/01 et 29/01.

**Ce qui n'est pas en cause.**
- Les postes hebdomadaires (16 postes, `interval` 1).
- Les récurrences mensuelles : aucun poste.
- Les vraies alternances (`ALTERNATING`) : aucune en production.
- Le moteur V1, retiré (BL-099).

L'ancien moteur et `ALTERNATING` sont continus à travers W53 (`weekPhaseMatches`, compte des
lundis).

## 3. Postes concernés

11 postes WEEKLY `interval` 2, tous reclassés le 2026-12-08 :

| Poste | Actif | Site | Chirurgien | Instrumentiste du poste | Jour | Plage | Classement | Ancre d'origine |
|---|---|---|---|---|---|---|---|---|
| 12 | oui | Delta | Chirurgien 2 | Instrumentiste 1 | jeudi | après-midi | ISO_ODD | 2024-01-01 |
| 13 | oui | Delta | Chirurgien 1 | Instrumentiste 1 | jeudi | matin | ISO_ODD | 2024-01-01 |
| 19 | oui | Delta | Chirurgien 3 | Instrumentiste 3 | vendredi | journée | ISO_ODD | 2024-01-01 |
| 21 | oui | Delta | Chirurgien 4 | Instrumentiste 4 | mardi | après-midi | ISO_EVEN | 2024-01-08 |
| 23 | oui | Basilique | Chirurgien 1 | — | vendredi | après-midi | ISO_ODD | 2024-01-01 |
| 24 | oui | Delta | Chirurgien 1 | Instrumentiste 1 | lundi | journée | ISO_EVEN | 2024-01-08 |
| 25 | oui | Delta | Chirurgien 1 | Instrumentiste 2 | lundi | journée | ISO_ODD | 2024-01-01 |
| 10, 11, 16, 17 | non | Delta | Chirurgien 1, Chirurgien 2, Chirurgien 5, Chirurgien 3 | — / Instrumentiste 5 | jeudi, mardi | — | ISO_ODD | 2024-01-01 |

Les postes 24 et 25 forment une paire : Chirurgien 1 tous les lundis, avec Instrumentiste 1 et Instrumentiste 2 en
alternance.

## 4. Missions incorrectes (planning de janvier 2027, version 24, publié)

Toutes au site Delta, mêmes horaires qu'avant correction.

| Mission | Poste | Chirurgien | Instrumentiste | Date actuelle | Date attendue | Horaires | Statut | Conflit à la date attendue | Action proposée |
|---|---|---|---|---|---|---|---|---|---|
| 1274 | 21 | Chirurgien 4 | Instrumentiste 4 | mar. 12/01 | mar. 05/01 | 13:00–18:00 | ASSIGNED | aucun | Déplacer |
| 1300 | 21 | Chirurgien 4 | Instrumentiste 4 | mar. 26/01 | mar. 19/01 | 13:00–18:00 | ASSIGNED | aucun | Déplacer |
| 1267 | 13 | Chirurgien 1 | Instrumentiste 1 | jeu. 07/01 | jeu. 14/01 | 07:45–13:00 | ASSIGNED | aucun | Déplacer |
| 1293 | 13 | Chirurgien 1 | Instrumentiste 1 | jeu. 21/01 | jeu. 28/01 | 07:45–13:00 | ASSIGNED | aucun | Déplacer |
| 1266 | 12 | Chirurgien 2 | Instrumentiste 1 | jeu. 07/01 | jeu. 14/01 | 13:00–18:00 | ASSIGNED | aucun | Déplacer |
| 1292 | 12 | Chirurgien 2 | Instrumentiste 1 | jeu. 21/01 | jeu. 28/01 | 13:00–18:00 | ASSIGNED | aucun | Déplacer |
| 1269 | 19 | Chirurgien 3 | Instrumentiste 3 | ven. 08/01 | ven. 15/01 | 07:45–18:00 | ASSIGNED | aucun | Déplacer |
| 1295 | 19 | Chirurgien 3 | Instrumentiste 3 | ven. 22/01 | ven. 29/01 | 07:45–18:00 | ASSIGNED | aucun | Déplacer |
| 1258 | 25 → 24 | Chirurgien 1 | Instrumentiste 2 → **Instrumentiste 1** | lun. 04/01 | lun. 04/01 | 07:45–18:00 | ASSIGNED | aucun | Échanger l'instrumentiste et le poste |
| 1272 | 24 → 25 | Chirurgien 1 | Instrumentiste 1 → **Instrumentiste 2** | lun. 11/01 | lun. 11/01 | 07:45–18:00 | ASSIGNED | aucun | Échanger l'instrumentiste et le poste |
| 1284 | 25 → 24 | Chirurgien 1 | — → **Instrumentiste 1** | lun. 18/01 | lun. 18/01 | 07:45–18:00 | OPEN (pool sollicité le 14/12) | Instrumentiste 2 indisponible le 18/01, raison actuelle du `OPEN` | Attribuer à Instrumentiste 1 (**à confirmer par le manager**) |
| 1298 | 24 → 25 | Chirurgien 1 | Instrumentiste 1 → **Instrumentiste 2** | lun. 25/01 | lun. 25/01 | 07:45–18:00 | ASSIGNED | aucun | Échanger l'instrumentiste et le poste |

**Synthèse.**
- **12 missions incorrectes :** 8 à la mauvaise date et 4 avec le mauvais instrumentiste.
- **Dates manquantes :** 8, toutes couvertes par les 8 déplacements. Aucune mission à créer,
  aucune à supprimer.
- **Personnes concernées :** 4 chirurgiens (Chirurgien 2, Chirurgien 1, Chirurgien 3, Chirurgien 4) et 4
  instrumentistes (Instrumentiste 1, Instrumentiste 3, Instrumentiste 4, Instrumentiste 2).
- **Conflits :** aucun aux dates attendues. Aucune autre mission des personnes concernées ces
  jours-là, et aucune absence (contrôle du 2026-12-17).
- **Missions à préserver :** les missions déjà réalisées ou validées (novembre–décembre 2026)
  sont correctes et ne bougent pas.
- **Exceptions et salles libérées :** celles de W53 (28/12, 31/12, 01/01) tombent sur des dates
  valables dans les deux lectures. Elles restent valides.
- **Modifications manuelles :** aucune sur ces 12 missions depuis leur génération (journal
  d'activité). Seule la sollicitation du pool pour la 1284 a eu lieu.
- **Basilique (poste 23) :** janvier n'est pas généré (BL-003). Rien à corriger, mais une
  génération faite avant le correctif serait fausse.
- **Février et au-delà :** pas encore générés. Corrects si la règle est corrigée avant leur
  génération. Sans correctif, le décalage dure jusqu'à la prochaine année de 53 semaines (2032).

## 5. Dépendances au numéro de semaine ISO

**Backend.**
- `RecurrenceExpander` : branches `ISO_EVEN` / `ISO_ODD`.
- `RecurrenceWeekPatternClassifier` et `RecurrenceWeekPatternMigrationService` : B00-1.
- `SurgeonSchedulePostService::applyWeekPattern()` : un client sans mode qui envoie l'ancre
  2024-01-01 ou 2024-01-08 est relu en ISO. Un poste remis en alternance pourrait ainsi
  redevenir ISO à la prochaine sauvegarde depuis une PWA en cache.

**Frontend.**
- `recurrencePresets.ts` : presets « Semaines ISO paires / impaires ».
- `PostFormDialog.tsx`.
- `PlanningSchedulePage.tsx` : libellés « Semaine N (paire / impaire) », affichage seulement.

**Piège d'une correction manuelle.** Le preset « Une semaine sur deux (à partir de la date de
début) » prend la date de début du poste comme ancre. Pour le poste 19 (début 2026-06-23,
semaine paire), il donnerait la **mauvaise phase**. Une correction à la main dans l'interface
n'est donc pas sûre.

## 6. Correction proposée (D-197, à valider)

1. **Règle.**
   - Une rotation « une semaine sur N » est toujours continue depuis une ancre réelle.
   - Les modes `ISO_EVEN` / `ISO_ODD` ne sont plus ni proposés ni acceptés en écriture.
   - La relecture B00-1 est supprimée : un ancien client sans mode devient `ALTERNATING` avec
     l'ancre qu'il envoie.
   - Le moteur unique `RecurrenceExpander` est conservé. `RecurrenceRule`, `anchorDate` et
     `interval` sont réutilisés.
2. **Postes.** Les 11 postes passent en `ALTERNATING`, `interval` 2, avec une ancre de même
   phase que la rotation réelle de 2026 : lundi 2026-12-14 (ex-impaires, W51) ou lundi
   2026-12-21 (ex-paires, W52). Le changement est fait dans une transaction, verrouillé,
   journalisé (avant → après) et réversible.
3. **Missions.**
   - Commande `app:planning:reconcile-rotation`, en simulation par défaut.
   - `--apply` exige une liste explicite de missions.
   - Déplacement par `MissionPostDeployService::updateSchedule()`, qui contrôle l'éligibilité et
     les verrous D-196 et journalise l'audit, sans notification unitaire. Le lien d'occurrence
     (`schedule_occurrence_date`) est mis à jour en même temps.
   - Échanges et attribution par les services existants.
   - Jamais une mission `SUBMITTED`, `VALIDATED`, `CLOSED`, facturée ou passée.
   - Idempotente (une mission déjà à sa date attendue est ignorée) et réversible (rapport avant
     → après rejouable à l'envers).
4. **Courriels.**
   - Un seul récapitulatif par personne concernée (8 personnes), après correction et
     vérification, par Messenger et Symfony Mailer.
   - Préférences respectées (R-06), clé d'idempotence contre un double envoi, et
     prévisualisation avant envoi.
5. **Tests de non-régression.**
   - Transitions W52 → W01 et W53 → W01, continuité de décembre 2026 à janvier 2027, et
     génération mois par mois.
   - Hebdomadaire et mensuel inchangés.
   - Exceptions, absences, salles libérées et missions publiées préservées.
   - Commande : simulation, application, idempotence et retour arrière.

## 7. Contraintes de déploiement

- **Commit déployable.** Le correctif ne peut être déployé que depuis un commit de
  `origin/main` (procédure §3 et §4.3). `main` a 47 commits d'avance sur la production, dont
  D-196 (BL-060) et D-193 (BL-062), sans migration.
- **Effet de D-196.** D-196 exige l'affiliation au site pour toute affectation. Or, au
  2026-12-17, **aucune instrumentiste n'est affiliée à la Basilique** (BL-003), alors que la
  mission #1195 (18/12, Basilique) est OPEN. BL-003 est donc un prérequis du déploiement.
- **Ordre.**
  1. Sauvegarde.
  2. Déploiement.
  3. Simulation sur la production.
  4. Validation du rapport.
  5. `--apply`.
  6. Vérification.
  7. Prévisualisation des courriels.
  8. Envoi après accord.
- **Rollback.**
  - Code : release précédente via `deploy.sh`.
  - Données : rapport avant → après et `--revert` de la commande.
  - L'ancien code relit correctement les postes `ALTERNATING` (moteur historique).
