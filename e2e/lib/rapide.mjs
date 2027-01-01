/** Suite rapide des PR : un parcours clé par risque majeur, et les anomalies majeures de la recette D-198. */
export const RAPIDE = `A-01 B-01 B-06 C-01 C-08 D-01 D-05 D-06 D-11 E-01 E-10 F-08 G-07 G-08 H-01 H-05 H-06 H-07 I-01 I-02 J-02 J-20 J-23
K-01 K-08 K-09 K-14 K-15 K-16 K-17 L-06 L-22 L-68 L-87 L-92 L-108 L-115 L-119 L-126 M-11 X-01`.split(/\s+/);
/** Défauts connus, suivis au backlog : ils restent FAIL dans le rapport sans faire échouer la CI. Un défaut corrigé fait échouer la CI : retirer sa ligne. */
export const CONNUS = {
  "K-22": "BL-005", "K-28": "BL-115", "L-69": "BL-134", "L-71": "BL-136", "L-112": "BL-130", "M-13": "BL-142", "N-15": "BL-142",
};
