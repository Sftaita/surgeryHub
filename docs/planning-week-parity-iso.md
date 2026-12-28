# Batch 00 — Récurrences : semaines ISO paires / impaires et alternance stricte

> **Historique — remplacé (2026-12-23).** La parité ISO décrite ici (D-0, B00-1, B00-2, ADR D-195) a été
> **annulée par D-197** (2026-12-17, déployée `v2026.12.20-prod`) : « une semaine sur deux » est une alternance
> continue depuis une date de référence, sans parité ISO. Ce document reste la trace de l'audit du Batch 00.
> Référence : `docs/decisions.md` D-197, `docs/planning-v2-free-posts-spec.md` §17.2.

> **Statut : RÉALISÉ — ADR D-195 (fait foi), PR #105 fusionnée, en production depuis
> `v2026.12.08-prod` (2026-12-08) ; 11 postes classés.** Ce document conserve l'audit de
> préparation ; les écarts entre la préparation et la réalisation sont listés au §0.
>
> *Préparation :*
> Rédigé le 2026-12-07 sur `origin/main` @ `0e5f22f7` (production v2026.12.05-prod).
> Données de production lues **en lecture seule** (`SET SESSION TRANSACTION READ ONLY`, requêtes
> `SELECT` uniquement) le 2026-12-07. Aucune écriture, aucune migration, aucun déploiement.
> Identifiants seulement (aucun nom de personne) dans ce document.
> Chantier indépendant et prioritaire, préalable aux postes libres
> (`docs/planning-v2-free-posts-spec.md`, ADR proposée D-194, décision 0).

---

## 0. Réalisation (2026-12-08)

| Sujet | Préparation (ci-dessous) | Réalisé (D-195) |
|---|---|---|
| Modèle | `weekPattern` nullable, noms indicatifs | `RecurrenceWeekPattern` : `EVERY_WEEK`, `ISO_EVEN`, `ISO_ODD`, `ALTERNATING` ; `NULL` = comportement historique ; `effectiveWeekPattern` exposé par l'API |
| Moteur | `RecurrenceExpander` extrait du générateur | Fait ; test d'architecture : parité ISO et alternance calculées uniquement par `RecurrenceExpander`, anciennes ancres connues uniquement de `RecurrenceWeekPatternClassifier` |
| Hash de preview | inclut `weekPattern` | inclus seulement s'il est non nul (hash des postes non classés inchangé) |
| Poste à ancre non standard | état `AMBIGU` | état `REAL_ALTERNATION`, jamais converti (aucun en production) |
| Libellés | « Semaines paires (ISO) », « Une semaine sur deux, à partir du … » | « Semaines ISO paires / impaires », « Une semaine sur N (depuis le jj/mm/aaaa) », « (à confirmer) » pour un poste non classé ; les numéros de semaine (W01, W03…) ne sont **pas** affichés dans le résumé |
| Commande | vérification / `--apply --post` | + `--revert --post`, `--from` / `--to` ; codes de sortie 0 (rien à faire / fait), 1 (classable ou ignoré), 2 (options invalides) |
| Ancre de repli | recommandée | appliquée : 2027-01-04 (impaires), 2027-01-11 (paires) |

**Production (2026-12-08)** : migration `Version20261207100000` ; postes #10, 11, 12, 13, 16, 17,
19, 23, 25 → `ISO_ODD`, #21 et #24 → `ISO_EVEN` ; dates modifiées seulement à partir du
2027-01-04 ; missions, exceptions, salles libérées et versions inchangées (empreintes) ; planning
de janvier 2027 non généré (action manager). Détail : `docs/production.md` (`v2026.12.08-prod`).

---

## 1. Décision métier validée (2026-12-07)

1. « Semaines paires » et « Semaines impaires » suivent **strictement la numérotation ISO 8601**
   (semaine ISO paire / impaire, année ISO).
2. Trois modes distincts coexistent :
   - **Semaines ISO paires** ;
   - **Semaines ISO impaires** ;
   - **Alternance stricte toutes les N semaines** à partir d'une date de référence.
3. Le passage d'une année de 53 semaines ISO ne provoque **jamais** d'inversion d'un poste
   configuré en parité ISO.
4. La règle s'applique aux postes nominatifs existants et aux futurs postes libres.
5. Aucune conversion arbitraire d'une récurrence ambiguë.

Conséquence assumée de la règle ISO : après une année de 53 semaines, un poste « impair » travaille
deux semaines consécutives (W53 puis W01) et un poste « pair » a un intervalle de trois semaines
(W52 → W02). C'est le comportement voulu.

---

## 2. Constat technique

