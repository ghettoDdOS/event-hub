import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import { z } from "zod";

export const checkSchema = z.object({
  requestId: z
    .string()
    .trim()
    .regex(/^[A-Za-z0-9._-]{1,128}$/, "invalidId"),
});

export type CheckErrorKey =
  | "invalidId"
  | "rejected"
  | "unavailable"
  | "invalidResponse"
  | "cancelled";
export type CheckFeedback = { form: CheckErrorKey; field?: CheckErrorKey };

export function runApiCheck(
  client: EventHubClient,
  payload: z.output<typeof checkSchema>,
  signal?: AbortSignal,
) {
  return client.getReadiness({ headers: { "X-Request-ID": payload.requestId }, signal });
}

export function mapCheckError(error: unknown): CheckFeedback {
  if (!(error instanceof ApiClientError)) return { form: "unavailable" };
  if (error.kind === "abort") return { form: "cancelled" };
  if (error.kind === "schema") return { form: "invalidResponse" };
  if (error.kind !== "problem" || (error.status ?? 500) >= 500) return { form: "unavailable" };
  return {
    form: "rejected",
    ...(error.problem?.errors?.requestId?.length ? { field: "invalidId" as const } : {}),
  };
}
