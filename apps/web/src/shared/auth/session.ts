import "server-only";
import { ApiClientError } from "@eventhub/api-client";
import type { IdentitySession } from "@eventhub/api-client/types";

import { createWebServerApi } from "../api/server";

export async function readAccount(): Promise<IdentitySession["account"] | null> {
  const api = await createWebServerApi();
  if (!api) return null;
  try {
    return (await api.getIdentitySession()).account;
  } catch (error) {
    if (
      error instanceof ApiClientError &&
      error.status === 401 &&
      error.problem?.code === "AUTHENTICATION_REQUIRED"
    )
      return null;
    throw error;
  }
}
