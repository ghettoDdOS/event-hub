"use server";

import { listCatalogEventsQuerySchema } from "@eventhub/api-client/schemas";
import type { ListCatalogEventsQuery } from "@eventhub/api-client/types";

import { loadCatalog } from "./list";

export async function readCatalogPage(input: ListCatalogEventsQuery) {
  const checked = listCatalogEventsQuerySchema.safeParse(input);
  return loadCatalog(checked.success ? checked.data : null);
}
