# Tiroir de détail mission — admin Surgery Hub

Remplace la page pleine écran « Mission #… » (Planification / Personnel / Exécution / Calcul financier) par un tiroir latéral de 820px qui glisse au-dessus de la liste des missions. Son style est le même que celui du tiroir du Suivi des encodages.

- **Maquette de référence** : `Missions Manager v2.dc.html` (à la racine du projet).
- **Instructions pour Claude Code** : `CLAUDE.md`. Les 9 règles de la section 3 ne doivent pas être cassées.

## Contenu
| Fichier | Rôle |
| --- | --- |
| `src/MissionDrawer.tsx` | Tiroir + sous-sections (Heures, Encodage, Finance, Historique, pied) |
| `src/useFollowScroll.ts` | Garde l'intervention ouverte visible pendant l'animation (sans `scrollIntoView`) |
| `src/format.ts` | Comparaison des heures, formats `14h00` / `128,00 €`, **signes financiers d'affichage** |
| `src/types.ts` | Contrat de données attendu de l'API (`MissionDetailData`) |
| `src/mockData.ts` | Mission #1084 (validée, avec calcul) et #489 (à venir) |
| `src/mission-drawer.css` | Styles (préfixe `.mdw-`), responsive ≤ 720px |
| `src/Icon.tsx` | Icônes SVG inline |
| `src/example.MissionsManagerPage.tsx` | Exemple de branchement dans la page existante |

## Changements par rapport à l'ancienne page
1. **Mise en page** : un tiroir animé au-dessus de la liste remplace la vue pleine page. Le contexte reste visible.
2. **Heures** : Planification + Exécution fusionnées en une frise **Planifié / Réel** (DÉBUT | DURÉE TOTALE | FIN), avec une couleur par écart.
3. **Encodage** : étapes Brouillon → Soumis → Validé, et interventions en **accordéon vertical exclusif**.
4. **Calcul financier** :
   - le long paragraphe d'aide devient 3 étapes (Calculé → Approuvé → Verrouillé) ;
   - les lignes sont regroupées par bénéficiaire ;
   - firme en `+` vert, instrumentiste en `−` rouge, avec un Total signé. **C'est de l'affichage seulement : l'API ne change pas.**
5. **Historique** : replié par défaut.
6. **Actions** : regroupées dans un pied fixe, selon l'état de la mission.
