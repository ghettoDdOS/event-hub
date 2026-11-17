import { expect, it } from "vitest";

import { languageHref } from "../../src/shared/i18n";

it("preserves a nested path and repeated, encoded query values", () => {
  expect(languageHref("/ru/technical", "en", "tag=a&tag=b&q=%D1%82%D0%B5%D1%81%D1%82")).toBe(
    "/en/technical?tag=a&tag=b&q=%D1%82%D0%B5%D1%81%D1%82",
  );
});
it("replaces only the locale segment and omits an empty query", () => {
  expect(languageHref("/en", "ru", "")).toBe("/ru");
  expect(languageHref("/en/technical", "ru", "")).toBe("/ru/technical");
});
