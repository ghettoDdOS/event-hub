import "server-only";
import { ApiClientError } from "@eventhub/api-client";

import { createWebServerApi } from "./server";

export async function readPrivate<T>(
  read: (api: NonNullable<Awaited<ReturnType<typeof createWebServerApi>>>) => Promise<T>,
) {
  const api = await createWebServerApi();
  if (!api) return { kind: "signIn" } as const;
  try {
    return { kind: "ready", data: await read(api) } as const;
  } catch (error) {
    if (!(error instanceof ApiClientError)) throw error;
    switch (error.status) {
      case 400:
        return { kind: "invalidQuery" } as const;
      case 401:
        return { kind: "signIn" } as const;
      case 403:
      case 404:
        return { kind: "denied" } as const;
      default:
        if (
          error.kind === "problem" &&
          error.status !== undefined &&
          error.status >= 500 &&
          error.status < 600 &&
          error.requestId?.length === 32 &&
          !/[^0-9a-f]/.test(error.requestId)
        ) {
          // Keep the diagnostic out of the React Server Components console stream.
          process.stderr.write(
            `${JSON.stringify({
              message: "private_api_read_failed",
              requestId: error.requestId,
              status: error.status,
            })}\n`,
          );
        }
        return { kind: "unavailable" } as const;
    }
  }
}
