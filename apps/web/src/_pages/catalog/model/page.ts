import type { CatalogEventPage } from "@eventhub/api-client/types";

import type { Locale } from "../../../shared/i18n";
import type { CatalogEntry, FilterOption } from "./catalog";

export type CatalogOptions = {
  nextCursor: string | null;
  cities: FilterOption[];
  topics: FilterOption[];
};
export type CatalogPageData = CatalogOptions & { items: CatalogEntry[] };

export type CatalogRead =
  | { kind: "ready"; page: CatalogPageData; restarted: boolean }
  | { kind: "invalid" | "error" };

export function mergeOptions(left: FilterOption[], right: FilterOption[], locale: Locale) {
  return [...new Map([...left, ...right].map((option) => [option.value, option])).values()].sort(
    (first, second) => first.label.localeCompare(second.label, locale),
  );
}

export function viewPage(page: CatalogEventPage, locale: Locale, search: string): CatalogPageData {
  return {
    nextCursor: page.nextCursor,
    items: page.items.map((item) => {
      const { eventId, startsAt, timeZone, registrationState } = item.availability;
      // The contract's zone is a string; reject invalid values before calling Intl in the UI.
      if (!isVenueTimeZone(timeZone) || registrationState === "withdrawn") {
        throw new TypeError("Invalid public event");
      }
      return {
        id: eventId,
        title: item.title,
        href: `/${locale}/events/${eventId}${search}`,
        startsAt,
        timeZone,
        city: item.city.name,
        topics: item.topics.map(({ name }) => name),
        priceMinor: item.priceMinor,
        availability: registrationState,
      };
    }),
    cities: mergeOptions(
      [],
      page.items.map(({ city }) => ({ value: city.id, label: city.name })),
      locale,
    ),
    topics: mergeOptions(
      [],
      page.items.flatMap(({ topics }) =>
        topics.map(({ id, name }) => ({ value: id, label: name })),
      ),
      locale,
    ),
  };
}

export function isVenueTimeZone(timeZone: string) {
  try {
    new Intl.DateTimeFormat("en", { timeZone });
    return true;
  } catch {
    return false;
  }
}
