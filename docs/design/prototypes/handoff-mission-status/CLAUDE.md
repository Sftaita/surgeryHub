# Instructions d'intégration — Statut mission (liste admin)

Tu remplaces la colonne **Statut** de la liste des missions (admin, `react-missions-manager`). Aujourd'hui elle empile jusqu'à 2 pastilles + un cadenas (« Non couverte » + « Encodage : aucun encodage », « Validée » + 🔒…). Elle devient **une seule pastille + une ligne grise optionnelle**.

Source de vérité visuelle : `Statut missions - options.dc.html`, section **2a**. La brancher, pas la redessiner.

---

## 0. Règle numéro un
**Aucune valeur visuelle ne change** : pastille 26px de haut, padding 0 10px, 13px/700, pastille de 7px, légende 12px `--gray-500`, écart 5px. Tu ne modifies que : chemins d'import, l'adaptateur de données (`toStatusInput`), et l'endroit où la cellule est montée.

## 1. Installation
```
src/features/missions/status/   ← copier ./src (sauf example.*)
```
- `mission-status.css` est importé par `MissionStatusCell.tsx`.
- Aucune dépendance. Police Inter.
- Colonne statut : largeur fixe **220px** dans la grille de la ligne.

## 2. Architecture
```
mission (API) ──toStatusInput()──▶ MissionStatusInput ──deriveStatus()──▶ MissionStatus ──▶ <MissionStatusCell/>
                 (à écrire)                           (pur, testé)         {key,label,caption}
```

## 3. L'adaptateur — seul code à écrire
`src/example.toStatusInput.ts` montre la forme ; **les noms de champs API y sont supposés**. Réécris-le avec les vrais champs. Il doit fournir :

| Champ | Sens |
|---|---|
| `published` | `false` tant que la mission est en brouillon |
| `cancelledAt` | date d'annulation, sinon `null` |
| `hasInstrumentiste` | un instrumentiste est assigné |
| `start`, `end` | horaire planifié (ISO) |
| `encoding` | `none` · `draft` (commencé, non soumis) · `submitted` · `validated` |
| `encodingDraftAt`, `submittedAt` | dates d'encodage |
| `locked`, `lockedAt`, `lockedBy` | verrouillage ; `lockedBy` = nom complet du validateur |

## 4. Table des statuts (ordre de priorité figé)

| # | Condition | Pastille | Couleur | Ligne grise | Remplace |
|---|---|---|---|---|---|
| 1 | annulée | Annulée | gris | Annulée le 28/10 | — |
| 2 | non publiée | Brouillon | blanc, bord gris | Non publiée | Brouillon |
| 3 | encodage validé + verrouillé | **Validée** | **vert plein** | Verrouillée le 24/10 · S.F. | Validée + 🔒 fermé |
| 3 | encodage validé, non verrouillé | **Validée** | **vert plein** | Non verrouillée · modifiable | Validée + 🔓 ouvert |
| 4 | encodage soumis | À valider | bleu | Soumise le 23/10 à 21h13 | Soumise |
| 5 | encodage commencé | Encodage en cours | ambre | Brouillon enregistré le 23/10 | Encodage en cours |
| 6 | future, sans instrumentiste | Publiée | bleu | En attente d'un instrumentiste | Publiée |
| 6 | future, avec instrumentiste | Assignée | vert clair | Instrumentiste confirmé | Assignée |
| 7 | commencée/passée, sans instrumentiste | Non couverte | **gris neutre** | Aucun instrumentiste assigné | Non couverte + Encodage : aucun encodage |
| 8 | en cours, rien encodé | En cours | vert clair | *(aucune)* | En cours + Encodage : à encoder |
| 9 | terminée, rien encodé | **À encoder** | **rouge** | Encodage non commencé | Assignée + Encodage : à encoder |

## 5. Les règles à ne pas casser
1. **Une seule pastille par mission.** Jamais de deuxième pastille « Encodage : … » en dessous.
2. **Pas de cadenas.** Le verrouillage s'écrit : « Verrouillée le JJ/MM · Initiales ». **Pas d'heure.**
3. **Rouge = À encoder uniquement.** C'est la seule action urgente. « Non couverte » reste neutre (gris) : ce n'est pas dramatique.
4. **Validée est la seule pastille pleine** (`--green-600`, texte blanc) : elle marque l'état final.
5. **L'encodage prime sur le calendrier.** L'encodage est possible dès le **début** de la mission : une mission en cours avec un brouillon affiche « Encodage en cours », pas « En cours ».
6. **« En cours » n'a pas de ligne grise** (pas de « Encodage possible dès… »).
7. **Côté admin, « Soumise » s'affiche « À valider »** : c'est l'action attendue de l'admin. La date de soumission va dans la ligne grise.
8. **Dates au format belge** : `24/10`, `21h13`. Initiales via `initials()` (« Samy Ftaita » → « S.F. »).
9. **`deriveStatus` reste pur.** Pas de `new Date()` caché ailleurs ; passer `now` en paramètre dans les tests.

## 6. Ne fais pas
- Réordonner les conditions de `deriveStatus`.
- Recolorer « Non couverte » en rouge ou orange.
- Ajouter une icône (cadenas, horloge…) dans la pastille.
- Recalculer le statut côté serveur pour l'occasion : c'est de l'affichage, aucune donnée ne change.

## 7. Checklist de vérification
- [ ] `deriveStatus.test.ts` passe (12 cas).
- [ ] Liste sur un jour passé : aucune ligne n'affiche deux pastilles.
- [ ] Aucun cadenas visible ; les missions verrouillées montrent « Verrouillée le JJ/MM · XX ».
- [ ] Seule « À encoder » est rouge ; « Non couverte » est grise.
- [ ] Une mission du jour avec brouillon d'encodage affiche « Encodage en cours ».
- [ ] « En cours » sans ligne grise.
- [ ] La colonne fait 220px ; légende tronquée par « … » si trop longue, jamais sur 2 lignes.
- [ ] Le filtre « Statut » de la liste utilise les mêmes clés que `MissionStatusKey` (à aligner si besoin).
- [ ] Le tiroir de détail (`handoff-mission-drawer`) : remplacer `.mdw-pill` par `MissionStatusCell` (sans légende) pour garder le même vocabulaire.
