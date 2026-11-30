import { createEnv } from "@t3-oss/env-nextjs";

import { apiOriginSchema } from "./api-origin-schema";

export function createServerEnv(value: string | undefined) {
  return createEnv({
    server: { API_INTERNAL_URL: apiOriginSchema },
    runtimeEnv: { API_INTERNAL_URL: value },
  });
}

export function parseConfiguredWebOrigin(value: string | undefined) {
  return value === undefined ? undefined : new URL(apiOriginSchema.parse(value)).origin;
}
