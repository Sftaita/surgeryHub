import { describe, expect, it } from "vitest";
import type { PlanningAdjustment, PreviewLineV2 } from "./planningV2.types";
import { addLine, confirmChange, discardAdjustment, dropChange, editLine, overlayPending, putBackLine, rebaseAdjustments, removeLine, restoreLine, type AdjustmentMap } from "./constructionAdjustments";

const EMPTY: AdjustmentMap = new Map();
const NAMES = { surgeon: (id: number) => `S${id}`, site: (id: number) => `Site ${id}`, instrumentist: (id: number) => `I${id}` };

function line(overrides: Partial<PreviewLineV2> = {}): PreviewLineV2 {
  return {
    lineKey: "5_2027-01-04", date: "2027-01-04", postId: 5, surgeonId: 1, surgeonName: "S1", missionType: "BLOCK", startTime: "08:00", endTime: "13:00",
    siteId: 1, siteName: "Site 1", instrumentistId: 9, instrumentistName: "I9", status: "COVERED",
    existingMissionId: null, existingInstrumentistId: null, existingInstrumentistName: null, freedFrom: false, ...overrides,
  };
}
const only = (map: AdjustmentMap): PlanningAdjustment => { expect(map.size).toBe(1); return [...map.values()][0]; };

describe("constructionAdjustments — D-198", () => {
  it("cumule plusieurs champs sur une ligne et retient la valeur vue avant chaque changement", () => {
    const l = line();
    let map = editLine(EMPTY, l, { surgeonId: 2 });
    // La ligne affichée porte déjà le changement : la valeur d'origine reste la bonne.
    const shown = line({ surgeonId: 2 });
    map = editLine(map, shown, { siteId: 3 });
    map = editLine(map, { ...shown, siteId: 3 }, { instrumentistId: null });
    expect(only(map)).toEqual({ lineKey: "5_2027-01-04", action: "MODIFY", base: { surgeonId: 1, siteId: 1, instrumentistId: 9 }, changes: { surgeonId: 2, siteId: 3, instrumentistId: null } });
  });

  it("revenir à la valeur d'origine ne laisse aucun ajustement", () => {
    const map = editLine(EMPTY, line(), { startTime: "09:00" });
    expect(editLine(map, line({ startTime: "09:00" }), { startTime: "08:00" }).size).toBe(0);
  });

  it("rétablit les valeurs du poste, y compris quand la modification est déjà enregistrée", () => {
    const initial = { surgeonId: 1, siteId: 1, instrumentistId: 9, startTime: "08:00", endTime: "13:00" };
    expect(restoreLine(editLine(EMPTY, line(), { siteId: 2 }), line({ siteId: 2, initial })).size).toBe(0);
    expect(only(restoreLine(EMPTY, line({ siteId: 2, initial, modified: true })))).toMatchObject({ action: "MODIFY", base: { siteId: 2 }, changes: { siteId: 1 } });
  });

  it("retire puis remet une occurrence ; un ajout jamais enregistré disparaît simplement", () => {
    const removed = removeLine(EMPTY, line());
    expect(only(removed)).toEqual({ lineKey: "5_2027-01-04", action: "REMOVE" });
    expect(putBackLine(removed, line()).size).toBe(0);
    expect(only(putBackLine(EMPTY, line({ removed: true, status: "SKIPPED" })))).toMatchObject({ action: "INCLUDE" });

    const added = addLine(EMPTY, { date: "2027-01-05", siteId: 1, surgeonId: 1, missionType: "BLOCK", startTime: "08:00", endTime: "13:00", instrumentistId: null });
    const addition = line({ lineKey: added.key, manual: true, postId: 0 });
    expect(only(editLine(added.map, addition, { date: "2027-01-06", instrumentistId: 9 }))).toMatchObject({ action: "ADD", values: { date: "2027-01-06", instrumentistId: 9, surgeonId: 1 } });
    expect(removeLine(added.map, addition).size).toBe(0);
    // Déjà enregistré : le serveur doit le retirer.
    expect(only(removeLine(EMPTY, { ...addition, existingMissionId: 12 }))).toMatchObject({ action: "REMOVE" });
  });

  it("donnée changée entre-temps : garder son choix ou reprendre la valeur actuelle", () => {
    const map = editLine(EMPTY, line(), { instrumentistId: 10, startTime: "09:00" });
    expect(only(confirmChange(map, "5_2027-01-04", "instrumentistId", 11))).toMatchObject({ base: { instrumentistId: 11 }, changes: { instrumentistId: 10 } });
    expect(only(dropChange(map, "5_2027-01-04", "instrumentistId"))).toMatchObject({ base: { startTime: "08:00" }, changes: { startTime: "09:00" } });
    expect(discardAdjustment(map, "5_2027-01-04").size).toBe(0);
  });

  it("affiche la saisie sans deviner de statut tant que le serveur n'a pas répondu", () => {
    const map = editLine(EMPTY, line(), { siteId: 2, instrumentistId: null });
    const [shown, other] = overlayPending([line(), line({ lineKey: "6_2027-01-04" })], map, EMPTY, NAMES);
    expect(shown).toMatchObject({ siteName: "Site 2", instrumentistName: null, status: "COVERED", checking: true });
    expect(other.checking).toBeUndefined();
    // Changement abandonné avant la réponse suivante : l'ancienne valeur revient.
    expect(overlayPending([line({ siteId: 2, siteName: "Site 2", instrumentistId: null })], EMPTY, map, NAMES)[0]).toMatchObject({ siteId: 1, siteName: "Site 1", instrumentistId: 9, checking: true });
  });

  it("après un enregistrement, un ajout corrigé entre-temps devient une modification de la mission enregistrée", () => {
    const { map: sent, key } = addLine(EMPTY, { date: "2027-01-04", surgeonId: 1, siteId: 1, instrumentistId: null, startTime: "08:00", endTime: "13:00", missionType: "BLOCK" });
    expect(rebaseAdjustments(sent, sent).size).toBe(0);
    const added = line({ lineKey: key });
    expect(only(rebaseAdjustments(editLine(sent, added, { instrumentistId: 9 }), sent))).toEqual({ lineKey: key, action: "MODIFY", base: { instrumentistId: null }, changes: { instrumentistId: 9 } });
    const moved = [...rebaseAdjustments(editLine(sent, added, { date: "2027-01-05" }), sent).values()];
    expect(moved.map((a) => a.action)).toEqual(["REMOVE", "ADD"]);
    expect(moved[1]).toMatchObject({ values: { date: "2027-01-05", surgeonId: 1 } });
  });

  it("après un enregistrement, une modification annulée entre-temps revient à la valeur d'avant", () => {
    const sent = editLine(EMPTY, line(), { siteId: 2 });
    expect(only(rebaseAdjustments(EMPTY, sent))).toEqual({ lineKey: "5_2027-01-04", action: "MODIFY", base: { siteId: 2 }, changes: { siteId: 1 } });
  });
});
