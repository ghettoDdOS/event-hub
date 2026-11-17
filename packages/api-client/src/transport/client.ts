import { createClient } from "../generated/.kubb/client";
import { getCsrfContext } from "../generated/client/getCsrfContext";
import { getLiveness } from "../generated/client/getLiveness";
import { getReadiness } from "../generated/client/getReadiness";
import {
  getCsrfContextStatus200Schema,
  getCsrfContextStatus200HeadersSchema,
} from "../generated/schemas/getCsrfContextSchema";
import { getLivenessStatus204HeadersSchema } from "../generated/schemas/getLivenessSchema";
import {
  getReadinessStatus200Schema,
  getReadinessStatus200HeadersSchema,
} from "../generated/schemas/getReadinessSchema";
import type { CsrfContext, Readiness } from "../generated/types";
import { createValidatedTransport } from "./validated-fetch";
import type { FetchImplementation, ResponsePolicy, TransportOptions } from "./validated-fetch";

export type ClientOptions = { baseURL: string; fetch?: FetchImplementation; headers?: HeadersInit };
export type ServerClientOptions = ClientOptions & { cookieHeader?: string };
export type CallOptions = { signal?: AbortSignal; headers?: HeadersInit; csrfToken?: string };
export type EventHubClient = {
  getLiveness(options?: CallOptions): Promise<void>;
  getReadiness(options?: CallOptions): Promise<Readiness>;
  getCsrfContext(options?: CallOptions): Promise<CsrfContext>;
};

function checkedHeaders(input?: HeadersInit): Headers {
  const headers = new Headers(input);
  for (const forbidden of ["cookie", "host", "content-length", "connection", "transfer-encoding"]) {
    if (headers.has(forbidden)) throw new TypeError("Unsafe API request headers");
  }
  return headers;
}

function sessionCookie(header?: string): string | undefined {
  const values = (header ?? "")
    .split(";")
    .map((part) => part.trim())
    .filter((part) => part.split("=", 1)[0] === "eventhub_session");
  if (values.length > 1 || (values[0] && !/^eventhub_session=[!#-+\--:<-\[\]-~]+$/.test(values[0])))
    throw new TypeError("Invalid session cookie");
  return values[0];
}

function configure(
  options: ClientOptions,
  credentials: RequestCredentials,
  cookie?: string,
): EventHubClient {
  const url = new URL(options.baseURL);
  if (
    !["http:", "https:"].includes(url.protocol) ||
    url.username ||
    url.password ||
    url.pathname !== "/" ||
    url.search ||
    url.hash
  ) {
    throw new TypeError("API baseURL must be an HTTP(S) origin");
  }
  const headers = checkedHeaders(options.headers);
  const transportOptions: TransportOptions = {
    baseURL: url.origin,
    fetch: options.fetch ?? ((request) => globalThis.fetch(request)),
    credentials,
    cookie,
  };
  function call(policy: ResponsePolicy, callOptions?: CallOptions) {
    const combined = new Headers(headers);
    checkedHeaders(callOptions?.headers).forEach((value, name) => combined.set(name, value));
    if (callOptions?.csrfToken !== undefined) combined.set("X-CSRF-Token", callOptions.csrfToken);
    return {
      client: createClient({
        baseURL: url.origin,
        headers: Object.fromEntries(combined),
        transport: createValidatedTransport(transportOptions, policy),
      }),
      signal: callOptions?.signal,
    };
  }
  return {
    async getLiveness(options) {
      await getLiveness(
        call(
          { success: new Map([[204, undefined]]), headers: getLivenessStatus204HeadersSchema },
          options,
        ),
      );
    },
    async getReadiness(options) {
      const result = await getReadiness(
        call(
          {
            success: new Map([[200, getReadinessStatus200Schema]]),
            headers: getReadinessStatus200HeadersSchema,
          },
          options,
        ),
      );
      return result.data;
    },
    async getCsrfContext(options) {
      const result = await getCsrfContext(
        call(
          {
            success: new Map([[200, getCsrfContextStatus200Schema]]),
            headers: getCsrfContextStatus200HeadersSchema,
          },
          options,
        ),
      );
      return result.data;
    },
  };
}

export function createBrowserClient(options: ClientOptions): EventHubClient {
  return configure(options, "include");
}

export function createServerClient(options: ServerClientOptions): EventHubClient {
  return configure(options, "omit", sessionCookie(options.cookieHeader));
}
