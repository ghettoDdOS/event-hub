import type { ZodType } from "zod";

import { createClient } from "../generated/.kubb/client";
import { cancelBookingOrder } from "../generated/client/cancelBookingOrder";
import { createBookingOrder } from "../generated/client/createBookingOrder";
import { createParticipantCsvExport } from "../generated/client/createParticipantCsvExport";
import { downloadParticipantCsvExport } from "../generated/client/downloadParticipantCsvExport";
import { getBookingOrder } from "../generated/client/getBookingOrder";
import { getCatalogEvent } from "../generated/client/getCatalogEvent";
import { getCatalogEventAvailability } from "../generated/client/getCatalogEventAvailability";
import { getCsrfContext } from "../generated/client/getCsrfContext";
import { getIdentitySession } from "../generated/client/getIdentitySession";
import { getLiveness } from "../generated/client/getLiveness";
import { getOperationDiagnostics } from "../generated/client/getOperationDiagnostics";
import { getOrderPayment } from "../generated/client/getOrderPayment";
import { getParticipantCsvExport } from "../generated/client/getParticipantCsvExport";
import { getReadiness } from "../generated/client/getReadiness";
import { listCatalogEvents } from "../generated/client/listCatalogEvents";
import { listEventParticipants } from "../generated/client/listEventParticipants";
import { listOwnOrders } from "../generated/client/listOwnOrders";
import { listOwnRegistrations } from "../generated/client/listOwnRegistrations";
import { listWorkspaceEvents } from "../generated/client/listWorkspaceEvents";
import { loginAccount } from "../generated/client/loginAccount";
import { logoutAccount } from "../generated/client/logoutAccount";
import { previewBookingCancellation } from "../generated/client/previewBookingCancellation";
import { registerAccount } from "../generated/client/registerAccount";
import { requestAccountEmailVerification } from "../generated/client/requestAccountEmailVerification";
import { requestPasswordRecovery } from "../generated/client/requestPasswordRecovery";
import { resetAccountPassword } from "../generated/client/resetAccountPassword";
import { retryOriginalOperation } from "../generated/client/retryOriginalOperation";
import { verifyAccountEmail } from "../generated/client/verifyAccountEmail";
import { bookingCancellationPreviewTokenSchema } from "../generated/schemas/bookingCancellationPreviewTokenSchema";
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
  createParticipantCsvExportPathSchema,
  createParticipantCsvExportHeadersSchema,
  createParticipantCsvExportBodySchema,
  createParticipantCsvExportStatus202Schema,
  createParticipantCsvExportStatus202HeadersSchema,
  createParticipantCsvExportStatusDefaultHeadersSchema,
} from "../generated/schemas/createParticipantCsvExportSchema";
import {
  downloadParticipantCsvExportPathSchema,
  downloadParticipantCsvExportStatus200Schema,
  downloadParticipantCsvExportStatus200HeadersSchema,
  downloadParticipantCsvExportStatusDefaultHeadersSchema,
} from "../generated/schemas/downloadParticipantCsvExportSchema";
import {
  getBookingOrderPathSchema,
  getBookingOrderStatus200HeadersSchema,
  getBookingOrderStatus200Schema,
  getBookingOrderStatusDefaultHeadersSchema,
} from "../generated/schemas/getBookingOrderSchema";
import {
  getCatalogEventAvailabilityPathSchema,
  getCatalogEventAvailabilityStatus200HeadersSchema,
  getCatalogEventAvailabilityStatus200Schema,
  getCatalogEventAvailabilityStatusDefaultHeadersSchema,
} from "../generated/schemas/getCatalogEventAvailabilitySchema";
import {
  getCatalogEventPathSchema,
  getCatalogEventQuerySchema,
  getCatalogEventStatus200HeadersSchema,
  getCatalogEventStatus200Schema,
  getCatalogEventStatusDefaultHeadersSchema,
} from "../generated/schemas/getCatalogEventSchema";
import {
  getCsrfContextStatus200Schema,
  getCsrfContextStatus200HeadersSchema,
} from "../generated/schemas/getCsrfContextSchema";
import {
  getIdentitySessionStatus200HeadersSchema,
  getIdentitySessionStatus200Schema,
  getIdentitySessionStatusDefaultHeadersSchema,
} from "../generated/schemas/getIdentitySessionSchema";
import { getLivenessStatus204HeadersSchema } from "../generated/schemas/getLivenessSchema";
import {
  getOperationDiagnosticsPathSchema,
  getOperationDiagnosticsStatus200HeadersSchema,
  getOperationDiagnosticsStatus200Schema,
  getOperationDiagnosticsStatusDefaultHeadersSchema,
} from "../generated/schemas/getOperationDiagnosticsSchema";
import * as orderPayment from "../generated/schemas/getOrderPaymentSchema";
import {
  getParticipantCsvExportPathSchema,
  getParticipantCsvExportStatus200Schema,
  getParticipantCsvExportStatus200HeadersSchema,
  getParticipantCsvExportStatusDefaultHeadersSchema,
} from "../generated/schemas/getParticipantCsvExportSchema";
import {
  getReadinessStatus200Schema,
  getReadinessStatus200HeadersSchema,
} from "../generated/schemas/getReadinessSchema";
import {
  listCatalogEventsQuerySchema,
  listCatalogEventsStatus200HeadersSchema,
  listCatalogEventsStatus200Schema,
  listCatalogEventsStatusDefaultHeadersSchema,
} from "../generated/schemas/listCatalogEventsSchema";
import {
  listEventParticipantsPathSchema,
  listEventParticipantsQuerySchema,
  listEventParticipantsStatus200HeadersSchema,
  listEventParticipantsStatus200Schema,
  listEventParticipantsStatusDefaultHeadersSchema,
} from "../generated/schemas/listEventParticipantsSchema";
import {
  listOwnOrdersQuerySchema,
  listOwnOrdersStatus200HeadersSchema,
  listOwnOrdersStatus200Schema,
  listOwnOrdersStatusDefaultHeadersSchema,
} from "../generated/schemas/listOwnOrdersSchema";
import {
  listOwnRegistrationsQuerySchema,
  listOwnRegistrationsStatus200HeadersSchema,
  listOwnRegistrationsStatus200Schema,
  listOwnRegistrationsStatusDefaultHeadersSchema,
} from "../generated/schemas/listOwnRegistrationsSchema";
import {
  listWorkspaceEventsQuerySchema,
  listWorkspaceEventsStatus200HeadersSchema,
  listWorkspaceEventsStatus200Schema,
  listWorkspaceEventsStatusDefaultHeadersSchema,
} from "../generated/schemas/listWorkspaceEventsSchema";
import {
  loginAccountBodySchema,
  loginAccountHeadersSchema,
  loginAccountStatus200HeadersSchema,
  loginAccountStatus200Schema,
  loginAccountStatusDefaultHeadersSchema,
} from "../generated/schemas/loginAccountSchema";
import {
  logoutAccountHeadersSchema,
  logoutAccountStatus204HeadersSchema,
  logoutAccountStatusDefaultHeadersSchema,
} from "../generated/schemas/logoutAccountSchema";
import {
  previewBookingCancellationBodySchema,
  previewBookingCancellationHeadersSchema,
  previewBookingCancellationPathSchema,
  previewBookingCancellationStatus200HeadersSchema,
  previewBookingCancellationStatus200Schema,
  previewBookingCancellationStatusDefaultHeadersSchema,
} from "../generated/schemas/previewBookingCancellationSchema";
import * as registration from "../generated/schemas/registerAccountSchema";
import * as verificationRequest from "../generated/schemas/requestAccountEmailVerificationSchema";
import * as recovery from "../generated/schemas/requestPasswordRecoverySchema";
import * as reset from "../generated/schemas/resetAccountPasswordSchema";
import {
  retryOriginalOperationHeadersSchema,
  retryOriginalOperationPathSchema,
  retryOriginalOperationStatus202HeadersSchema,
  retryOriginalOperationStatus202Schema,
  retryOriginalOperationStatusDefaultHeadersSchema,
} from "../generated/schemas/retryOriginalOperationSchema";
import * as verification from "../generated/schemas/verifyAccountEmailSchema";
import type {
  BookingAcceptance,
  BookingCancellation,
  BookingCancellationInput,
  BookingCancellationPreview,
  BookingOrder,
  BookingOrderInput,
  CatalogEventPage,
  CsrfContext,
  EmailRequestInput,
  EmailVerificationInput,
  EventParticipantPage,
  GetCatalogEventAvailabilityResponse,
  GetCatalogEventPath,
  GetCatalogEventQuery,
  GetCatalogEventResponse,
  IdentitySession,
  ListCatalogEventsQuery,
  ListEventParticipantsPath,
  ListEventParticipantsQuery,
  ListOwnOrdersQuery,
  ListOwnRegistrationsQuery,
  ListWorkspaceEventsQuery,
  LoginInput,
  OperationDiagnostics,
  OrderPaymentStatus,
  OwnOrderPage,
  OwnRegistrationPage,
  PasswordResetInput,
  Readiness,
  RegistrationInput,
  RetryOriginalOperationResponse,
  WorkspaceEventPage,
} from "../generated/types";
import type { ParticipantCsvExport, CreateParticipantCsvExportBody } from "../generated/types";
import { ApiClientError } from "./errors";
import { createValidatedTransport } from "./validated-fetch";
import type { FetchImplementation, ResponsePolicy, TransportOptions } from "./validated-fetch";

