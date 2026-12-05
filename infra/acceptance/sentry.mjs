import { once } from "node:events";
import { createServer } from "node:http";
import { fileURLToPath } from "node:url";
import { gunzipSync } from "node:zlib";

const maximum = 256 * 1024;
const loopback = /^http:\/\/127\.0\.0\.1:[1-9]\d{0,4}$/;

async function classify(request, channel) {
  const chunks = [];
  let bytes = 0;
  for await (const chunk of request) {
    bytes += chunk.length;
    if (bytes <= maximum) chunks.push(chunk);
  }
  if (bytes > maximum) return 413;

  const encoding = request.headers["content-encoding"];
  if (encoding && encoding !== "identity" && encoding !== "gzip") return 415;
  try {
    const body = Buffer.concat(chunks);
    const payload = encoding === "gzip" ? gunzipSync(body, { maxOutputLength: maximum }) : body;
    const lines = payload.toString("utf8").replace(/\n$/, "").split("\n");
    if (lines.length !== 3) return 422;
    const [header, item, event] = lines.map((line) => JSON.parse(line));
    if (
      !/^[a-f0-9]{32}$/.test(header?.event_id ?? "") ||
      item?.type !== "event" ||
      (item.length !== undefined && item.length !== Buffer.byteLength(lines[2])) ||
      !Array.isArray(event?.exception?.values) ||
      !event.exception.values.some(({ value }) => value === `eventhub-acceptance-${channel}`)
    )
      return 422;
    return 200;
  } catch (error) {
    return error.code === "ERR_BUFFER_TOO_LARGE" ? 413 : 422;
  }
}

export async function startReceiver(webOrigin) {
  if (!loopback.test(webOrigin ?? "") || Number(webOrigin.split(":").at(-1)) > 65535) {
    throw new Error("Provide an explicit IPv4 loopback HTTP Web origin.");
  }
  const summary = { browser: 0, server: 0, rejected: 0 };
  const server = createServer({ requestTimeout: 10_000 }, async (request, response) => {
    const path = request.url.split("?")[0];
    if (request.method === "GET" && path === "/summary" && !request.headers.origin) {
      response.writeHead(200, { "Content-Type": "application/json", "Cache-Control": "no-store" });
      response.end(JSON.stringify(summary));
      return;
    }

    const channel =
      path === "/api/1/envelope/" ? "browser" : path === "/api/2/envelope/" ? "server" : null;
    const origin = request.headers.origin;
    const allowed = channel === "browser" ? origin === webOrigin : !origin;
    if (channel === "browser" && allowed) {
      response.setHeader("Access-Control-Allow-Origin", webOrigin);
      response.setHeader("Vary", "Origin");
      if (request.method === "OPTIONS") {
        response.writeHead(204, {
          "Access-Control-Allow-Methods": "POST",
          "Access-Control-Allow-Headers": "content-type",
        });
        response.end();
        return;
      }
    }
    let status = !channel ? 404 : !allowed ? 403 : 405;
    if (channel && allowed && request.method === "POST") {
      try {
        status = await classify(request, channel);
      } catch {
        status = 400;
      }
    }
    if (status === 200) summary[channel]++;
    else summary.rejected++;
    request.resume();
    response.writeHead(status, { "Content-Type": "application/json", "Cache-Control": "no-store" });
    response.end("{}");
  });
  server.listen(0, "127.0.0.1");
  await once(server, "listening");
  return {
    origin: `http://127.0.0.1:${server.address().port}`,
    close: () =>
      new Promise((resolve, reject) =>
        server.close((error) => (error ? reject(error) : resolve())),
      ),
  };
}

if (fileURLToPath(import.meta.url) === process.argv[1]) {
  try {
    if (process.argv.length !== 3)
      throw new Error("Usage: node infra/acceptance/sentry.mjs WEB_ORIGIN");
    const receiver = await startReceiver(process.argv[2]);
    const target = new URL(receiver.origin).host;
    console.log(`NEXT_PUBLIC_SENTRY_DSN=http://acceptance@${target}/1`);
    console.log(`SENTRY_DSN=http://acceptance@${target}/2`);
    console.log(`Summary: ${receiver.origin}/summary`);
  } catch (error) {
    console.error(error.code ?? error.message);
    process.exitCode = 1;
  }
}
