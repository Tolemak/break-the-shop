import { afterEach, describe, expect, it, vi } from "vitest";
import { readStored, writeStored } from "./storage.ts";

describe("storage", () => {
  afterEach(() => {
    vi.restoreAllMocks();
    localStorage.clear();
  });

  it("returns the value written under the requested key", () => {
    writeStored("key", "value");
    writeStored("other", "light");

    expect(readStored("key")).toBe("value");
    expect(readStored("other")).toBe("light");
  });

  it("survives blocked storage", () => {
    vi.spyOn(localStorage, "getItem").mockImplementation(() => {
      throw new Error("blocked");
    });
    vi.spyOn(localStorage, "setItem").mockImplementation(() => {
      throw new Error("blocked");
    });
    expect(() => writeStored("key", "value")).not.toThrow();
    expect(readStored("key")).toBeNull();
  });
});
