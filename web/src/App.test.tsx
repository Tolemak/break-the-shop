import { act } from "react";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { App, LANG_KEY, THEME_KEY } from "./App.tsx";
import { writeStored } from "./storage.ts";

let container: HTMLDivElement;
let root: Root;

function mount(): void {
  container = document.createElement("div");
  document.body.append(container);
  root = createRoot(container);
  act(() => root.render(<App />));
}

function barEvent(type: string, detail: object): CustomEvent {
  const event = new CustomEvent(type, { detail, bubbles: true, cancelable: true });
  const bar = container.querySelector("tolemak-bar");
  act(() => {
    bar?.dispatchEvent(event);
  });
  return event;
}

beforeEach(() => {
  vi.useFakeTimers();
  vi.stubGlobal("IS_REACT_ACT_ENVIRONMENT", true);
});

afterEach(() => {
  vi.useRealTimers();
  act(() => root.unmount());
  container.remove();
  localStorage.clear();
  delete document.documentElement.dataset.theme;
  vi.unstubAllGlobals();
});

describe("App startup when the system prefers dark", () => {
  beforeEach(() => {
    vi.stubGlobal("matchMedia", (query: string) => ({ matches: query === "(prefers-color-scheme: dark)" }));
  });

  it("applies the saved light theme on startup", () => {
    writeStored(THEME_KEY, "light");
    mount();
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("applies the system's dark theme when no theme is saved", () => {
    mount();
    expect(document.documentElement.dataset.theme).toBe("dark");
  });
});

describe("App", () => {
  beforeEach(() => {
    localStorage.setItem(THEME_KEY, "dark");
    localStorage.setItem(LANG_KEY, "pl");
    mount();
  });

  it("toggles the theme from the bar", () => {
    expect(document.documentElement.dataset.theme).toBe("dark");
    barEvent("tolemak-theme", { theme: "light" });
    expect(document.documentElement.dataset.theme).toBe("light");
    expect(localStorage.getItem(THEME_KEY)).toBe("light");
  });

  it("switches the language from the bar", () => {
    barEvent("tolemak-lang", { lang: "en" });
    expect(document.documentElement.lang).toBe("en");
    expect(container.querySelector("h1")?.textContent).toBe("Break the shop");
    expect(localStorage.getItem(LANG_KEY)).toBe("en");
  });

  it("follows the status bar events", () => {
    const themeEvent = barEvent("tolemak-theme", { theme: "light" });
    expect(themeEvent.defaultPrevented).toBe(true);
    expect(document.documentElement.dataset.theme).toBe("light");
    barEvent("tolemak-lang", { lang: "en" });
    expect(document.documentElement.lang).toBe("en");
    barEvent("tolemak-lang", { lang: "de" });
    expect(document.documentElement.lang).toBe("en");
  });
});
