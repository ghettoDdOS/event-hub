import * as schemas from "@eventhub/api-client/schemas";
import type { CatalogEventAvailability, GetCatalogEventQuery } from "@eventhub/api-client/types";
import { expect, it } from "vitest";

const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";

it("requires an explicit language and bounds the query and continuation", () => {
  expect(schemas.listCatalogEventsQuerySchema).toBeDefined();
  const query = schemas.listCatalogEventsQuerySchema;
  expect(
    query.safeParse({
      locale: "ru",
      q: "доклады",
      fromDate: "2026-11-01",
      toDate: "2026-11-01",
      onlyAvailable: true,
      pageSize: 100,
      cursor: "page.Next~1",
    }).success,
  ).toBe(true);
  for (const invalid of [
    {},
    { locale: "de" },
    { locale: "en", q: "a".repeat(201) },
    { locale: "en", pageSize: 101 },
    { locale: "en", cursor: "a".repeat(2049) },
    { locale: "en", cursor: "not+a+cursor" },
    { locale: "en", fromDate: "2026-02-30" },
  ]) {
    expect(query.safeParse(invalid).success).toBe(false);
  }
});

it("represents a hidden event without returning an accidentally supplied private title", () => {
  const query: GetCatalogEventQuery = { locale: "en" };
  expect(schemas.getCatalogEventQuerySchema.parse(query)).toEqual(query);
  const hidden = { visibility: "withdrawn", eventId };
  expect(schemas.getCatalogEventStatus200Schema.parse(hidden)).toEqual(hidden);
  const parsed = schemas.getCatalogEventStatus200Schema.safeParse({
    ...hidden,
    title: "Unpublished Event",
    cover: { url: "https://example.test/private.webp" },
  });
  if (parsed.success) expect(parsed.data).toEqual(hidden);
  expect(
    schemas.getCatalogEventStatus200Schema.safeParse({ visibility: "full", eventId }).success,
  ).toBe(false);
});

it("keeps venue time and absolute deadlines distinct from the number of available places", () => {
  const available: CatalogEventAvailability = {
    visibility: "full",
    eventId,
    serverNow: "2026-11-24T18:00:00Z",
    timeZone: "Europe/Moscow",
    startsAt: "2026-11-25T18:00:00Z",
    registrationOpensAt: "2026-11-24T17:00:00Z",
    registrationClosesAt: "2026-11-25T17:45:00Z",
    registrationState: "soldOut",
    remainingPlaces: 0,
  };
  const schema = schemas.getCatalogEventAvailabilityStatus200Schema;
  expect(schema.parse(available)).toEqual(available);
  expect(schema.safeParse({ ...available, remainingPlaces: -1 }).success).toBe(false);
  expect(schema.safeParse({ ...available, startsAt: "2026-11-25T18:00:00" }).success).toBe(false);
  expect(schema.safeParse({ visibility: "withdrawn", eventId }).success).toBe(true);
});
