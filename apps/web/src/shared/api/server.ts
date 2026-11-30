import "server-only";
import { cookies } from "next/headers";

import { serverEnv } from "../config/env/server";
import { createRequestApi } from "./request-client";

export async function createWebServerApi() {
  const sessionCookies = (await cookies()).getAll("eventhub_session");
  if (sessionCookies.length === 0) return null;
  return createRequestApi({
    baseURL: serverEnv.API_INTERNAL_URL,
    cookieHeader: sessionCookies.map(({ name, value }) => `${name}=${value}`).join("; "),
  });
}

export function createCatalogListApi() {
  return createRequestApi({ baseURL: serverEnv.API_INTERNAL_URL });
}

export async function createCatalogDetailApi() {
  return (await createWebServerApi()) ?? createCatalogListApi();
}
