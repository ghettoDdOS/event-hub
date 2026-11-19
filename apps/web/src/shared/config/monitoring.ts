import type { init } from "@sentry/nextjs";

export const errorMonitoringOptions = {
  defaultIntegrations: false,
  sendClientReports: false,
  tracePropagationTargets: [],
  dataCollection: {
    userInfo: false,
    cookies: false,
    httpHeaders: false,
    httpBodies: [],
    urlQueryParams: false,
    stackFrameVariables: false,
    frameContextLines: 0,
  },
} satisfies Parameters<typeof init>[0];
