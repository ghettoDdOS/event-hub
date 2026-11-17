import { createServer } from "node:http";
import type { IncomingHttpHeaders } from "node:http";

let records: {
  raw: string;
  headers: IncomingHttpHeaders;
  receivedAt: number;
  number: number;
  status: number;
}[] = [];
let statuses: number[] = [];
let fallback = 204;
createServer(async (req, res) => {
  const chunks: Buffer[] = [];
  for await (const chunk of req) chunks.push(chunk);
  const raw = Buffer.concat(chunks).toString("utf8");
  if (req.url === "/control" && req.method === "PUT") {
    const config = JSON.parse(raw);
    records = [];
    statuses = config.statuses ?? [];
    fallback = config.fallback ?? 204;
    res.writeHead(200, { "Content-Type": "application/json" }).end("{}");
  } else if (req.url === "/records") {
    res.writeHead(200, { "Content-Type": "application/json" }).end(JSON.stringify(records));
  } else if (req.url === "/events") {
    const status = statuses.shift() ?? fallback;
    records.push({
      raw,
      headers: req.headers,
      receivedAt: Date.now(),
      number: records.length + 1,
      status,
    });
    res.writeHead(status).end();
  } else if (req.url === "/health") {
    res.writeHead(200).end("ok");
  } else {
    res.writeHead(404).end();
  }
}).listen(9090, "0.0.0.0");