export type ClientOptions = { baseURL: string; fetch?: FetchImplementation; headers?: HeadersInit };
export type ServerClientOptions = ClientOptions & { cookieHeader?: string };
export type CallOptions = { signal?: AbortSignal; headers?: HeadersInit; csrfToken?: string };
export type IdempotentCommandOptions = CallOptions & { csrfToken: string; idempotencyKey: string };
export type BookingCommandOptions = IdempotentCommandOptions;
type IdentityCommandOptions = ReadOptions & { csrfToken: string };
type ReadOptions = Pick<CallOptions, "signal">;
export type EventHubClient = {
  createParticipantCsvExport(
    eventId: ParticipantCsvExport["eventId"],
    input: CreateParticipantCsvExportBody,
    options: BookingCommandOptions,
  ): Promise<ParticipantCsvExport>;
  getParticipantCsvExport(
    eventId: ParticipantCsvExport["eventId"],
    exportId: ParticipantCsvExport["exportId"],
    options?: ReadOptions,
  ): Promise<ParticipantCsvExport>;
  downloadParticipantCsvExport(
    eventId: ParticipantCsvExport["eventId"],
    exportId: ParticipantCsvExport["exportId"],
    options?: ReadOptions,
  ): Promise<Blob>;
  listCatalogEvents(
    query: ListCatalogEventsQuery,
    options?: ReadOptions,
  ): Promise<CatalogEventPage>;
  getCatalogEvent(
    eventId: GetCatalogEventPath["eventId"],
    query: GetCatalogEventQuery,
    options?: ReadOptions,
  ): Promise<{ event: GetCatalogEventResponse; noindex: boolean }>;
  getCatalogEventAvailability(
    eventId: GetCatalogEventPath["eventId"],
    options?: ReadOptions,
  ): Promise<GetCatalogEventAvailabilityResponse>;
  getLiveness(options?: CallOptions): Promise<void>;
  getReadiness(options?: CallOptions): Promise<Readiness>;
  getCsrfContext(options?: CallOptions): Promise<CsrfContext>;
  getIdentitySession(options?: ReadOptions): Promise<IdentitySession>;
  loginAccount(input: LoginInput, options: IdentityCommandOptions): Promise<IdentitySession>;
  logoutAccount(options: IdentityCommandOptions): Promise<void>;
  registerAccount(input: RegistrationInput, options: IdentityCommandOptions): Promise<void>;
  requestAccountEmailVerification(
    input: EmailRequestInput,
    options: IdentityCommandOptions,
  ): Promise<void>;
  requestPasswordRecovery(input: EmailRequestInput, options: IdentityCommandOptions): Promise<void>;
  resetAccountPassword(input: PasswordResetInput, options: IdentityCommandOptions): Promise<void>;
  verifyAccountEmail(input: EmailVerificationInput, options: IdentityCommandOptions): Promise<void>;
  createBookingOrder(
    input: BookingOrderInput,
    options: BookingCommandOptions,
  ): Promise<BookingAcceptance>;
  getBookingOrder(orderId: BookingOrder["orderId"], options?: CallOptions): Promise<BookingOrder>;
  getOrderPayment(
    orderId: BookingOrder["orderId"],
    options?: ReadOptions,
  ): Promise<OrderPaymentStatus>;
  listOwnOrders(query: ListOwnOrdersQuery, options?: ReadOptions): Promise<OwnOrderPage>;
  listOwnRegistrations(
    query: ListOwnRegistrationsQuery,
    options?: ReadOptions,
  ): Promise<OwnRegistrationPage>;
  listWorkspaceEvents(
    query: ListWorkspaceEventsQuery,
    options?: ReadOptions,
  ): Promise<WorkspaceEventPage>;
  listEventParticipants(
    eventId: ListEventParticipantsPath["eventId"],
    query: ListEventParticipantsQuery,
    options?: ReadOptions,
  ): Promise<EventParticipantPage>;
  getOperationDiagnostics(
    operationId: OperationDiagnostics["operationId"],
    options?: CallOptions,
  ): Promise<OperationDiagnostics>;
  retryOriginalOperation(
    operationId: OperationDiagnostics["operationId"],
    options: IdempotentCommandOptions,
  ): Promise<RetryOriginalOperationResponse>;
  cancelBookingOrder(
    orderId: BookingOrder["orderId"],
    input: BookingCancellationInput,
    options: BookingCommandOptions,
  ): Promise<BookingCancellation>;
  previewBookingCancellation(
    orderId: BookingOrder["orderId"],
    input: BookingCancellationInput,
    options: ReadOptions & { csrfToken: string },
  ): Promise<BookingCancellationPreview>;
  confirmBookingCancellation(
    orderId: BookingOrder["orderId"],
    input: BookingCancellationInput,
    options: BookingCommandOptions & { previewToken: BookingCancellationPreview["previewToken"] },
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
  const workspaceHeaders =
    credentials === "include"
      ? listWorkspaceEventsStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : listWorkspaceEventsStatus200HeadersSchema;
  const workspaceProblemHeaders =
    credentials === "include"
      ? listWorkspaceEventsStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : listWorkspaceEventsStatusDefaultHeadersSchema;
  const participantHeaders =
    credentials === "include"
      ? listEventParticipantsStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : listEventParticipantsStatus200HeadersSchema;
  const participantProblemHeaders =
    credentials === "include"
      ? listEventParticipantsStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : listEventParticipantsStatusDefaultHeadersSchema;
  const ownOrdersHeaders =
    credentials === "include"
      ? listOwnOrdersStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : listOwnOrdersStatus200HeadersSchema;
  const ownOrdersProblemHeaders =
    credentials === "include"
      ? listOwnOrdersStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : listOwnOrdersStatusDefaultHeadersSchema;
  const ownRegistrationsHeaders =
    credentials === "include"
      ? listOwnRegistrationsStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : listOwnRegistrationsStatus200HeadersSchema;
  const ownRegistrationsProblemHeaders =
    credentials === "include"
      ? listOwnRegistrationsStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : listOwnRegistrationsStatusDefaultHeadersSchema;
  const retryHeaders =
    credentials === "include"
      ? retryOriginalOperationStatus202HeadersSchema.omit({ "X-Robots-Tag": true })
      : retryOriginalOperationStatus202HeadersSchema;
  const retryProblemHeaders =
    credentials === "include"
      ? retryOriginalOperationStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : retryOriginalOperationStatusDefaultHeadersSchema;
  const cancellationHeaders =
    credentials === "include"
      ? cancelBookingOrderStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : cancelBookingOrderStatus200HeadersSchema;
  const cancellationProblemHeaders =
    credentials === "include"
      ? cancelBookingOrderStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : cancelBookingOrderStatusDefaultHeadersSchema;
  const previewHeaders =
    credentials === "include"
      ? previewBookingCancellationStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
      : previewBookingCancellationStatus200HeadersSchema;
  const previewProblemHeaders =
    credentials === "include"
      ? previewBookingCancellationStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
      : previewBookingCancellationStatusDefaultHeadersSchema;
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
  function identityBody<Input>(
    input: Input,
    options: IdentityCommandOptions,
    schema: ZodType<Input>,
    headerSchema: ZodType<{ "X-CSRF-Token": string }>,
    status: 202 | 204,
    headers: ZodType,
    problemHeaders: ZodType,
  ) {
    const body = schema.safeParse(input);
    const csrf = headerSchema.safeParse({ "X-CSRF-Token": options.csrfToken });
    if (credentials !== "include" || !body.success || !csrf.success)
      throw new ApiClientError("schema");
    return {
      ...call({ success: new Map([[status, undefined]]), headers, problemHeaders }, options),
      body: body.data,
      headers: csrf.data,
    };
  }
  function catalogRead(policy: ResponsePolicy, options?: ReadOptions, anonymous = false) {
    return {
      client: createClient({
        baseURL: url.origin,
        transport: createValidatedTransport(
          anonymous
            ? { ...transportOptions, credentials: "omit", cookie: undefined }
            : transportOptions,
          { rejectSetCookie: true, ...policy },
        ),
      }),
      signal: options?.signal,
    };
  }
  async function submitCancellation(
    orderId: string,
    input: BookingCancellationInput,
    options: BookingCommandOptions,
    token?: BookingCancellationPreview["previewToken"],
  ) {
    const headers = cancelBookingOrderHeadersSchema.safeParse({
      "Idempotency-Key": options.idempotencyKey,
      "X-CSRF-Token": options.csrfToken,
      "Cancellation-Preview": token,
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
    if (result.data.orderId.toLowerCase() !== orderId.toLowerCase())
      throw new ApiClientError("schema");
    return result.data;
  }
  return {
    async createParticipantCsvExport(eventId, input, options) {
      const path = createParticipantCsvExportPathSchema.safeParse({ eventId });
      const body = createParticipantCsvExportBodySchema.safeParse(input);
      const headers = createParticipantCsvExportHeadersSchema.safeParse({
        "Idempotency-Key": options.idempotencyKey,
        "X-CSRF-Token": options.csrfToken,
      });
      if (!path.success || !body.success || !headers.success) throw new ApiClientError("schema");
      const result = await createParticipantCsvExport({
        ...call(
          {
            success: new Map([[202, createParticipantCsvExportStatus202Schema]]),
            headers:
              credentials === "include"
                ? createParticipantCsvExportStatus202HeadersSchema.omit({ "X-Robots-Tag": true })
                : createParticipantCsvExportStatus202HeadersSchema,
            problemHeaders:
              credentials === "include"
                ? createParticipantCsvExportStatusDefaultHeadersSchema.omit({
                    "X-Robots-Tag": true,
                  })
                : createParticipantCsvExportStatusDefaultHeadersSchema,
          },
          options,
        ),
        path: path.data,
        body: body.data,
        headers: headers.data,
      });
      if (result.data.eventId !== eventId || result.data.filterStatus !== body.data.status)
        throw new ApiClientError("schema");
      return result.data;
    },
    async getParticipantCsvExport(eventId, exportId, options) {
      const path = getParticipantCsvExportPathSchema.safeParse({ eventId, exportId });
      if (!path.success) throw new ApiClientError("schema");
      const result = await getParticipantCsvExport({
        ...call(
          {
            success: new Map([[200, getParticipantCsvExportStatus200Schema]]),
            headers:
              credentials === "include"
                ? getParticipantCsvExportStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
                : getParticipantCsvExportStatus200HeadersSchema,
            problemHeaders:
              credentials === "include"
                ? getParticipantCsvExportStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
                : getParticipantCsvExportStatusDefaultHeadersSchema,
          },
          options,
        ),
        path: path.data,
      });
      if (result.data.eventId !== eventId || result.data.exportId !== exportId)
        throw new ApiClientError("schema");
      return result.data;
    },
    async downloadParticipantCsvExport(eventId, exportId, options) {
      const path = downloadParticipantCsvExportPathSchema.safeParse({ eventId, exportId });
      if (!path.success) throw new ApiClientError("schema");
      const result = await downloadParticipantCsvExport({
        ...call(
          {
            success: new Map([[200, downloadParticipantCsvExportStatus200Schema]]),
            headers:
              credentials === "include"
                ? downloadParticipantCsvExportStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
                : downloadParticipantCsvExportStatus200HeadersSchema,
            problemHeaders:
              credentials === "include"
                ? downloadParticipantCsvExportStatusDefaultHeadersSchema.omit({
                    "X-Robots-Tag": true,
                  })
                : downloadParticipantCsvExportStatusDefaultHeadersSchema,
            binary: { mediaType: "text/csv" },
          },
          options,
        ),
        path: path.data,
      });
      return result.data;
    },
    async listCatalogEvents(input, options) {
      const query = listCatalogEventsQuerySchema.safeParse(input);
      if (!query.success) throw new ApiClientError("schema");
      const result = await listCatalogEvents({
        ...catalogRead(
          {
            success: new Map([[200, listCatalogEventsStatus200Schema]]),
            headers: listCatalogEventsStatus200HeadersSchema,
            problemHeaders: listCatalogEventsStatusDefaultHeadersSchema,
          },
          options,
          true,
        ),
        query: query.data,
      });
      return result.data;
    },
    async getCatalogEvent(eventId, input, options) {
      const path = getCatalogEventPathSchema.safeParse({ eventId });
      const query = getCatalogEventQuerySchema.safeParse(input);
      if (!path.success || !query.success) throw new ApiClientError("schema");
      const result = await getCatalogEvent({
        ...catalogRead(
          {
            success: new Map([[200, getCatalogEventStatus200Schema]]),
            headers: getCatalogEventStatus200HeadersSchema,
            problemHeaders: getCatalogEventStatusDefaultHeadersSchema,
            // Symfony can refresh a supplied session; only event data leaves this read.
            rejectSetCookie: !cookie,
          },
          options,
        ),
        path: path.data,
        query: query.data,
      });
      const event = result.data;
      const withdrawn = event.visibility === "withdrawn";
      const noindex = result.response.headers.get("X-Robots-Tag") === "noindex";
      if (
        (withdrawn ? event.eventId : event.card.availability.eventId) !== eventId ||
        (!withdrawn &&
          credentials === "omit" &&
          !cookie &&
          (noindex || event.card.availability.registrationState === "withdrawn"))
      ) {
        throw new ApiClientError("schema");
      }
      return {
        event,
        noindex: noindex || withdrawn || event.card.availability.registrationState === "withdrawn",
      };
    },
    async getCatalogEventAvailability(eventId, options) {
      const path = getCatalogEventAvailabilityPathSchema.safeParse({ eventId });
      if (!path.success) throw new ApiClientError("schema");
      const result = await getCatalogEventAvailability({
        ...catalogRead(
          {
            success: new Map([[200, getCatalogEventAvailabilityStatus200Schema]]),
            headers: getCatalogEventAvailabilityStatus200HeadersSchema,
            problemHeaders: getCatalogEventAvailabilityStatusDefaultHeadersSchema,
          },
          options,
        ),
        path: path.data,
      });
      if (result.data.eventId !== eventId) throw new ApiClientError("schema");
      return result.data;
    },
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
    async getIdentitySession(options) {
      const result = await getIdentitySession(
        call(
          {
            success: new Map([[200, getIdentitySessionStatus200Schema]]),
            headers:
              credentials === "include"
                ? getIdentitySessionStatus200HeadersSchema.omit({ "X-Robots-Tag": true })
                : getIdentitySessionStatus200HeadersSchema,
            problemHeaders:
              credentials === "include"
                ? getIdentitySessionStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true })
                : getIdentitySessionStatusDefaultHeadersSchema,
          },
          options,
        ),
      );
      return result.data;
    },
    async loginAccount(input, options) {
      const headers = loginAccountHeadersSchema.safeParse({ "X-CSRF-Token": options.csrfToken });
      const body = loginAccountBodySchema.safeParse(input);
      if (credentials !== "include" || !headers.success || !body.success)
        throw new ApiClientError("schema");
      const result = await loginAccount({
        ...call(
          {
            success: new Map([[200, loginAccountStatus200Schema]]),
            headers: loginAccountStatus200HeadersSchema.omit({
              "Set-Cookie": true,
              "X-Robots-Tag": true,
            }),
            problemHeaders: loginAccountStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
          },
          options,
        ),
        headers: headers.data,
        body: body.data,
      });
      return result.data;
    },
    async logoutAccount(options) {
      const headers = logoutAccountHeadersSchema.safeParse({ "X-CSRF-Token": options.csrfToken });
      if (credentials !== "include" || !headers.success) throw new ApiClientError("schema");
      await logoutAccount({
        ...call(
          {
            success: new Map([[204, undefined]]),
            headers: logoutAccountStatus204HeadersSchema.omit({
              "Set-Cookie": true,
              "X-Robots-Tag": true,
            }),
            problemHeaders: logoutAccountStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
          },
          options,
        ),
        headers: headers.data,
      });
    },
    async registerAccount(input, options) {
      await registerAccount(
        identityBody(
          input,
          options,
          registration.registerAccountBodySchema,
          registration.registerAccountHeadersSchema,
          202,
          registration.registerAccountStatus202HeadersSchema.omit({ "X-Robots-Tag": true }),
          registration.registerAccountStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
        ),
      );
    },
    async requestAccountEmailVerification(input, options) {
      await requestAccountEmailVerification(
        identityBody(
          input,
          options,
          verificationRequest.requestAccountEmailVerificationBodySchema,
          verificationRequest.requestAccountEmailVerificationHeadersSchema,
          202,
          verificationRequest.requestAccountEmailVerificationStatus202HeadersSchema.omit({
            "X-Robots-Tag": true,
          }),
          verificationRequest.requestAccountEmailVerificationStatusDefaultHeadersSchema.omit({
            "X-Robots-Tag": true,
          }),
        ),
      );
    },
    async requestPasswordRecovery(input, options) {
      await requestPasswordRecovery(
        identityBody(
          input,
          options,
          recovery.requestPasswordRecoveryBodySchema,
          recovery.requestPasswordRecoveryHeadersSchema,
          202,
          recovery.requestPasswordRecoveryStatus202HeadersSchema.omit({ "X-Robots-Tag": true }),
          recovery.requestPasswordRecoveryStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
        ),
      );
    },
    async resetAccountPassword(input, options) {
      await resetAccountPassword(
        identityBody(
          input,
          options,
          reset.resetAccountPasswordBodySchema,
          reset.resetAccountPasswordHeadersSchema,
          204,
          reset.resetAccountPasswordStatus204HeadersSchema.omit({ "X-Robots-Tag": true }),
          reset.resetAccountPasswordStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
        ),
      );
    },
    async verifyAccountEmail(input, options) {
      await verifyAccountEmail(
        identityBody(
          input,
          options,
          verification.verifyAccountEmailBodySchema,
          verification.verifyAccountEmailHeadersSchema,
          204,
          verification.verifyAccountEmailStatus204HeadersSchema.omit({ "X-Robots-Tag": true }),
          verification.verifyAccountEmailStatusDefaultHeadersSchema.omit({ "X-Robots-Tag": true }),
        ),
      );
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
    async listOwnOrders(input, options) {
      const query = listOwnOrdersQuerySchema.safeParse(input);
      if (!query.success) throw new ApiClientError("schema");
      const result = await listOwnOrders({
        ...call(
          {
            success: new Map([[200, listOwnOrdersStatus200Schema]]),
            headers: ownOrdersHeaders,
            problemHeaders: ownOrdersProblemHeaders,
          },
          options,
        ),
        query: query.data,
      });
      return result.data;
    },
    async listOwnRegistrations(input, options) {
      const query = listOwnRegistrationsQuerySchema.safeParse(input);
      if (!query.success) throw new ApiClientError("schema");
      const result = await listOwnRegistrations({
        ...call(
          {
            success: new Map([[200, listOwnRegistrationsStatus200Schema]]),
            headers: ownRegistrationsHeaders,
            problemHeaders: ownRegistrationsProblemHeaders,
          },
          options,
        ),
        query: query.data,
      });
      if (
        result.data.items.some(
          (item) =>
            (item.eventTimeZone !== undefined) !== (query.data.includeVenueTimeZone === true),
        )
      )
        throw new ApiClientError("schema");
      return result.data;
    },
    async listWorkspaceEvents(input, options) {
      const query = listWorkspaceEventsQuerySchema.safeParse(input);
      if (!query.success) throw new ApiClientError("schema");
      const result = await listWorkspaceEvents({
        ...call(
          {
            success: new Map([[200, listWorkspaceEventsStatus200Schema]]),
            headers: workspaceHeaders,
            problemHeaders: workspaceProblemHeaders,
          },
          options,
        ),
        query: query.data,
      });
      return result.data;
    },
    async listEventParticipants(eventId, input, options) {
      const path = listEventParticipantsPathSchema.safeParse({ eventId });
      const query = listEventParticipantsQuerySchema.safeParse(input);
      if (!path.success || !query.success) throw new ApiClientError("schema");
      const result = await listEventParticipants({
        ...call(
          {
            success: new Map([[200, listEventParticipantsStatus200Schema]]),
            headers: participantHeaders,
            problemHeaders: participantProblemHeaders,
          },
          options,
        ),
        path: path.data,
        query: query.data,
      });
      if (result.data.eventId.toLowerCase() !== eventId.toLowerCase())
        throw new ApiClientError("schema");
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
      if (result.data.operationId.toLowerCase() !== operationId.toLowerCase())
        throw new ApiClientError("schema");
      return result.data;
    },
    async getOrderPayment(orderId, options) {
      const path = orderPayment.getOrderPaymentPathSchema.safeParse({ orderId });
      if (!path.success) throw new ApiClientError("schema");
      const headers = orderPayment.getOrderPaymentStatus200HeadersSchema;
      const problemHeaders = orderPayment.getOrderPaymentStatusDefaultHeadersSchema;
      const result = await getOrderPayment({
        ...call(
          {
            success: new Map([[200, orderPayment.getOrderPaymentStatus200Schema]]),
            headers: credentials === "include" ? headers.omit({ "X-Robots-Tag": true }) : headers,
            problemHeaders:
              credentials === "include"
                ? problemHeaders.omit({ "X-Robots-Tag": true })
                : problemHeaders,
          },
          options,
        ),
        path: path.data,
      });
      if (result.data.orderId !== orderId) throw new ApiClientError("schema");
      return result.data;
    },
    async retryOriginalOperation(operationId, options) {
      const path = retryOriginalOperationPathSchema.safeParse({ operationId });
      const headers = retryOriginalOperationHeadersSchema.safeParse({
        "Idempotency-Key": options.idempotencyKey,
        "X-CSRF-Token": options.csrfToken,
      });
      if (!path.success || !headers.success) throw new ApiClientError("schema");
      const result = await retryOriginalOperation({
        ...call(
          {
            success: new Map([[202, retryOriginalOperationStatus202Schema]]),
            headers: retryHeaders,
            problemHeaders: retryProblemHeaders,
          },
          options,
        ),
        headers: headers.data,
        path: path.data,
      });
      if (result.data.operationId.toLowerCase() !== operationId.toLowerCase())
        throw new ApiClientError("schema");
      return result.data;
    },
    cancelBookingOrder(orderId, input, options) {
      return submitCancellation(orderId, input, options);
    },
    async previewBookingCancellation(orderId, input, options) {
      const headers = previewBookingCancellationHeadersSchema.safeParse({
        "X-CSRF-Token": options.csrfToken,
      });
      const path = previewBookingCancellationPathSchema.safeParse({ orderId });
      const body = previewBookingCancellationBodySchema.safeParse(input);
      if (!headers.success || !path.success || !body.success) throw new ApiClientError("schema");
      const result = await previewBookingCancellation({
        ...call(
          {
            success: new Map([[200, previewBookingCancellationStatus200Schema]]),
            headers: previewHeaders,
            problemHeaders: previewProblemHeaders,
          },
          options,
        ),
        headers: headers.data,
        path: path.data,
        body: body.data,
      });
      return result.data;
    },
    async confirmBookingCancellation(orderId, input, options) {
      const token = bookingCancellationPreviewTokenSchema.safeParse(options.previewToken);
      if (!token.success) throw new ApiClientError("schema");
      return submitCancellation(orderId, input, options, token.data);
    },
  };
}

export function createBrowserClient(options: ClientOptions): EventHubClient {
  return configure(options, "include");
}

export function createServerClient(options: ServerClientOptions): EventHubClient {
  return configure(options, "omit", sessionCookie(options.cookieHeader));
}
