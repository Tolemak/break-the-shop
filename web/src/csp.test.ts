import { expect, it } from "vitest";
import config from "../vite.config.ts?raw";

it("when the page is built its policy leaves http requests alone, because Safari upgrades localhost too", () => {
  expect(config).toContain("Content-Security-Policy");
  expect(config).not.toContain("upgrade-insecure-requests");
});
