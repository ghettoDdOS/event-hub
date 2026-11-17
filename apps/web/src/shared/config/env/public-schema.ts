import { createEnv } from "@t3-oss/env-nextjs";

import { apiOriginSchema } from "./api-origin-schema";

export function createPublicEnv(value: string | undefined) {
  return createEnv({
    client: { NEXT_PUBLIC_API_URL: apiOriginSchema },
    runtimeEnv: { NEXT_PUBLIC_API_URL: value },
  });
}
