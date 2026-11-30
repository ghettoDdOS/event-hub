import "server-only";
import { ApiClientError } from "@eventhub/api-client";
import type { ListCatalogEventsQuery } from "@eventhub/api-client/types";

import { createCatalogListApi } from "../../../shared/api/server";
import { viewPage, type CatalogRead } from "../model/page";
import { catalogHref, parseCatalogQuery } from "../model/query";

export async function loadCatalog(query: ListCatalogEventsQuery | null): Promise<CatalogRead> {
  if (!query) return { kind: "invalid" };
  const compiled = parseCatalogQuery(
    query.locale,
    Object.fromEntries(
      Object.entries(query)
        .filter(([key, value]) => key !== "locale" && key !== "cursor" && value !== undefined)
        .map(([key, value]) => [key, String(value)]),
    ),
  );
  if (!compiled.query) return { kind: "invalid" };
  const search = new URL(
    catalogHref(query.locale, compiled.filters, query.pageSize),
    "https://web.invalid",
  ).search;
  const api = createCatalogListApi();
  try {
    return {
      kind: "ready",
      page: viewPage(await api.listCatalogEvents(query), query.locale, search),
      restarted: false,
    };
  } catch (error) {
    if (
      query.cursor &&
      error instanceof ApiClientError &&
      error.kind === "problem" &&
      error.status === 409 &&
      error.problem?.code === "CATALOG_GENERATION_CHANGED"
    ) {
      try {
        return {
          kind: "ready",
          page: viewPage(
            await api.listCatalogEvents({ ...query, cursor: undefined }),
            query.locale,
            search,
          ),
          restarted: true,
        };
      } catch {
        return { kind: "error" };
      }
    }
    if (error instanceof ApiClientError && error.kind === "problem" && error.status === 400) {
      return { kind: "invalid" };
    }
    return { kind: "error" };
  }
}
