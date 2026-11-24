import { createClient } from "../generated/.kubb/client";
import { cancelBookingOrder } from "../generated/client/cancelBookingOrder";
import { createBookingOrder } from "../generated/client/createBookingOrder";
import { getBookingOrder } from "../generated/client/getBookingOrder";
import { getCsrfContext } from "../generated/client/getCsrfContext";
import { getLiveness } from "../generated/client/getLiveness";
import { getOperationDiagnostics } from "../generated/client/getOperationDiagnostics";
import { getReadiness } from "../generated/client/getReadiness";
import {
  cancelBookingOrderBodySchema,
  cancelBookingOrderHeadersSchema,
  cancelBookingOrderPathSchema,
  cancelBookingOrderStatus200HeadersSchema,
  cancelBookingOrderStatus200Schema,
  cancelBookingOrderStatusDefaultHeadersSchema,
} from "../generated/schemas/cancelBookingOrderSchema";
import {
  createBookingOrderBodySchema,
  createBookingOrderHeadersSchema,
  createBookingOrderStatus201HeadersSchema,
  createBookingOrderStatus201Schema,
  createBookingOrderStatus409Schema,
  createBookingOrderStatusDefaultHeadersSchema,
} from "../generated/schemas/createBookingOrderSchema";
import {
  getBookingOrderPathSchema,
  getBookingOrderStatus200HeadersSchema,
  getBookingOrderStatus200Schema,
  getBookingOrderStatusDefaultHeadersSchema,
} from "../generated/schemas/getBookingOrderSchema";
import {
  getCsrfContextStatus200Schema,
  getCsrfContextStatus200HeadersSchema,
} from "../generated/schemas/getCsrfContextSchema";
import { getLivenessStatus204HeadersSchema } from "../generated/schemas/getLivenessSchema";
import {
  getOperationDiagnosticsPathSchema,
  getOperationDiagnosticsStatus200HeadersSchema,
  getOperationDiagnosticsStatus200Schema,
  getOperationDiagnosticsStatusDefaultHeadersSchema,
} from "../generated/schemas/getOperationDiagnosticsSchema";
import {
  getReadinessStatus200Schema,
  getReadinessStatus200HeadersSchema,
} from "../generated/schemas/getReadinessSchema";
import type {
  BookingAcceptance,
  BookingCancellation,
  BookingCancellationInput,
  BookingOrder,
  BookingOrderInput,
  CsrfContext,
  OperationDiagnostics,
  Readiness,
} from "../generated/types";
import { ApiClientError } from "./errors";
import { createValidatedTransport } from "./validated-fetch";
import type { FetchImplementation, ResponsePolicy, TransportOptions } from "./validated-fetch";

