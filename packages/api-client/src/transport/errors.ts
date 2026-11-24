import type { BookingPrice } from "../generated/types/BookingPrice";
import type { Problem } from "../generated/types/Problem";

export type ApiErrorKind = "problem" | "network" | "abort" | "schema";
export type PublicProblem = Pick<
  Problem,
  "type" | "title" | "status" | "code" | "requestId" | "errors"
>;

/** Safe diagnostics only: no raw response, request, cause, URL, or body. */
export class ApiClientError extends Error {
  readonly kind: ApiErrorKind;
  readonly status?: number;
  readonly requestId?: string;
  readonly problem?: PublicProblem;
  declare readonly currentPrice?: BookingPrice;

  constructor(
    kind: ApiErrorKind,
    context: {
      status?: number;
      requestId?: string;
      problem?: PublicProblem;
      currentPrice?: BookingPrice;
    } = {},
  ) {
    super(`API ${kind} error`);
    this.name = "ApiClientError";
    this.kind = kind;
    this.status = context.status;
    this.requestId = context.requestId;
    this.problem = context.problem;
    if (context.currentPrice !== undefined) this.currentPrice = context.currentPrice;
  }
}
