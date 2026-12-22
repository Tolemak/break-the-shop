import { useEffect, useState } from "react";
import { initialLang, isLang, MESSAGES, type Lang } from "./i18n.ts";
import { readStored, writeStored } from "./storage.ts";
import { initialTheme, type Theme } from "./theme.ts";
import type { TolemakLangEvent, TolemakThemeEvent } from "./tolemak-bar/tolemak-bar.ts";
import { Shop } from "./Shop.tsx";
import "./App.css";

export const APP_NAME = "break-the-shop";
export const THEME_KEY = `${APP_NAME}.theme`;
export const LANG_KEY = `${APP_NAME}.lang`;

function prefersDark(): boolean {
  return typeof matchMedia === "function" && matchMedia("(prefers-color-scheme: dark)").matches;
}

export function App() {
  const [theme, setTheme] = useState<Theme>(() => initialTheme(readStored(THEME_KEY), prefersDark()));
  const [lang, setLang] = useState<Lang>(() => initialLang(readStored(LANG_KEY), navigator.languages));
  const text = MESSAGES[lang];

  useEffect(() => {
    document.documentElement.dataset.theme = theme;
    writeStored(THEME_KEY, theme);
  }, [theme]);

  useEffect(() => {
    document.documentElement.lang = lang;
    writeStored(LANG_KEY, lang);
  }, [lang]);

  const onBarTheme = (event: TolemakThemeEvent) => {
    event.preventDefault();
    setTheme(event.detail.theme);
  };

  const onBarLang = (event: TolemakLangEvent) => {
    if (isLang(event.detail.lang)) {
      setLang(event.detail.lang);
    }
  };

  return (
    <>
      <Shop lang={lang} />
      <tolemak-bar
        app={APP_NAME}
        langs="pl,en"
        theme-key={THEME_KEY}
        ontolemak-theme={onBarTheme}
        ontolemak-lang={onBarLang}
      >
        <tolemak-field label={text.themeLabel}>{text[theme]}</tolemak-field>
      </tolemak-bar>
    </>
  );
}
