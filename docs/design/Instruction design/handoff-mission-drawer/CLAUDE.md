# Instructions d'intégration — pour Claude Code (VS Code)

Tu remplaces la **page de détail mission** (admin, `react-missions-manager` → `MissionDetail.tsx`, vue pleine page) par un **tiroir latéral** qui s'ouvre au-dessus de la liste. Ce dossier est une **copie conforme** de la maquette validée `Missions Manager v2.dc.html` : la brancher, pas la redessiner.

---

## 0. Règle numéro un
**Aucune valeur visuelle ne change.** Tailles à la demi-décimale (13.5px, 12.5px, 11.5px), largeur 820px, rayons 14/12/9/7px, durées 340ms / 300ms / 260ms, easing `cubic-bezier(.22,1,.36,1)`. Le style est **le même que le tiroir du Suivi des encodages** (`handoff-suivi-encodages-admin/`) — garde la cohérence entre les deux.

Tu ne modifies que : chemins d'import, branchement des données (hook API), callbacks d'action, et le `StatusPill` (remplace `.mdw-pill` par celui du design system de l'app).

## 1. Installation
```
src/features/missions/drawer/   ← copier ./src (sauf example.*.tsx)
```
- Importer `mission-drawer.css` une fois.
- Aucune dépendance : icônes SVG inline dans `Icon.tsx`.
- Police Inter ; chiffres en `.tabular`.
- Supprimer l'ancienne vue pleine page `MissionDetail.tsx` et le `if (opened) return …` de `MissionsManagerPage.tsx`. Voir `src/example.MissionsManagerPage.tsx`.

## 2. Architecture
```
MissionsManagerPage
├── MissionsTable            ← reste TOUJOURS montée ; ligne ouverte = .is-selected
└── MissionDrawer            ← .mdw-scrim + .mdw-drawer (fixed, 820px)
    ├── en-tête              n°, statut, type · site · jour · horaire, fermer
    ├── personnes            instrumentiste (avatar vert) · chirurgien
    ├── corps (scroll)
    │   ├── HoursCard        Planifié / Réel : DÉBUT | DURÉE TOTALE | FIN
    │   ├── EncodingCard     étapes + accordéon d'interventions
    │   ├── FinanceCard      étapes Calculé/Approuvé/Verrouillé + lignes signées + Total
    │   └── HistoryCard      replié par défaut
    └── pied (fixe)          actions selon l'état
```
Composants **purs** : aucun appel réseau. États internes uniquement d'UI (intervention ouverte, historique ouvert).

## 3. Les règles à ne pas casser

1. **Tiroir, pas page.** La liste reste montée et visible derrière un voile léger (`rgba(11,19,32,.32)`). La ligne ouverte est surlignée (`.is-selected` : fond `--green-50`, barre gauche 3px `--green-600`). Fermeture : croix, `Escape`, clic sur le voile. Pas de modale centrée, pas de navigation de route qui démonte la liste.
2. **Animation d'entrée/sortie** : `transform: translateX(104%) → 0` sur 340ms. Le composant garde la dernière mission en mémoire (`lastRef`) pour que le contenu ne disparaisse pas pendant la sortie — ne pas démonter conditionnellement le tiroir.
3. **Interventions = accordéon VERTICAL exclusif.**
   - Jamais de grille, une seule colonne quelle que soit la largeur.
   - La 1ʳᵉ intervention est ouverte d'office, les autres fermées.
   - Ouvrir une intervention ferme celle qui est ouverte.
   - Changer de mission rouvre la 1ʳᵉ.
   - Hauteur animée via `grid-template-rows: 0fr → 1fr` (300ms), sans mesure JS.
4. **Rester centré sur l'intervention ouverte.** `useFollowScroll` suit la carte **après le commit React** et **pendant toute la transition** (la carte du dessus se referme et décale la cible). Ne pas remplacer par `scrollIntoView` (cassé sur iOS Safari / WebView Android). Ne pas lancer le suivi avant le commit (bug déjà rencontré : la carte finissait 100px au-dessus du viewport).
5. **Historique replié par défaut** (« Voir le détail » / « Masquer »), refermé à chaque changement de mission.
6. **Finance — signe d'AFFICHAGE uniquement.**
   - L'API renvoie des montants positifs : **ne rien changer côté données ni côté API**.
   - Firme : `+ 128,00 €`, en vert (`--green-700`).
   - Instrumentiste : `− 325,00 €`, en rouge (`--red-600`).
   - Total = firme − instrumentiste, dans un badge vert si positif (`--green-50` / `--green-800`), rouge si négatif (`--red-50` / `--red-600`).
   - Toute la logique est dans `format.ts` (`signOf`, `signed`, `balanceOf`). Le signe est `−` (U+2212), pas un tiret.
7. **Heures : chaque valeur réelle a sa couleur.** Début plus tôt, fin plus tard, total plus long → ambre ; sinon vert. Le planifié reste gris. Libellé : « Dépasse le planifié de 1h00 » / « Conforme au planifié ». Format belge `14h00`.
8. **Sections du corps en `flex: none`.** Sans ça, les cartes `overflow:hidden` sont écrasées à 0px dans le conteneur scrollable (bug déjà rencontré).
9. **Boutons du pied en `white-space: nowrap`.** Ils passent à la ligne entiers (`flex-wrap`), jamais leur libellé.

## 4. Actions du pied
| État | Boutons |
| --- | --- |
| Encodage validé | Rouvrir l'encodage (ambre) · Recalculer (neutre) · **Approuver le calcul** (vert, désactivé si `finance.stage !== 1`) |
| À venir / non assignée | Annuler la mission (rouge, contour) |
| Annulée | aucun |

L'état des boutons vient des données, jamais d'un clic optimiste.

## 5. Responsive
- **> 720px** : tiroir de 820px (`min(820px, 100vw)`), liste visible à gauche.
- **≤ 720px** : feuille plein écran. Les lignes financières passent sur 2 lignes (quantité × PU sous la description). Les boutons du pied sont pleine largeur. Safe-area via `env(safe-area-inset-bottom)`.
- **Scroll** : `overscroll-behavior: contain` sur le corps, pour que la liste derrière ne défile pas.
- **`prefers-reduced-motion`** : toutes les transitions sont neutralisées, le suivi de scroll devient instantané.

## 6. Accessibilité
- `role="dialog"`, `aria-modal`, `aria-label="Mission #id"`, et `aria-hidden` quand le tiroir est fermé.
- À l'intégration : ajoute un **piège de focus** et le **retour du focus** sur la ligne d'origine à la fermeture.
- En-têtes d'intervention et d'historique : `<button aria-expanded>`, cible ≥ 48px, anneau de focus vert 3px.

## 7. Checklist de recette
- [ ] Clic sur une ligne : le tiroir glisse depuis la droite, la liste reste visible, la ligne est surlignée.
- [ ] Escape / croix / clic voile : le tiroir ressort, le contenu reste visible pendant l'animation.
- [ ] Intervention 1 ouverte ; clic sur la 2 : la 1 se ferme, la 2 s'ouvre et son en-tête reste visible en haut.
- [ ] Interventions toujours empilées verticalement, même à 1400px.
- [ ] Historique fermé à l'ouverture ; « Voir le détail » le déplie.
- [ ] Mission #1084 : Arthrex `+ 213,00 €` en vert, Françoise Detrembleur `− 325,00 €` en rouge, Total `− 112,00 €` en badge rouge.
- [ ] Aucune donnée envoyée à l'API ne contient de montant négatif.
- [ ] Heures #1084 : 14h00 vert, 5h00 ambre, 19h00 ambre, « Dépasse le planifié de 1h00 ».
- [ ] À 720px : feuille plein écran, aucun scroll horizontal.

Toute divergence volontaire avec la maquette doit être **signalée**, pas appliquée en silence.
