import { createBrowserClient } from "@eventhub/api-client";

import { publicEnv } from "../config/env/public";

export function createWebBrowserApi() {
  return createBrowserClient({ baseURL: publicEnv.NEXT_PUBLIC_API_URL });
}
