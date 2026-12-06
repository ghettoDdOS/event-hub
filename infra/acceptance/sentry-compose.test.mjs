import assert from "node:assert/strict";
import test from "node:test";

import { resolveWebSentry } from "./sentry-compose.mjs";

test("full production Compose disables Web Sentry with no configured DSN", () => {
  const { publicDsn, serverDsn } = resolveWebSentry();
  assert.equal(publicDsn, "");
  assert.equal(serverDsn, "");
});

test("full production Compose passes the public DSN at build and the server DSN only at runtime", () => {
  const publicDsn = "http://acceptance@127.0.0.1:49152/1";
  const serverDsn = "http://acceptance@127.0.0.1:49152/2";
  assert.deepEqual(resolveWebSentry({ NEXT_PUBLIC_SENTRY_DSN: publicDsn, SENTRY_DSN: serverDsn }), {
    publicDsn,
    serverDsn,
    buildServerDsn: undefined,
  });
});
