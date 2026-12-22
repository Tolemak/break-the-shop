import { describe, expect, it } from "vitest";
import { initialTheme, isTheme, otherTheme } from "./theme.ts";

describe("theme", () => {
  it("prefers the stored theme", () => {
    expect(initialTheme("light", true)).toBe("light");
  });

  it("falls back to the system preference", () => {
    expect(initialTheme(null, true)).toBe("dark");
    expect(initialTheme("sepia", false)).toBe("light");
  });

  it("toggles and validates", () => {
    expect(otherTheme("dark")).toBe("light");
    expect(otherTheme("light")).toBe("dark");
    expect(isTheme("dark")).toBe(true);
    expect(isTheme(null)).toBe(false);
  });
});
