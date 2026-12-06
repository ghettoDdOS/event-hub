import { execFileSync } from "node:child_process";

const [action, envFile, project, override, ...extraFiles] = process.argv.slice(2);
const args = [
  "compose",
  "--env-file",
  envFile,
  "-p",
  project,
  "-f",
  "compose.yaml",
  "-f",
  override,
  ...extraFiles,
];
const compose = (...command: string[]) =>
  execFileSync("docker", [...args, ...command], {
    encoding: "utf8",
    stdio: ["ignore", "pipe", "inherit"],
  });
const address = (service: string, port: number) =>
  `http://${compose("port", service, String(port)).trim()}`;
const request = async <T = unknown>(base: string, path: string, method: string, body?: unknown) => {
  const response = await fetch(base + path, {
    method,
    headers: { "Content-Type": "application/json" },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal: AbortSignal.timeout(10_000),
  });
  if (!response.ok)
    throw new Error(`${method} ${base}${path}: ${response.status} ${await response.text()}`);
  return (await response.json()) as T;
};

const gateway = address("payment-gateway", 8080);
const partner = address("partner-api", 8080);
const config = JSON.parse(compose("config", "--format", "json"));
const proxyPath =
  "/proxies/" + encodeURIComponent(config.services["mail-chaos"].environment.MAIL_PROXY_NAME);
if (action === "calm") {
  compose("stop", "mail-chaos");
  for (const base of [gateway, partner]) {
    const previous = await request<Record<string, number>>(base, "/_admin/chaos", "GET");
    const calm = Object.fromEntries(Object.keys(previous).map((key) => [key, 0]));
    calm.webhook_max_attempts = previous.webhook_max_attempts ?? 0;
    if (base === partner) delete calm.webhook_max_attempts;
    await request(base, "/_admin/chaos", "PUT", calm);
  }
  const toxiproxy = address("toxiproxy", 8474);
  const proxy = await request<{ toxics: { name: string }[] }>(toxiproxy, proxyPath, "GET");
  for (const toxic of proxy.toxics) {
    if (toxic.name !== "slow") continue;
    const response = await fetch(`${toxiproxy}${proxyPath}/toxics/slow`, {
      method: "DELETE",
      signal: AbortSignal.timeout(10_000),
    });
    if (!response.ok) throw new Error(`Delete toxic: ${response.status}`);
  }
  await request(toxiproxy, proxyPath, "POST", { enabled: true });
} else if (action === "chaos-default") {
  for (const base of [gateway, partner]) await request(base, "/_admin/chaos/reset", "POST");
  compose("up", "-d", "--no-deps", "--force-recreate", "mail-chaos");
} else {
  throw new Error(`Unknown action: ${action}`);
}
console.log(`${action}: ${project}`);
