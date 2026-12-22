import type { DetailedHTMLProps, HTMLAttributes } from "react";
import type { TolemakBar, TolemakField, TolemakFieldTone, TolemakLangEvent, TolemakThemeEvent } from "./tolemak-bar.js";

type CustomElementProps<Props, Instance extends HTMLElement> = DetailedHTMLProps<HTMLAttributes<Instance>, Instance> & Props;

/** Props of `<tolemak-bar>`. React 19 passes the `on…` props to addEventListener on custom elements. */
export interface TolemakBarProps {
  app: string;
  home?: string;
  langs?: string;
  "theme-key"?: string;
  static?: boolean;
  "ontolemak-theme"?: (event: TolemakThemeEvent) => void;
  "ontolemak-lang"?: (event: TolemakLangEvent) => void;
}

/** Props of `<tolemak-field>`. */
export interface TolemakFieldProps {
  label: string;
  tone?: TolemakFieldTone;
}

declare module "react" {
  namespace JSX {
    interface IntrinsicElements {
      "tolemak-bar": CustomElementProps<TolemakBarProps, TolemakBar>;
      "tolemak-field": CustomElementProps<TolemakFieldProps, TolemakField>;
    }
  }
}
