import type en from "../../../shared/i18n/messages/en.json";

export type CatalogMessages = typeof en.Catalog;

export const emptyFilters = {
  q: "",
  cityId: "",
  topicId: "",
  fromDate: "",
  toDate: "",
  onlyAvailable: false,
};

export type CatalogFilters = typeof emptyFilters;
export type FilterOption = { value: string; label: string };
export type RegistrationState = "notOpen" | "open" | "soldOut" | "closed" | "withdrawn";

export type CatalogEntry = {
  id: string;
  href: string;
  title: string;
  startsAt: string;
  timeZone: string;
  city: string;
  topics: readonly string[];
  priceMinor: number;
  availability: RegistrationState;
};

export type CatalogResults =
  | { kind: "ready"; items: readonly CatalogEntry[]; hasNext: boolean }
  | { kind: "pending" }
  | { kind: "error" }
  | { kind: "invalid" };

function venueDay({ startsAt, timeZone }: CatalogEntry) {
  const parts = new Intl.DateTimeFormat("en", {
    timeZone,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(new Date(startsAt));
  const part = (type: string) => parts.find((item) => item.type === type)!.value;
  return `${part("year")}-${part("month")}-${part("day")}`;
}

export function groupByVenueDay(items: readonly CatalogEntry[]) {
  const groups = new Map<string, CatalogEntry[]>();
  for (const item of items) {
    const day = venueDay(item);
    const group = groups.get(day);
    if (group) group.push(item);
    else groups.set(day, [item]);
  }
  return [...groups].sort(([left], [right]) => left.localeCompare(right));
}

export function calendarDate(day: string, locale: string, options: Intl.DateTimeFormatOptions) {
  return new Intl.DateTimeFormat(locale, { ...options, timeZone: "UTC" }).format(
    new Date(`${day}T00:00:00Z`),
  );
}

export function venueTime(startsAt: string, timeZone: string, locale: string) {
  return new Intl.DateTimeFormat(locale, { timeZone, timeStyle: "short", hourCycle: "h23" }).format(
    new Date(startsAt),
  );
}

export function eventPrice(priceMinor: number, locale: string, free: string) {
  return priceMinor === 0
    ? free
    : new Intl.NumberFormat(locale, {
        style: "currency",
        currency: "RUB",
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
      }).format(priceMinor / 100);
}
