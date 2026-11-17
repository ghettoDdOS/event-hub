import { createServerClient, type ClientOptions } from "@eventhub/api-client";

export function createRequestApi({
  baseURL,
  cookieHeader,
  fetch,
}: {
  baseURL: string;
  cookieHeader?: string;
  fetch?: ClientOptions["fetch"];
}) {
  return createServerClient({ baseURL, cookieHeader, fetch });
}
