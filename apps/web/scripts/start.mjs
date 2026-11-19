import { cpSync } from "node:fs";

import "../.next/validate-env.mjs";

cpSync(
  new URL("../.next/static", import.meta.url),
  new URL("../.next/standalone/apps/web/.next/static", import.meta.url),
  { recursive: true },
);
process.env.HOSTNAME = process.env.WEB_HOST ?? "127.0.0.1";
await import("../.next/standalone/apps/web/server.js");
