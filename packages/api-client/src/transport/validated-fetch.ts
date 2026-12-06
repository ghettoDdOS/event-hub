import type { ZodType } from "zod";

import type { Transport } from "../generated/.kubb/client";
import { getReadinessStatus503HeadersSchema } from "../generated/schemas/getReadinessSchema";
import { problemSchema } from "../generated/schemas/problemSchema";
import type { BookingPrice, Problem } from "../generated/types";
import { ApiClientError } from "./errors";

export type FetchImplementation = (request: Request) => Promise<Response>;
export type ResponsePolicy = {
  success: ReadonlyMap<number, ZodType | undefined>;
  headers: ZodType;
  problemHeaders?: ZodType;
  conflict?: ZodType<Problem & { currentPrice?: BookingPrice }>;
  rejectSetCookie?: boolean;
  binary?: { mediaType: string };
};
export type TransportOptions = {
  baseURL: string;
  fetch: FetchImplementation;
  credentials: RequestCredentials;
  cookie?: string;
};

/** Dispatches by actual status before the generated union validator can accept a body. */
export function createValidatedTransport(
  options: TransportOptions,
  policy: ResponsePolicy,
): Transport<Request, Response> {
  return async (request) => {
    const target = new URL(request.url);
    if (target.origin !== options.baseURL || target.username || target.password)
      throw new ApiClientError("schema");
    const headers = new Headers(request.headers);
    if (headers.has("cookie")) throw new ApiClientError("schema");
    if (options.cookie) headers.set("cookie", options.cookie);
    const nativeRequest = new Request(target, {
      method: request.method,
      headers,
      body: request.body,
      signal: request.signal,
      credentials: options.credentials,
      redirect: "error",
      cache: "no-store",
    });
    let response: Response;
    try {
      response = await options.fetch(nativeRequest);
    } catch (error) {
      throw new ApiClientError(
        request.signal?.aborted || (error instanceof Error && error.name === "AbortError")
          ? "abort"
          : "network",
      );
    }
    const rawId = response.headers.get("X-Request-ID");
    const requestId = rawId && /^[A-Za-z0-9._-]{1,128}$/.test(rawId) ? rawId : undefined;
    const context = { status: response.status, requestId };
    const violation = () => new ApiClientError("schema", context);
    if (response.redirected || (response.url && new URL(response.url).origin !== options.baseURL))
      throw violation();
    if (policy.rejectSetCookie && response.headers.has("Set-Cookie")) throw violation();
    if (response.status < 200 || (response.status >= 300 && response.status < 400))
      throw violation();
    const success = response.status >= 200 && response.status < 300;
    if (success && !policy.success.has(response.status)) throw violation();
    const responseHeaders = {
      "X-Request-ID": response.headers.get("X-Request-ID") ?? undefined,
      "Cache-Control": response.headers.get("Cache-Control") ?? undefined,
      "Set-Cookie": response.headers.get("Set-Cookie") ?? undefined,
      "X-Robots-Tag": response.headers.get("X-Robots-Tag") ?? undefined,
      "Content-Disposition": response.headers.get("Content-Disposition") ?? undefined,
    };
    if (
      !(
        success ? policy.headers : (policy.problemHeaders ?? getReadinessStatus503HeadersSchema)
      ).safeParse(responseHeaders).success
    )
      throw violation();
    let text: string | undefined;
    let raw: unknown;
    try {
      if (success && policy.binary) {
        const mediaType = response.headers
          .get("Content-Type")
          ?.split(";", 1)[0]
          .trim()
          .toLowerCase();
        if (mediaType !== policy.binary.mediaType) throw violation();
        raw = await response.blob();
      } else {
        text = await response.text();
      }
    } catch (error) {
      if (error instanceof ApiClientError) throw error;
      throw new ApiClientError(
        request.signal?.aborted || (error instanceof Error && error.name === "AbortError")
          ? "abort"
          : "network",
        context,
      );
    }
    const schema = policy.success.get(response.status);
    if (success && !policy.binary && !schema) {
      if (text !== "") throw violation();
    } else if (!success || !policy.binary) {
      const mediaType = response.headers.get("Content-Type")?.split(";", 1)[0].trim().toLowerCase();
      if (mediaType !== (success ? "application/json" : "application/problem+json"))
        throw violation();
      try {
        raw = JSON.parse(text!);
      } catch {
        throw violation();
      }
    }
    if (!success) {
      const problem: ZodType<Problem & { currentPrice?: BookingPrice }> =
        (response.status === 409 ? policy.conflict : undefined) ?? problemSchema;
      const parsed = problem.safeParse(raw);
      if (
        !parsed.success ||
        parsed.data.status !== response.status ||
        parsed.data.requestId !== requestId ||
        (policy.conflict && parsed.data.code === "PRICE_CHANGED" && response.status !== 409)
      )
        throw violation();
      const { type, title, status, code, errors, currentPrice } = parsed.data;
      throw new ApiClientError("problem", {
        ...context,
        problem: { type, title, status, code, errors, requestId: parsed.data.requestId },
        currentPrice,
      });
    }
    const parsed = schema?.safeParse(raw);
    if (parsed && !parsed.success) throw violation();
    return {
      data: parsed?.data,
      status: response.status,
      statusText: response.statusText,
      headers: response.headers,
      contentType: response.headers.get("Content-Type") ?? undefined,
      request: nativeRequest,
      response,
    };
  };
}
