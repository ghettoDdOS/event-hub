import { registerHooks } from "node:module";
import { setTimeout as sleep } from "node:timers/promises";

import { startReceiver } from "./sentry.mjs";

const instrumentation = new URL("../../apps/web/instrumentation.ts", import.meta.url);
// The standalone probe reads the TS source without Next's extension resolution.
const loader = registerHooks({
  resolve(specifier, context, next) {
    const config =
      context.parentURL === instrumentation.href && specifier === "./src/shared/config/monitoring";
    return next(config ? `${specifier}.ts` : specifier, context);
  },
});
const receiver = await startReceiver("http://127.0.0.1:3100");
try {
  process.env.NEXT_RUNTIME = "nodejs";
  process.env.SENTRY_DSN = "";
  const { register, onRequestError } = await import(instrumentation.href);
  const signal = () =>
    onRequestError(
      new Error("eventhub-acceptance-server"),
      { path: "/en/technical", method: "GET", headers: {} },
      {
        routerKind: "App Router",
        routePath: "/[locale]/technical",
        routeType: "render",
        renderSource: "react-server-components",
      },
    );
  const summary = async () => (await fetch(`${receiver.origin}/summary`)).json();
  await register();
  await signal();
  const disabled = await summary();
  if (Object.values(disabled).some(Boolean)) throw new Error("Unexpected disabled-mode delivery.");

  process.env.SENTRY_DSN = `http://acceptance@${new URL(receiver.origin).host}/2`;
  await register();
  await signal();
  let delivered = false;
  for (let attempt = 0; attempt < 30; attempt++) {
    const enabled = await summary();
    if (enabled.rejected || enabled.browser || enabled.server > 1) break;
    if (enabled.server === 1) {
      console.log(JSON.stringify({ disabled, enabled }));
      delivered = true;
      break;
    }
    await sleep(200);
  }
  if (!delivered) throw new Error("Expected one synthetic server event.");
} finally {
  loader.deregister();
  await receiver.close();
}
