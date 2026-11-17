import "server-only";
import { ApiClientError } from "@eventhub/api-client";

import { createWebServerApi } from "../../../shared/api/server";

export async function readServerContext(): Promise<"guest" | "available" | "unavailable"> {
  try {
    const client = await createWebServerApi();
    if (!client) return "guest";
    // The contract exposes CSRF context, not an authenticated identity.
    // Keep the token in this request; never serialize it to the page or a client component.
    await client.getCsrfContext();
    return "available";
  } catch (error) {
    if (error instanceof ApiClientError || error instanceof TypeError) return "unavailable";
    throw error;
  }
}
