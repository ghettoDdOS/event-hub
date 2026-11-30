import { expect, it } from "vitest";

import { catalogHref, parseCatalogQuery } from "../../src/_pages/catalog/model/query";

it("keeps portable criteria and sends inclusive dates as entered", () => {
  const parsed = parseCatalogQuery("ru", {
    q: "ИИ",
    fromDate: "2026-12-01",
    toDate: "2026-12-01",
    onlyAvailable: "true",
    cursor: "stale",
  });
  expect(parsed.query).toMatchObject({
    q: "ИИ",
    locale: "ru",
    fromDate: "2026-12-01",
    toDate: "2026-12-01",
    onlyAvailable: true,
  });
  expect(parsed.query).not.toHaveProperty("cursor");
  expect(catalogHref("en", parsed.filters)).toBe(
    "/en?q=%D0%98%D0%98&fromDate=2026-12-01&toDate=2026-12-01&onlyAvailable=true",
  );
});

it.each([
  { cityId: "bad" },
  { q: ["one", "two"] },
  { fromDate: "2026-12-02", toDate: "2026-12-01" },
  { toDate: "2026-02-30" },
  { onlyAvailable: "1" },
])("rejects invalid criteria without sending them upstream: %j", (params) => {
  expect(parseCatalogQuery("en", params).query).toBeNull();
});
