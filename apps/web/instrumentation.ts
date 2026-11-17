import type { Instrumentation } from "next";

import { errorMonitoringOptions } from "./src/shared/config/monitoring";

export async function register() {
  const dsn = process.env.SENTRY_DSN?.trim();
  if (process.env.NEXT_RUNTIME !== "nodejs" || !dsn) return;

  const Sentry = await import("@sentry/nextjs");
  Sentry.init({
    ...errorMonitoringOptions,
    dsn,
  });
}

export const onRequestError: Instrumentation.onRequestError = async (...args) => {
  if (process.env.NEXT_RUNTIME !== "nodejs" || !process.env.SENTRY_DSN?.trim()) return;
  const Sentry = await import("@sentry/nextjs");
  await Sentry.captureRequestError(...args);
};
