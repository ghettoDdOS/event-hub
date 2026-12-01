import { createHash } from "node:crypto";
import { createServer } from "node:http";

type Observation = {
  session: string | null;
  cookieNames: string[];
  status: number;
  instance: string | null;
};
const records: Observation[] = [];

// Acceptance-only proxy: record irreversible session fingerprints, never raw cookies or tokens.
createServer(async (request, response) => {
  const path = request.url ?? "/";
  if (path === "/_observer/records") {
    if (request.method === "DELETE") records.length = 0;
    else if (request.method !== "GET") {
      response.writeHead(405).end();
      return;
    }
    response.writeHead(200, { "Content-Type": "application/json", "Cache-Control": "no-store" });
    response.end(JSON.stringify(records));
    return;
  }
  const csrf = path === "/api/csrf";
  const catalog = /^\/api\/events(?:\/[0-9a-f-]{36})?(?:\?.*)?$/i.test(path);
  const identity = path === "/api/identity/session";
  const order = /^\/api\/orders\/[0-9a-f-]{36}(?:\/payment)?$/i.test(path);
  if (request.method !== "GET" || (!csrf && !catalog && !identity && !order)) {
    response.writeHead(404).end();
    return;
  }
  const cookies = (request.headers.cookie ?? "")
    .split(";")
    .map((cookie) => cookie.trim())
    .filter(Boolean);
  const session = cookies.find((cookie) => cookie.startsWith("eventhub_session="));
  const observation: Observation = {
    session: session ? createHash("sha256").update(session).digest("hex") : null,
    cookieNames: cookies.map((cookie) => cookie.split("=", 1)[0]),
    status: 0,
    instance: null,
  };
  if (csrf) records.push(observation);
  try {
    const headers = new Headers();
    if (request.headers.cookie) headers.set("Cookie", request.headers.cookie);
    const upstream = await fetch(`http://api-http:8080${path}`, {
      headers,
      cache: "no-store",
      redirect: "error",
      signal: AbortSignal.timeout(10_000),
    });
    const body = await upstream.text();
    observation.status = upstream.status;
    const instance = upstream.headers.get("X-Acceptance-Upstream")?.split(",").at(-1)?.trim();
    if (instance) observation.instance = createHash("sha256").update(instance).digest("hex");
    for (const name of ["Content-Type", "Cache-Control", "X-Request-ID", "X-Robots-Tag"]) {
      const value = upstream.headers.get(name);
      if (value) response.setHeader(name, value);
    }
    const cookies = upstream.headers.getSetCookie();
    if (cookies.length) response.setHeader("Set-Cookie", cookies);
    response.writeHead(upstream.status).end(body);
  } catch {
    observation.status = 502;
    response.writeHead(502).end();
  }
}).listen(8080, "0.0.0.0");
