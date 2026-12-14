# Dossier de modification — Suivi des encodages (admin)

À appliquer par Claude Code sur une intégration **déjà faite** de `handoff-suivi-encodages-admin`.
Trois modifications, toutes validées sur la maquette `Suivi Encodages Admin.dc.html`.

Les fichiers à jour sont dans `fichiers/`, avec la même arborescence que le dossier de handoff.
- Si le code intégré n'a **pas été modifié** depuis le handoff : remplacez les 4 fichiers.
- Si le code **a été adapté** (imports, conventions) : appliquez les changements décrits ci-dessous à la main, sans écraser le reste.

Fichiers touchés : `src/tokens.ts`, `src/MissionDrawer.tsx`, `src/encodings.css`, `DOCUMENTATION.md`.
Aucun autre composant, aucun type de données et aucun callback ne change. `MissionRow` reste identique : `planRange` et `realRange` (format `"08:00 → 18:00"`) suffisent.

---

## M1 — Bloc « Heures » du tiroir : début | durée totale | fin

**Avant** : deux barres de remplissage (Planifié / Réel) avec la plage horaire écrite dedans et le total à droite. L'écart n'était qu'un pourcentage de remplissage.

**Après** : chaque ligne (Planifié, Réel) se lit **DÉBUT | DURÉE TOTALE | FIN**.
- Une ligne de titres « DÉBUT · DURÉE TOTALE · FIN » au-dessus des deux pistes (« TOTAL » sur mobile).
- Début et fin : petites pastilles rectangulaires à gauche et à droite.
- Durée totale : cellule **qui occupe toute la largeur entre le début et la fin**, contenu centré, bordure `1.5px solid currentColor`, icône horloge, texte plus grand. Elle ne doit jamais ressembler à une heure.
- Plus de traits de liaison entre les valeurs.
- Pas d'heures réelles : piste en pointillés « Pas encore d'heures déclarées ».

### Règle de couleur (nouvelle)
Chaque **valeur réelle** a sa propre couleur, comparée au planifié :

| Valeur | Vert (`--green-100` / `--green-800`) | Orange (`--amber-100` / `--amber-700`) |
| --- | --- | --- |
| Début | début ≥ planifié | **début plus tôt** |
| Fin | fin ≤ planifiée | **fin plus tard** |
| Durée totale | total ≤ planifié | **total plus long** |

Les valeurs **planifiées** restent neutres (fond blanc, `--gray-700`).
Commencer plus tard, finir plus tôt ou faire moins d'heures **reste vert**.

En-tête du bloc :
- « Dans le temps planifié » en `--green-700`,
- sinon « Hors planning · début 15 min plus tôt · fin 20 min plus tard · +35 min au total » en `--amber-700` (uniquement les écarts présents).

Légende sous les pistes : pastille verte « conforme au planifié », pastille orange « début plus tôt · fin plus tard · total plus long ».

### Code
- **`tokens.ts`** — ajout de `compareHours(planRange, realRange)` et des types `HourValue` / `HoursComparison`. C'est la **seule** source de la règle : ne pas recalculer les couleurs dans les composants.
- **`MissionDrawer.tsx`** — nouveau sous-composant `Timeline` ; le bloc Heures utilise `compareHours`. Les imports `GAP_FG`, `GAP_BAR`, `GAP_INK` ne sont plus utilisés dans le tiroir (ils restent exportés et servent toujours à la jauge du tableau, `HoursGauge`).
- **`encodings.css`** — nouvelles classes `.sec-tl`, `.sec-tl__row`, `.sec-tl__row--heads`, `.sec-tl__heads`, `.sec-tl__heads-total`, `.sec-tl__track`, `.sec-tl__track--plan`, `.sec-tl__val`, `.sec-tl__val--total`, `.sec-tl__empty`, `.sec-tl__legend` + leurs variantes mobiles (≤ 720px). Les anciennes `.sec-bars`, `.sec-bar__track`, `.sec-bar__fill`, `.sec-bar__text`, `.sec-bar__total` peuvent être supprimées ; garder `.sec-bar__label` (réutilisée pour « Planifié » / « Réel »).

### Valeurs pixel
- Pistes : **34px** (30px mobile), `border-radius:9px` (8px mobile), `padding:0 5px`, `gap:8px`. Planifié : fond `--gray-75`, bordure `--gray-150`. Réel : fond blanc, bordure `--gray-200`.
- Début / fin : **24px** (22px mobile), `padding:0 9px`, `border-radius:7px`, **12.5px / 800** (11.5px mobile), tabulaires.
- Durée totale : `flex:1; min-width:0; justify-content:center`, **28px** (26px mobile), `border-radius:8px` (7px mobile), bordure `1.5px solid currentColor`, horloge 13px, **14px / 800** (12.5px mobile).
- Titres de colonnes : **10.5px / 800**, `letter-spacing:.08em`, `--gray-400` ; « DURÉE TOTALE » en `--gray-600`.
- Légende : **11px / 700** `--gray-500`, pastilles 8×8 `border-radius:3px`, indentée de 72px (0 en mobile).

---

## M2 — Pastilles : jamais de texte sur deux lignes

Les options de filtre, les puces de filtres actifs, les pastilles d'état et le badge « Délégué présent » passaient sur deux lignes quand la place manquait.

**Correctif** — `encodings.css` : `white-space: nowrap` (+ `flex: none`) sur `.sec-pill`, `.sec-chip` et `.sec-fopt`. Si une rangée manque de place, c'est la pastille entière qui passe à la ligne, jamais son texte.

---

## M3 — Documentation

`DOCUMENTATION.md` §8, puce **Heures**, réécrite selon M1. À remplacer telle quelle.

---

## Recette
- [ ] Mission #432 (réel `07:45 → 17:00`, planifié `08:00 → 18:00`) : début **orange**, total `9h15` **vert**, fin **verte**, en-tête « Hors planning · début 15 min plus tôt ».
- [ ] Mission #437 (réel `10:30 → 17:50`, planifié `10:30 → 17:30`) : début vert, fin **orange**, total `7h20` **orange**, en-tête « Hors planning · fin 20 min plus tard · +20 min au total ».
- [ ] Mission #433 (non démarrée) : piste réelle en pointillés « Pas encore d'heures déclarées », en-tête gris.
- [ ] La cellule de durée totale s'étend de l'heure de début à l'heure de fin, sans trait de liaison.
- [ ] On comprend sans légende que la valeur du milieu est la durée (titres de colonnes + forme différente).
- [ ] Aucune pastille (filtres, état, délégué) n'a son texte sur deux lignes, en desktop comme à 390px.
- [ ] À 390px : les pistes tiennent sur la largeur, titres de colonnes en « DÉBUT · TOTAL · FIN ».

Pour les données de démonstration de la recette, mettez à jour `mockData.ts` : #432 `realRange: '07:45 → 17:00'`, `realTotal: '9h15'` ; #437 `realRange: '10:30 → 17:50'`, `realTotal: '7h20'`.
