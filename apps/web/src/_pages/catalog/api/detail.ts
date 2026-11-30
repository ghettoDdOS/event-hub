import "server-only";
import { ApiClientError } from "@eventhub/api-client";
import { getCatalogEventPathSchema } from "@eventhub/api-client/schemas";
import type { CatalogEventDetails } from "@eventhub/api-client/types";
import { cache } from "react";

import { createCatalogDetailApi } from "../../../shared/api/server";
import type { Locale } from "../../../shared/i18n";
import { isVenueTimeZone } from "../model/page";

type DetailRead =
  | { kind: "full"; event: CatalogEventDetails; noindex: boolean }
  | { kind: "withdrawn" | "missing" | "error" };

export const loadDetail = cache(async (locale: Locale, eventId: string): Promise<DetailRead> => {
  if (!getCatalogEventPathSchema.safeParse({ eventId }).success) return { kind: "missing" };
  try {
    const api = await createCatalogDetailApi();
    const { event, noindex } = await api.getCatalogEvent(eventId, { locale });
    if (event.visibility === "withdrawn") return { kind: "withdrawn" };
    if (!isVenueTimeZone(event.card.availability.timeZone)) return { kind: "error" };
    return { kind: "full", event, noindex };
  } catch (error) {
    if (
      error instanceof ApiClientError &&
      error.kind === "problem" &&
      error.status === 404 &&
      error.problem?.code === "EVENT_NOT_FOUND"
    ) {
      return { kind: "missing" };
    }
    return { kind: "error" };
  }
});
