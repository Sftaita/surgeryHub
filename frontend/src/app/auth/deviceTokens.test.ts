import { beforeEach, describe, expect, it, vi } from "vitest";
import { readDeviceTokens, rememberDeviceToken } from "./deviceTokens";

describe("deviceTokens (D-199)", () => {
  beforeEach(() => localStorage.clear());

  it("garde les cinq derniers, le plus récent en tête", () => {
    for (let i = 1; i <= 7; i++) rememberDeviceToken(`t${i}`);
    expect(readDeviceTokens()).toEqual(["t7", "t6", "t5", "t4", "t3"]);
  });

  it("ignore une valeur absente ou un stockage illisible", () => {
    rememberDeviceToken(undefined);
    expect(readDeviceTokens()).toEqual([]);
    localStorage.setItem("surgicalhub.devices.v1", "{illisible");
    expect(readDeviceTokens()).toEqual([]);
  });

  it("n'empêche jamais la connexion si le stockage est refusé", () => {
    const spy = vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => { throw new Error("quota"); });
    expect(() => rememberDeviceToken("t")).not.toThrow();
    spy.mockRestore();
  });
});
