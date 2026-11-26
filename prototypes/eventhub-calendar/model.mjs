import { cities, events as fixtures, statuses, topics } from "../eventhub-catalog/events.mjs";
import { calendarPath, fontOptions } from "./themes.mjs";

/**
 * @typedef {Omit<(typeof fixtures)[number], "city" | "topic" | "status"> & {
 *   city: keyof typeof cities,
 *   topic: keyof typeof topics,
 *   status: keyof typeof statuses
 * }} DemoEvent
 */
const events = /** @type {DemoEvent[]} */ (fixtures);

const dateOptions = Array.from(
  { length: 31 },
  (_, index) => `2026-12-${String(index + 1).padStart(2, "0")}`,
);
const keys = ["q", "city", "topic", "from", "to", "seats"];

function readFilters(params) {
  return {
    font: fontOptions.find((id) => id === params.get("font")) ?? "",
    q: (params.get("q") || "").slice(0, 120),
    city: Object.hasOwn(cities, params.get("city")) ? params.get("city") : "",
    topic: Object.hasOwn(topics, params.get("topic")) ? params.get("topic") : "",
    from: dateOptions.includes(params.get("from")) ? params.get("from") : "",
    to: dateOptions.includes(params.get("to")) ? params.get("to") : "",
    seats: params.get("seats") === "1" ? "1" : "",
  };
}

/** @param {ReturnType<typeof readFilters>} filters */
function hasFilters(filters) {
  return keys.some((key) => Boolean(filters[key]));
}

/** @param {import("./themes.mjs").Theme} theme */
function calendarUrl(theme, lang, filters, event = "", anchor = "") {
  const params = new URLSearchParams();
  if (lang === "en") params.set("lang", lang);
  if (filters.font) params.set("font", filters.font);
  for (const key of keys) if (filters[key]) params.set(key, filters[key]);
  if (event) params.set("event", event);
  const query = params.size ? `?${params}` : "";
  return `${calendarPath(theme)}${query}${anchor ? `#${anchor}` : ""}`;
}

function filterEvents(filters) {
  const normalize = (text) => text.toLowerCase().replaceAll("ё", "е").trim();
  const words = normalize(filters.q).split(/\s+/).filter(Boolean);
  return events.filter((event) => {
    const searchable = normalize(
      [
        ...event.title,
        ...event.intro,
        ...event.format,
        ...topics[event.topic],
        ...cities[event.city],
      ].join(" "),
    );
    return (
      (!filters.city || filters.city === event.city) &&
      (!filters.topic || filters.topic === event.topic) &&
      (!filters.from || event.day >= filters.from) &&
      (!filters.to || event.day <= filters.to) &&
      (!filters.seats || event.status === "open") &&
      words.every((word) => searchable.includes(word))
    );
  });
}

/** @param {DemoEvent[]} results */
function groupEvents(results) {
  const days = /** @type {Map<string, DemoEvent[]>} */ (new Map());
  for (const event of results) {
    const day = days.get(event.day);
    if (day) day.push(event);
    else days.set(event.day, [event]);
  }
  return [...days];
}

function formatDate(day, lang, options) {
  return new Intl.DateTimeFormat(lang, { ...options, timeZone: "UTC" }).format(
    new Date(`${day}T12:00:00Z`),
  );
}

function formatPrice(price, lang) {
  if (!price) return lang === "ru" ? "Бесплатно" : "Free";
  return lang === "ru"
    ? `${new Intl.NumberFormat("ru").format(price)}\u00a0₽`
    : `${new Intl.NumberFormat("en").format(price)}\u00a0RUB`;
}

export {
  calendarUrl,
  cities,
  dateOptions,
  events,
  filterEvents,
  formatDate,
  formatPrice,
  groupEvents,
  hasFilters,
  readFilters,
  statuses,
  topics,
};
