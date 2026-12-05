import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { once } from "node:events";
import { cp, mkdir, mkdtemp, rm, symlink } from "node:fs/promises";
import { createServer } from "node:net";
import { basename, join } from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";

import { resolveWebSentry } from "./sentry-compose.mjs";
import { startReceiver } from "./sentry.mjs";

const root = fileURLToPath(new URL("../../", import.meta.url));
const web = join(root, "apps/web");
const next = join(web, "node_modules/next/dist/bin/next");
const { chromium } = await import(
  new URL("../../apps/web/node_modules/@playwright/test/index.mjs", import.meta.url).href
);

async function localPort() {
  const listener = createServer();
  listener.listen(0, "127.0.0.1");
  await once(listener, "listening");
  const { port } = listener.address();
  await new Promise((resolve) => listener.close(resolve));
  return port;
}

async function waitFor(probe, message, attempts = 60) {
  for (let attempt = 0; attempt < attempts; attempt++) {
    const result = await probe();
    if (result) return result;
    await sleep(250);
  }
  throw new Error(message);
}

async function run(mode, staged, browser) {
  const port = await localPort();
  const origin = `http://127.0.0.1:${port}`;
  const receiver = await startReceiver(origin);
  const summary = async () => (await fetch(`${receiver.origin}/summary`)).json();
  const zero = { browser: 0, server: 0, rejected: 0 };
  const dsn = (project) => `http://acceptance@${new URL(receiver.origin).host}/${project}`;
  let server;
  let stopped;
  let context;
  try {
    const { publicDsn, serverDsn, buildServerDsn } = resolveWebSentry(
      mode === "enabled" ? { NEXT_PUBLIC_SENTRY_DSN: dsn(1), SENTRY_DSN: dsn(2) } : {},
    );
    assert.equal(publicDsn, mode === "enabled" ? dsn(1) : "");
    assert.equal(serverDsn, mode === "enabled" ? dsn(2) : "");
    assert.equal(buildServerDsn, undefined);
    const env = {
      ...process.env,
      NEXT_TELEMETRY_DISABLED: "1",
      WEB_ORIGIN: origin,
      API_INTERNAL_URL: receiver.origin,
      NEXT_PUBLIC_API_URL: receiver.origin,
    };
    const build = spawn(process.execPath, [next, "build"], {
      cwd: staged,
      env: { ...env, NEXT_PUBLIC_SENTRY_DSN: publicDsn, SENTRY_DSN: "" },
      stdio: "inherit",
      timeout: 240_000,
    });
    const [exitCode] = await once(build, "exit");
    assert.equal(exitCode, 0, `${mode} production build failed`);

    server = spawn(process.execPath, [next, "start", "-H", "127.0.0.1", "-p", String(port)], {
      cwd: staged,
      env: { ...env, NEXT_PUBLIC_SENTRY_DSN: "", SENTRY_DSN: serverDsn },
      stdio: ["ignore", "pipe", "ignore"],
    });
    stopped = once(server, "exit");
    let serving = false;
    server.stdout.setEncoding("utf8").on("data", (chunk) => {
      if (chunk.includes("Ready")) serving = true;
    });
    await waitFor(() => {
      if (server.exitCode !== null)
        throw new Error("The isolated Next process exited during startup.");
      return serving;
    }, "Isolated Next server did not start.");

    const rsc = await fetch(`${origin}/en/acceptance-sentry-rsc`);
    const html = await rsc.text();
    assert.equal(rsc.status, 500);
    assert.ok(
      html.includes('id="__next_error__"') && html.includes('\\"digest\\"'),
      "Expected a redacted Next RSC error response.",
    );
    assert.ok(
      !html.includes("eventhub-acceptance-server"),
      "The server error text leaked into the HTTP response.",
    );
    if (mode === "enabled") {
      await waitFor(async () => (await summary()).server === 1, "No server RSC event received.");
    }

    context = await browser.newContext({ serviceWorkers: "block" });
    const external = [];
    await context.route("**/*", (route) => {
      const target = new URL(route.request().url()).origin;
      if (target === origin || target === receiver.origin) return route.continue();
      external.push(target);
      return route.abort();
    });
    const page = await context.newPage();
    await page.goto(`${origin}/en/technical`);
    await page.getByRole("button", { name: "Check API" }).click();
    const field = page.getByRole("textbox", { name: "Request ID" });
    await page.waitForFunction(
      () => document.activeElement?.getAttribute("aria-invalid") === "true",
    );
    assert.equal(await field.count(), 1);
    if (mode === "enabled") {
      await page.waitForFunction(() => "__SENTRY__" in globalThis);
    } else {
      assert.equal(await page.evaluate(() => "__SENTRY__" in globalThis), false);
    }
    const browserError = page.waitForEvent("pageerror", { timeout: 5_000 });
    await page.evaluate(() =>
      setTimeout(() => {
        throw new Error("eventhub-acceptance-browser");
      }, 0),
    );
    assert.equal((await browserError).message, "eventhub-acceptance-browser");
    if (mode === "enabled") {
      await waitFor(async () => (await summary()).browser === 1, "No browser event received.");
    } else {
      await sleep(1_500);
    }
    const counts = await summary();
    assert.deepEqual(counts, mode === "enabled" ? { browser: 1, server: 1, rejected: 0 } : zero);
    assert.deepEqual(external, []);
    console.log(JSON.stringify({ mode, rscHttpStatus: rsc.status, ...counts }));
  } finally {
    await context?.close();
    if (server && server.exitCode === null) {
      server.kill("SIGTERM");
      const deadline = setTimeout(() => server.kill("SIGKILL"), 5_000);
      try {
        await stopped;
      } finally {
        clearTimeout(deadline);
      }
    }
    await receiver.close();
  }
}

const staging = await mkdtemp(join(root, ".acceptance-web-"));
let browser;
try {
  const staged = join(staging, "web");
  await cp(web, staged, {
    recursive: true,
    filter: (path) =>
      !/^(?:node_modules|\.next|\.env(?:\..*)?|test-results|playwright-report)$/.test(
        basename(path),
      ),
  });
  await symlink(join(web, "node_modules"), join(staged, "node_modules"), "dir");
  const route = join(staged, "app/[locale]/acceptance-sentry-rsc");
  await mkdir(route);
  await cp(new URL("./fixtures/sentry-rsc.ts", import.meta.url), join(route, "page.ts"));
  browser = await chromium.launch();
  await run("disabled", staged, browser);
  await run("enabled", staged, browser);
} finally {
  await browser?.close();
  await rm(staging, { recursive: true, force: true });
}