| Élément | Constat | Référence |
|---|---|---|
| Modèle | `RecurrenceRule` (embeddable) : `frequency` WEEKLY/MONTHLY, `interval`, `weekdays`, `anchorDate`, `monthWeeks`. **Aucune notion de parité ISO.** | `backend/src/Entity/RecurrenceRule.php` |
| Moteur | `weekPhaseMatches()` : nombre de semaines entre le lundi de la date et le lundi de l'ancre, modulo `interval` — alternance stricte | `backend/src/Service/PlanningGeneratorServiceV2.php:855-872` |
| Presets | « Semaines paires » = WEEKLY, interval 2, ancre fixe `2024-01-08` (ISO W02) ; « Semaines impaires » = ancre fixe `2024-01-01` (ISO W01) ; « Une semaine sur deux » = ancre = date de début (repli `2024-01-01` si vide) | `frontend/src/app/features/planning-v2/api/recurrencePresets.ts:33-34,52-70` |
| Lecture inverse | `recurrenceToPreset()` reconnaît un preset pair/impair **uniquement** par la valeur de l'ancre | idem `:73+` |
| Consommateurs de l'expansion | générateur (preview/generate), `SurgeonAbsenceBlockOccurrenceResolver` (salles libérées, neutralisation d'absence), `AbsenceImpactResolver`, `AbsenceImpactReconciliationService` | via `theoreticalOccurrenceDates()` / `isOccurrenceActive()` |

**Défaut** : l'alternance stricte reproduit la parité ISO tant qu'aucune année de 53 semaines n'est
traversée depuis l'ancre (2024 et 2025 en ont 52). 2026 en a 53 : à partir du **lundi 4 janvier
2027** (2027-W01), le preset « paires » tombe sur les semaines ISO impaires et le preset
« impaires » sur les paires. Années ISO de 53 semaines à venir : **2026, 2032, 2037**.

Vérification (moteur actuel vs ISO) :

| Lundi | Semaine ISO | « Impaires » actuel | « Impaires » ISO | « Paires » actuel | « Paires » ISO |
|---|---|---|---|---|---|
| 2026-12-21 | W52 | non | non | oui | oui |
| 2026-12-28 | W53 | oui | oui | non | non |
| 2027-01-04 | W01 | **non** | **oui** | **oui** | **non** |
| 2027-01-11 | W02 | **oui** | **non** | **non** | **oui** |

---

## 3. Audit des récurrences existantes (production, 2026-12-07)

### 3.1 Répartition des postes

| Fréquence | Intervalle | Actifs | Inactifs |
|---|---|---|---|
| WEEKLY | 1 | 11 | 5 |
| WEEKLY | 2 | **8** | 3 |
| MONTHLY | — | 0 | 0 |

### 3.2 Postes toutes les deux semaines (11)

**Toutes** les ancres sont exactement l'une des deux ancres fixes des presets ; aucun poste n'a une
ancre « libre » (date de début) qui signalerait un vrai « une semaine sur deux ».

| Poste | Actif | Chirurgien | Site | Période | Jour | Ancre | Preset présumé | Binôme |
|---|---|---|---|---|---|---|---|---|
| #10 | non (fin 2026-06-30) | #10 | Delta (1) | MATIN | jeu | 2024-01-01 | impaires | — |
| #11 | non (fin 2026-06-30) | #11 | Delta (1) | APRES_MIDI | jeu | 2024-01-01 | impaires | — |
| #12 | oui | #11 | Delta (1) | APRES_MIDI | jeu | 2024-01-01 | impaires | #20 |
| #13 | oui | #10 | Delta (1) | MATIN | jeu | 2024-01-01 | impaires | #20 |
| #16 | non | #26 | Delta (1) | JOURNEE | mar | 2024-01-01 | impaires | — |
| #17 | oui | #9 | Delta (1) | JOURNEE | mar | 2024-01-01 | impaires | #18 |
| #19 | oui | #9 | Delta (1) | JOURNEE | ven | 2024-01-01 | impaires | #19 |
| #21 | oui | #13 | Delta (1) | APRES_MIDI | mar | 2024-01-08 | **paires** | #27 |
| #23 | oui | #10 | Basilique (3) | APRES_MIDI | ven | 2024-01-01 | impaires | — |
| #24 | oui | #10 | Delta (1) | JOURNEE | lun | 2024-01-08 | **paires** | #20 |
| #25 | oui | #10 | Delta (1) | JOURNEE | lun | 2024-01-01 | impaires | #35 |

Remarque : #24 et #25 forment une **paire complémentaire** (même chirurgien, même site, chaque
lundi, binômes différents). Le chirurgien travaille tous les lundis ; seul le binôme alterne.

### 3.3 Impact décembre 2026 – mars 2027 (dates divergentes)

Décembre 2026 : **aucune divergence** (W49–W53 identiques dans les deux lectures).

