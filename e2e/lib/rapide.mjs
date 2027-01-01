/** Suite rapide des PR : un parcours clé par risque majeur, et les anomalies majeures de la recette D-198. */
export const RAPIDE = `A-01 B-01 B-06 C-01 C-08 D-01 D-05 D-06 D-11 E-01 E-10 F-08 G-07 G-08 H-01 H-05 H-06 H-07 I-01 I-02 J-02 J-20 J-23
K-01 K-08 K-09 K-14 K-15 K-16 K-17 L-06 L-22 L-68 L-87 L-92 L-108 L-115 L-119 L-126 M-11 X-01`.split(/\s+/);
/**
 * Défauts connus, suivis au backlog : statut CONNU dans le rapport, sans faire échouer la CI, à deux conditions.
 *  - l'échec est exactement celui attendu (`signature`) : tout autre échec du même scénario est un FAIL, donc une régression ;
 *  - le défaut existe encore : une fois corrigé, le scénario échoue jusqu'au retrait de sa ligne.
 * Dans le scénario, la vérification du défaut vient en dernier, pour que le reste soit toujours contrôlé.
 */
export const CONNUS = {
  "K-22": { ticket: "BL-005", signature: /Trop de tentatives[\s\S]*element\(s\) not found/ },
  "K-28": { ticket: "BL-115", signature: /réinitialiser\|envoyer[\s\S]*element\(s\) not found/ },
  "L-69": { ticket: "BL-134", signature: /déjà \(été \)\?\(prise[\s\S]*element\(s\) not found/ },
  "L-71": { ticket: "BL-136", signature: /toHaveCount[\s\S]*'Prendre la mission'[\s\S]*Received: 1/ },
  "L-112": { ticket: "BL-130", signature: /e-mail du décompte reçu[\s\S]*Received length: 0/ },
  "M-13": { ticket: "BL-142", signature: /message hors connexion affiché[\s\S]*Received: false/ },
  "N-15": { ticket: "BL-142", signature: /avertissement du navigateur[\s\S]*Received: ""/ },
};
/** Seuls scénarios autorisés à ne pas être joués, avec leur suivi. Tout autre NOT RUN, ou scénario absent, fait échouer la recette. */
export const NON_JOUES = { "G-05": "BL-074 (D-194, lots 04 et 05)", "L-125": "BL-083 (push réel : téléphone nécessaire)" };
