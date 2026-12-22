import { describe, expect, it } from "vitest";
import { initialLang, isLang, LANGS, MESSAGES, otherLang } from "./i18n.ts";

describe("i18n", () => {
  it("prefers the stored language", () => {
    expect(initialLang("en", ["pl-PL"])).toBe("en");
  });

  it("falls back to the browser languages, then Polish", () => {
    expect(initialLang(null, ["de-DE", "en-GB"])).toBe("en");
    expect(initialLang("xx", ["de-DE"])).toBe("pl");
  });

  it("toggles and validates", () => {
    expect(otherLang("pl")).toBe("en");
    expect(otherLang("en")).toBe("pl");
    expect(isLang("pl")).toBe(true);
    expect(isLang("de")).toBe(false);
  });

  it("has the same keys in every language", () => {
    const keys = LANGS.map((lang) => Object.keys(MESSAGES[lang]).toSorted().join());
    expect(new Set(keys).size).toBe(1);
  });
});