| Poste | Dates générées à tort par le moteur actuel (jan.–mars 2027) | Dates ISO manquantes |
|---|---|---|
| #12, #13 (jeu, impaires) | 14/01, 28/01, 11/02, 25/02, 11/03, 25/03 | 07/01, 21/01, 04/02, 18/02, 04/03, 18/03 |
| #17 (mar, impaires) | 12/01, 26/01, 09/02, 23/02, 09/03, 23/03 | 05/01, 19/01, 02/02, 16/02, 02/03, 16/03, 30/03 |
| #19 (ven, impaires) | 15/01, 29/01, 12/02, 26/02, 12/03, 26/03 | 08/01, 22/01, 05/02, 19/02, 05/03, 19/03 |
| #21 (mar, paires) | 05/01, 19/01, 02/02, 16/02, 02/03, 16/03, 30/03 | 12/01, 26/01, 09/02, 23/02, 09/03, 23/03 |
| #23 (ven, impaires, Basilique) | 15/01, 29/01, 12/02, 26/02, 12/03, 26/03 | 08/01, 22/01, 05/02, 19/02, 05/03, 19/03 |
| #24 (lun, paires) | 04/01, 18/01, 01/02, 15/02, 01/03, 15/03, 29/03 | 11/01, 25/01, 08/02, 22/02, 08/03, 22/03 |
| #25 (lun, impaires) | 11/01, 25/01, 08/02, 22/02, 08/03, 22/03 | 04/01, 18/01, 01/02, 15/02, 01/03, 15/03, 29/03 |

Paire #24/#25 en lecture ISO : 28/12 (W53) et 04/01 (W01) → deux lundis consécutifs pour le binôme
de #25 ; trois semaines sans lundi pour le binôme de #24 (21/12 → 11/01). Le chirurgien reste
présent chaque lundi.

### 3.4 Données dérivées déjà écrites

| Donnée | Constat | Impact |
|---|---|---|
| Version de planning | Seule la version #21 (groupe 1, **ACTIVE**, décembre 2026) couvre la période ; **aucune version (brouillon ou active) pour janvier–mars 2027** | Aucune mission générée à corriger |
| Missions publiées déc. 2026 | dates conformes aux deux lectures | **Aucune modification** |
| Missions jan.–mars 2027 | 5 missions (OPEN ×2, ASSIGNED ×1, CANCELLED ×2), toutes ad hoc (sans version ni lien de poste) | Non concernées |
| Salles libérées ≥ 28/12/2026 sur ces postes | #29, #30, #31, #42, #44 — toutes en **W53** | Identiques dans les deux lectures |
| Exceptions d'occurrence ≥ 28/12/2026 | #2, #3, #4, #24 (CANCELLED, absence) — toutes en W53 | Identiques |

**Conclusion** : aucune donnée existante n'est fausse aujourd'hui. Le risque est entièrement
**prospectif** : la première génération de janvier 2027 (pas encore faite) produirait des missions
aux mauvaises dates pour les 8 postes actifs, de même que toute salle libérée ou neutralisation
d'absence calculée pour une date ≥ 04/01/2027. **Échéance : le correctif doit être en production
avant la génération du planning de janvier 2027** ; à défaut, ne pas générer janvier, ou corriger les
missions brouillon avant déploiement.

---

## 4. Modèle cible

### 4.1 Nouveau champ explicite

`RecurrenceRule.weekPattern` (colonne `recurrence_week_pattern`, VARCHAR, **nullable**) — noms
indicatifs :

| Valeur | Sens | Champs utilisés |
|---|---|---|
| `EVERY_WEEK` | chaque semaine | `weekdays` |
| `ISO_EVEN` | semaines ISO paires (`(int) date->format('W') % 2 === 0`) | `weekdays` |
| `ISO_ODD` | semaines ISO impaires | `weekdays` |
| `ALTERNATING` | une semaine sur N à partir de `anchorDate` (comportement actuel de `interval ≥ 2`) | `weekdays`, `interval`, `anchorDate` |
| `NULL` | **ancien enregistrement non classé** : interprété exactement comme aujourd'hui (`interval = 1` → chaque semaine ; `interval ≥ 2` → alternance) | — |

- MONTHLY inchangé.
- La semaine ISO se lit avec l'année ISO (`format('o')`/`format('W')`) : le vendredi 1ᵉʳ janvier 2027
  appartient à **2026-W53** (impaire).
- Validation serveur : `ISO_EVEN`/`ISO_ODD` exigent `frequency = WEEKLY` et ignorent
  `interval`/`anchorDate` ; `ALTERNATING` exige `interval ≥ 2`.

### 4.2 Un seul moteur

Le correctif est le premier usage du `RecurrenceExpander` extrait du générateur (spec postes libres
§4.1) : un seul endroit implémente les quatre modes ; générateur, résolveurs d'absence, salles
libérées et futurs postes libres le consomment. Le hash de preview (R-10) inclut `weekPattern`.

### 4.3 API et frontend

