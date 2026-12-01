import { expect, it } from "vitest";

import { bookingReturnHref } from "../../src/shared/i18n/booking-return";

const id = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";

it.each([
  `/ru/events/${id}`,
  `/ru/events/${id}/book/self`,
  `/ru/events/${id}/book/group`,
  `/ru/orders/${id}`,
])("keeps a known destination in the selected locale: %s", (path) =>
  expect(bookingReturnHref(path, "en")).toBe(path.replace("/ru/", "/en/")),
);

it.each([
  undefined,
  `//example.test/ru/orders/${id}`,
  `https://example.test/ru/orders/${id}`,
  `/ru//orders/${id}`,
  `/ru/events/../orders/${id}`,
  `/ru/orders/${id}?next=/`,
  `/ru/orders/${id}#token`,
  `/ru/orders/${id}%0a`,
  `/ru\\orders\\${id}`,
  `/ru/technical`,
  `/ja/orders/${id}`,
])("falls back to the localized catalog for %s", (path) => {
  expect(bookingReturnHref(path, "en")).toBe("/en");
});
