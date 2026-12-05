import assert from "node:assert/strict";
import { execFile, execFileSync } from "node:child_process";
import { once } from "node:events";
import { mkdtemp, readFile, rm } from "node:fs/promises";
import { createServer } from "node:https";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";

const run = promisify(execFile);
const runner = fileURLToPath(new URL("./run.mjs", import.meta.url));

test("ready requires trusted TLS and probes each application without following redirects", async (t) => {
  const tmp = await mkdtemp(join(tmpdir(), "eventhub-acceptance-tls-"));
  t.after(() => rm(tmp, { recursive: true, force: true }));
  const ca = join(tmp, "ca.pem");
  const key = join(tmp, "key.pem");
  execFileSync(
    "openssl",
    [
      "req",
      "-x509",
      "-newkey",
      "rsa:2048",
      "-noenc",
      "-days",
      "1",
      "-subj",
      "/CN=eventhub.acceptance.test",
      "-addext",
      "subjectAltName=DNS:eventhub.acceptance.test,DNS:api.eventhub.acceptance.test,DNS:cms.acceptance.test",
      "-keyout",
      key,
      "-out",
      ca,
    ],
    { stdio: "ignore" },
  );

  const requests = [];
  let redirectCms = false;
  const server = createServer(
    { cert: await readFile(ca), key: await readFile(key) },
    (req, res) => {
      const host = req.socket.servername;
      assert.ok(req.headers.host.startsWith(`${host}:`));
      requests.push(`${host}${req.url}`);
      if (host === "api.eventhub.acceptance.test" && req.url === "/health/live") {
        res.writeHead(204).end();
      } else if (host === "api.eventhub.acceptance.test" && req.url === "/health/ready") {
        res.writeHead(200, { "Content-Type": "application/json" }).end('{"status":"ready"}');
      } else if (host === "cms.acceptance.test" && req.url === "/bitrix/admin/") {
        if (redirectCms) {
          res.writeHead(302, { Location: "/must-not-follow" }).end();
        } else {
          res.writeHead(200, { "Content-Type": "text/html" }).end('<input name="USER_LOGIN">');
        }
      } else if (host === "eventhub.acceptance.test" && /^\/(?:ru|en)\/events\//.test(req.url)) {
        res.writeHead(200, { "Content-Type": "text/html" }).end("<h1>Synthetic Event</h1>");
      } else {
        res.writeHead(404).end();
      }
    },
  );
  server.listen(0, "127.0.0.1");
  t.after(() => server.close());
  await once(server, "listening");
  const event = "00000000-0000-4000-8000-000000000003";
  const env = {
    ...process.env,
    ACCEPTANCE_WEB_ORIGIN: `https://eventhub.acceptance.test:${server.address().port}`,
    ACCEPTANCE_CA_FILE: ca,
    ACCEPTANCE_EVENT_ID: event,
    ACCEPTANCE_TITLE_RU: "Synthetic Event",
    ACCEPTANCE_TITLE_EN: "Synthetic Event",
  };
  await run(process.execPath, [runner, "ready"], { env });
  assert.deepEqual(requests.toSorted(), [
    "api.eventhub.acceptance.test/health/live",
    "api.eventhub.acceptance.test/health/ready",
    "cms.acceptance.test/bitrix/admin/",
    `eventhub.acceptance.test/en/events/${event}`,
    `eventhub.acceptance.test/ru/events/${event}`,
  ]);
  redirectCms = true;
  await assert.rejects(run(process.execPath, [runner, "ready"], { env }), /CMS did not serve/);
  assert.ok(requests.every((path) => !path.includes("must-not-follow")));
  const requestCount = requests.length;
  await assert.rejects(
    run(process.execPath, [runner, "ready"], { env: { ...env, ACCEPTANCE_CA_FILE: key } }),
    /HTTPS request failed/,
  );
  assert.equal(requests.length, requestCount);
});
