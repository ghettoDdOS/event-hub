import { errorMonitoringOptions } from "../../shared/config/monitoring";

const dsn = process.env.NEXT_PUBLIC_SENTRY_DSN?.trim();
const isProofPage =
  typeof window !== "undefined" &&
  /^\/(?:ru|en)\/(?:verify-email|reset-password)\/?$/.test(window.location.pathname);
const sdk =
  dsn && !isProofPage
    ? import("@sentry/nextjs")
        .then((Sentry) => {
          Sentry.init({
            ...errorMonitoringOptions,
            dsn,
            integrations: [Sentry.globalHandlersIntegration()],
          });
          return Sentry;
        })
        // Optional monitoring must not produce an unhandled rejection if its chunk fails.
        .catch(() => undefined)
    : undefined;

export async function captureBrowserError(error: unknown) {
  const Sentry = await sdk;
  Sentry?.captureException(error);
}