export type ClientOptions = { baseURL: string; fetch?: FetchImplementation; headers?: HeadersInit };
export type ServerClientOptions = ClientOptions & { cookieHeader?: string };
export type CallOptions = { signal?: AbortSignal; headers?: HeadersInit; csrfToken?: string };
export type BookingCommandOptions = CallOptions & { csrfToken: string; idempotencyKey: string };
export type EventHubClient = {
  getLiveness(options?: CallOptions): Promise<void>;
  getReadiness(options?: CallOptions): Promise<Readiness>;
  getCsrfContext(options?: CallOptions): Promise<CsrfContext>;
  createBookingOrder(
    input: BookingOrderInput,
    options: BookingCommandOptions,
  ): Promise<BookingAcceptance>;
  getBookingOrder(orderId: BookingOrder["orderId"], options?: CallOptions): Promise<BookingOrder>;
  getOperationDiagnostics(
    operationId: OperationDiagnostics["operationId"],
    options?: CallOptions,
  ): Promise<OperationDiagnostics>;
  cancelBookingOrder(
    orderId: BookingOrder["orderId"],
    input: BookingCancellationInput,
    options: BookingCommandOptions,
  ): Promise<BookingCancellation>;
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
  if (values.length > 1 || (values[0] && !/^eventhub_session=[!#-+\--:<-[\]-~]+$/.test(values[0])))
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
  // The server must send noindex, but it is not exposed to cross-origin browser JS.
  const bookingCreateHeaders =
    credentials === "include"
      ? createBookingOrderStatus201HeadersSchema.omit({ "X-Robots-Tag": true })
      : createBookingOrderStatus201HeadersSchema;
  const bookingReadHeaders =
    credentials === "include"
      ? getBookingOrderStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : getBookingOrderStatus200HeadersSchema;
  const bookingCreateProblemHeaders =
    credentials === "include"
      ? createBookingOrderStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : createBookingOrderStatusDefaultHeadersSchema;
  const bookingReadProblemHeaders =
    credentials === "include"
      ? getBookingOrderStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : getBookingOrderStatusDefaultHeadersSchema;
  const operationHeaders =
    credentials === "include"
      ? getOperationDiagnosticsStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : getOperationDiagnosticsStatus200HeadersSchema;
  const operationProblemHeaders =
    credentials === "include"
      ? getOperationDiagnosticsStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : getOperationDiagnosticsStatusDefaultHeadersSchema;
  const cancellationHeaders =
    credentials === "include"
      ? cancelBookingOrderStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : cancelBookingOrderStatus200HeadersSchema;
  const cancellationProblemHeaders =
    credentials === "include"
      ? cancelBookingOrderStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : cancelBookingOrderStatusDefaultHeadersSchema;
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
    async createBookingOrder(input, options) {
      const headers = createBookingOrderHeadersSchema.safeParse({
        "Idempotency-Key": options.idempotencyKey,
        "X-CSRF-Token": options.csrfToken,
      });
      const body = createBookingOrderBodySchema.safeParse(input);
      if (!headers.success || !body.success) throw new ApiClientError("schema");
      const result = await createBookingOrder({
        ...call(
          {
            success: new Map([[201, createBookingOrderStatus201Schema]]),
            headers: bookingCreateHeaders,
            problemHeaders: bookingCreateProblemHeaders,
            conflict: createBookingOrderStatus409Schema,
          },
          options,
        ),
        headers: headers.data,
        body: body.data,
      });
      return result.data;
    },
    async getBookingOrder(orderId, options) {
      const path = getBookingOrderPathSchema.safeParse({ orderId });
      if (!path.success) throw new ApiClientError("schema");
      const result = await getBookingOrder({
        ...call(
          {
            success: new Map([[200, getBookingOrderStatus200Schema]]),
            headers: bookingReadHeaders,
            problemHeaders: bookingReadProblemHeaders,
          },
          options,
        ),
        path: path.data,
      });
      return result.data;
    },
    async getOperationDiagnostics(operationId, options) {
      const path = getOperationDiagnosticsPathSchema.safeParse({ operationId });
      if (!path.success) throw new ApiClientError("schema");
      const result = await getOperationDiagnostics({
        ...call(
          {
            success: new Map([[200, getOperationDiagnosticsStatus200Schema]]),
            headers: operationHeaders,
            problemHeaders: operationProblemHeaders,
          },
          options,
        ),
        path: path.data,
      });
      return result.data;
    },
    async cancelBookingOrder(orderId, input, options) {
      const headers = cancelBookingOrderHeadersSchema.safeParse({
        "Idempotency-Key": options.idempotencyKey,
        "X-CSRF-Token": options.csrfToken,
      });
      const path = cancelBookingOrderPathSchema.safeParse({ orderId });
      const body = cancelBookingOrderBodySchema.safeParse(input);
      if (!headers.success || !path.success || !body.success) throw new ApiClientError("schema");
      const result = await cancelBookingOrder({
        ...call(
          {
            success: new Map([[200, cancelBookingOrderStatus200Schema]]),
            headers: cancellationHeaders,
            problemHeaders: cancellationProblemHeaders,
          },
          options,
        ),
        headers: headers.data,
        path: path.data,
        body: body.data,
      });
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
