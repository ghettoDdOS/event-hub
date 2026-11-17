// Compile-only consumer uses package exports, without Next.js or app env/auth.
import { createBrowserClient, createServerClient, ApiClientError } from "@eventhub/api-client";
import type { EventHubClient, Readiness } from "@eventhub/api-client";
import { csrfContextSchema } from "@eventhub/api-client/schemas";
import type { CsrfContext } from "@eventhub/api-client/types";

const browser: EventHubClient = createBrowserClient({ baseURL: "https://api.example.test" });
const server = createServerClient({
  baseURL: "http://api:8080",
  cookieHeader: "eventhub_session=request-session",
});
const readiness: Promise<Readiness> = server.getReadiness({ signal: new AbortController().signal });
const csrf: Promise<CsrfContext> = browser.getCsrfContext();
const error: Error = new ApiClientError("schema");
void [readiness, csrf, error, csrfContextSchema];
