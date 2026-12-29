import { describe, expect, it } from "vitest";
import { initialTheme, isTheme } from "./theme.ts";

describe("theme", () => {
  it("prefers the stored theme", () => {
    expect(initialTheme("light", true)).toBe("light");
  });

  it("falls back to the system preference", () => {
    expect(initialTheme(null, true)).toBe("dark");
    expect(initialTheme("sepia", false)).toBe("light");
  });

  it("validates", () => {
    expect(isTheme("dark")).toBe(true);
    expect(isTheme(null)).toBe(false);
  });
});