- `recurrence.weekPattern` ajouté aux DTO de poste (lecture + écriture), additif.
- Presets : « Toutes les semaines » → `EVERY_WEEK` ; « Semaines paires (ISO) » → `ISO_EVEN` ;
  « Semaines impaires (ISO) » → `ISO_ODD` ; « Une semaine sur deux » → `ALTERNATING`, libellé
  « Une semaine sur deux, à partir du 12/01/2027 » (date de référence visible).
- `recurrenceToPreset()` lit `weekPattern` ; un poste `NULL` à intervalle 2 s'affiche
  « Une semaine sur deux (à confirmer) », jamais « paires/impaires » par déduction de l'ancre.
- Le résumé affiche les numéros de semaine : « Mardi, semaines ISO impaires (W01, W03, …) ».

---

## 5. Stratégie de migration sécurisée

1. **Migration de schéma additive** : colonne nullable, aucune donnée modifiée ; tous les postes
   gardent `NULL` → comportement identique (vérifié par un diff de preview sur copie de production :
   0 ligne différente).
2. **Commande de classification** `app:recurrence:classify-week-pattern` :
   - sans option : **n'écrit rien**, liste chaque poste `interval ≥ 2` et `weekPattern IS NULL`
     avec le mode présumé (ancre `2024-01-01` → `ISO_ODD`, ancre `2024-01-08` → `ISO_EVEN`, toute
     autre ancre → `AMBIGU`, jamais classée), et les dates jan.–mars qui changeraient ;
   - `--apply --post=<id>` (répétable) : classe **uniquement** les postes nommés, dans une
     transaction, journal gouverné (`SurgeonSchedulePostDescriber`), refus si une version DRAFT
     couvre une date future du poste (le brouillon devrait être regénéré) ;
   - jamais de modification de `Mission`, d'exception, de salle libérée.
3. **Confirmation métier poste par poste** des 8 postes actifs (et décision pour les 3 inactifs) :
   la classification par l'ancre est forte (les ancres sont celles des presets) mais l'ancre
   `2024-01-01` est aussi le repli du preset « Une semaine sur deux » sans date de début ; aucun
   poste n'est donc converti sans accord explicite.
4. **Postes ambigus** (aucun aujourd'hui) : restent `NULL` (alternance inchangée), signalés dans
   l'onglet Postes « Récurrence à confirmer ».
5. **Compatibilité de repli (D-187)** : l'ancien code ignore la colonne et recalculerait
   l'alternance depuis l'ancre. Option recommandée lors de `--apply` : réécrire aussi l'ancre au
   lundi de 2027-W01 (impaires) ou 2027-W02 (paires). En mode ISO, l'ancre est sans effet, et un
   ancien code redéployé produirait les bonnes dates jusqu'en 2032-W53. Effet à connaître : l'ancien
   code calculerait mal la semaine 2026-W53, déjà publiée et protégée par R-01.
6. Ordre de déploiement : schéma + code (comportement inchangé) → recette → classification
   confirmée → génération de janvier.

---

## 6. Tests

| # | Test | Niveau |
|---|---|---|
| P1 | `ISO_ODD` / `ISO_EVEN` sur les transitions 2015→2016, 2020→2021, 2026→2027, 2032→2033, 2037→2038 (années de 53 semaines) et 2024→2025, 2025→2026 (52) | unitaire |
| P2 | Dates de fin/début d'année appartenant à l'année ISO voisine (2027-01-01 = 2026-W53 ; 2025-12-29 = 2026-W01 ; 2029-12-31 = 2030-W01) | unitaire |
| P3 | `ALTERNATING` reste strictement alterné à travers W53 (jamais recalé sur l'ISO) ; intervalle 3 | unitaire |
| P4 | `NULL` = comportement actuel à l'identique (caractérisation avant/après extraction) | unitaire |
| P5 | Preview janvier 2027 de chaque poste classé = dates ISO du tableau §3.3 | fonctionnel (base réelle) |
| P6 | Salles libérées et neutralisation d'absence pour une date ≥ 2027 suivent le même mode | fonctionnel |
| P7 | Commande : dry-run sans écriture, `--apply` limité aux postes nommés, refus si brouillon couvrant, idempotence, journal | fonctionnel |
| P8 | Missions publiées (version #21) inchangées après migration et classification (empreinte) | copie de production |
| P9 | Frontend : presets ↔ `weekPattern`, libellé « à confirmer », résumé avec numéros ISO | Vitest |
| P10 | Hash de preview change quand `weekPattern` change | unitaire |

---

## 7. Points restant à valider pour ce lot

- Confirmation poste par poste des 8 postes actifs (§3.2) et sort des 3 inactifs.
- Réécriture de l'ancre lors de la classification (compatibilité de repli, §5.5) : oui / non.
- Calendrier : ce lot doit passer **avant** la génération de janvier 2027.
