import { listCatalogEventsQuerySchema } from "@eventhub/api-client/schemas";

import type { Locale } from "../../../shared/i18n";
import { emptyFilters, type CatalogFilters } from "./catalog";

export type SearchParams = Record<string, string | string[] | undefined>;

export function catalogHref(locale: Locale, filters: CatalogFilters, pageSize?: number) {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(filters)) {
    if (value) params.set(key, String(value));
  }
  if (pageSize !== undefined && pageSize !== 20) params.set("pageSize", String(pageSize));
  return params.size ? `/${locale}?${params}` : `/${locale}`;
}

export function parseCatalogQuery(locale: Locale, params: SearchParams) {
  const filters = { ...emptyFilters };
  let invalid = false;
  for (const key of ["q", "cityId", "topicId", "fromDate", "toDate"] as const) {
    const value = params[key];
    if (typeof value === "string") filters[key] = value;
    else if (value !== undefined) invalid = true;
  }
  filters.onlyAvailable = params.onlyAvailable === "true";
  const available = params.onlyAvailable;
  if (available !== undefined && available !== "true" && available !== "false") invalid = true;
  const size = params.pageSize;
  if (size !== undefined && (typeof size !== "string" || !/^(?:[1-9][0-9]?|100)$/.test(size))) {
    invalid = true;
  }
  const parsed = listCatalogEventsQuerySchema.safeParse({
    locale,
    q: params.q === undefined ? undefined : filters.q,
    cityId: params.cityId === undefined ? undefined : filters.cityId,
    topicId: params.topicId === undefined ? undefined : filters.topicId,
    fromDate: params.fromDate === undefined ? undefined : filters.fromDate,
    toDate: params.toDate === undefined ? undefined : filters.toDate,
    onlyAvailable: filters.onlyAvailable,
    pageSize: size === undefined ? undefined : Number(size),
  });
  invalid ||=
    !parsed.success ||
    filters.q.includes("\0") ||
    (!!filters.fromDate && !!filters.toDate && filters.fromDate > filters.toDate);
  if (!parsed.success) {
    for (const issue of parsed.error.issues) {
      if (issue.path[0] === "fromDate" || issue.path[0] === "toDate") filters[issue.path[0]] = "";
    }
  }
  return { filters, query: !invalid && parsed.success ? parsed.data : null };
}

export function rawSearch(params: SearchParams) {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    for (const item of Array.isArray(value) ? value : value === undefined ? [] : [value]) {
      query.append(key, item);
    }
  }
  return query.toString();
}
