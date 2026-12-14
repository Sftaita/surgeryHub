# Statut mission — liste admin

Une pastille unique par mission + une ligne grise d'information, au lieu de 2 pastilles + cadenas.

- `src/deriveStatus.ts` — règle métier pure (mission → statut)
- `src/MissionStatusCell.tsx` + `mission-status.css` — rendu
- `src/deriveStatus.test.ts` — 12 cas (Vitest)
- `src/example.*` — adaptateur API et ligne d'exemple (à adapter, ne pas copier tel quel)

Instructions complètes : **CLAUDE.md**. Maquette : `Statut missions - options.dc.html` § 2a.
