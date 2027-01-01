import { describe, expect, it } from "vitest";
import { extractErrorV2 } from "./planningV2.api";

const refusal = (violations: unknown[], message = "Validation failed") => ({ response: { status: 422, data: { error: { message, violations } } } });

describe("extractErrorV2 — refus 422", () => {
  it("affiche l'explication du serveur, jamais « Validation failed »", () => {
    expect(extractErrorV2(refusal([{ field: null, message: "La date de conversion ne peut pas être passée." }]))).toBe("La date de conversion ne peut pas être passée.");
  });
  it("recompose une phrase coupée à ses deux-points", () => {
    expect(extractErrorV2(refusal([{ field: "Ce poste est désactivé", message: "réactivez-le avant de le convertir." }]))).toBe("Ce poste est désactivé : réactivez-le avant de le convertir.");
  });
  it("n'affiche pas le nom technique d'un champ et garde le message sans détail", () => {
    expect(extractErrorV2(refusal([{ field: "siteId", message: "Site requis." }]))).toBe("Site requis.");
    expect(extractErrorV2(refusal([], "Refusé."))).toBe("Refusé.");
  });
});
