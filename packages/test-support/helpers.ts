import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { randomUUID } from "node:crypto";
import { mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { resolve } from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { parseEnv } from "node:util";

export const root = resolve(import.meta.dirname, "../..");
export { sleep };
export const id = () => randomUUID();
export const amount = (value = "100.00") => ({ value, currency: "RUB" });
export const basic =
  "Basic " + Buffer.from("eventhub-shop:test_secret_change_me").toString("base64");
export const payment = (extra: Record<string, unknown> = {}) => ({
  amount: amount(),
  metadata: { order_id: id() },
  ...extra,
});
export const ticket = (extra: Record<string, unknown> = {}) => ({
  order_id: id(),
  event_id: "event-test",
  attendee: { name: "Test Attendee", email: "attendee@example.test" },
  ...extra,
});

export type RequestOptions = Omit<RequestInit, "body" | "headers"> & {
  body?: unknown;
  raw?: string;
  headers?: Record<string, string>;
  timeout?: number;
};
export type Cleanup = () => Promise<void>;
type Service = "gateway" | "partner" | "mailpit" | "toxiproxy";

export async function request(
  base: string,
  path: string,
  { body, raw, headers = {}, timeout = 10_000, ...options }: RequestOptions = {},
) {
  const response = await fetch(base + path, {
    ...options,
    headers: { "Content-Type": "application/json", Connection: "close", ...headers },
    body: raw ?? (body === undefined ? undefined : JSON.stringify(body)),
    signal: AbortSignal.timeout(timeout),
    redirect: "manual",
  });
  const text = await response.text();
  return {
    status: response.status,
    headers: response.headers,
    body: text && response.headers.get("content-type")?.includes("json") ? JSON.parse(text) : text,
  };
}

export async function until<T>(
  check: () => T | Promise<T>,
  { timeout = 20_000, interval = 100, label = "condition" } = {},
) {
  const deadline = Date.now() + timeout;
  let last: unknown;
  do {
    try {
      const result = await check();
      if (result) return result;
    } catch (error) {
      last = error;
    }
    await sleep(interval);
  } while (Date.now() < deadline);
  throw new Error(`Timed out waiting for ${label}`, { cause: last });
}

export async function startEnvironment(
  onCleanup: (cleanup: Cleanup) => unknown,
  overrides: Record<string, string> = {},
  { production = false } = {},
) {
  const directory = await mkdtemp(resolve(tmpdir(), "eventhub-doubles-"));
  const project = `eventhub-test-${id().slice(0, 8)}`;
  const envFile = resolve(directory, ".env");
  const configFile = resolve(directory, "test.json");
  const values = {
    ...parseEnv(await readFile(resolve(root, ".env.example"), "utf8")),
    GATEWAY_PORT: "0",
    PARTNER_PORT: "0",
    SMTP_PORT: "0",
    MAILPIT_UI_PORT: "0",
    TOXIPROXY_API_PORT: "0",
    GATEWAY_WEBHOOK_URL: "http://127.0.0.1:8080/_test/unused-webhook",
    ...overrides,
  };
  await writeFile(
    envFile,
    Object.entries(values)
      .map(([key, value]) => `${key}=${value}`)
      .join("\n") + "\n",
  );
  const services: Record<
    string,
    {
      ports?: { target: number; published: string; host_ip: string }[];
      environment?: Record<string, string>;
    }
  > = Object.fromEntries(
    (
      [
        ["payment-gateway", [8080]],
        ["partner-api", [8080]],
        ["mailpit", [8025]],
        ["toxiproxy", [1025, 8474]],
      ] as const
    ).map(([name, ports]) => [
      name,
      { ports: ports.map((target) => ({ target, published: "0", host_ip: "127.0.0.1" })) },
    ]),
  );
  await writeFile(configFile, JSON.stringify({ services }));
  const childEnv = { ...process.env };
  for (const key of Object.keys(childEnv)) {
    if (/^(GATEWAY_|PARTNER_|MAIL_|MAILPIT_|SMTP_|TOXIPROXY_|COMPOSE_)/.test(key))
      delete childEnv[key];
  }
  // Keep the test callback isolated even when Make recreates the missing env-file.
  childEnv.GATEWAY_WEBHOOK_URL = values.GATEWAY_WEBHOOK_URL;
  const docker = (...args: string[]) =>
    execFileSync("docker", args, {
      cwd: root,
      env: childEnv,
      encoding: "utf8",
      timeout: 180_000,
      maxBuffer: 10 * 1024 * 1024,
      stdio: ["ignore", "pipe", "pipe"],
    }).trim();
  const prefix = [
    "compose",
    "--env-file",
    envFile,
    "-p",
    project,
    "-f",
    "compose.yaml",
    ...(production ? ["-f", "compose.prod.yaml"] : []),
    ...(childEnv.EVENTHUB_TEST_SUBNET ? ["-f", "packages/test-support/compose.subnet.yaml"] : []),
    "-f",
    configFile,
  ];
  const compose = (...args: string[]) => docker(...prefix, ...args);
  const fixtures: string[] = [];
  onCleanup(async () => {
    try {
      env.clearFixtures();
    } finally {
      try {
        // A failed test may already have deleted its temporary configuration.
        docker(
          "compose",
          "--env-file",
          "/dev/null",
          "-p",
          project,
          "-f",
          "compose.yaml",
          "down",
          "--volumes",
          "--remove-orphans",
        );
      } finally {
        await rm(directory, { recursive: true, force: true });
      }
    }
  });
  const env = {
    project,
    envFile,
    configFile,
    directory,
    compose,
    docker,
    urls: {} as Record<Service, string>,
    make(action: string) {
      return execFileSync(
        "make",
        [
          action,
          `PROJECT=${project}`,
          `ENV_FILE=${envFile}`,
          `MODE=${production ? "prod" : "dev"}`,
        ],
        {
          cwd: root,
          encoding: "utf8",
          timeout: 180_000,
          maxBuffer: 10 * 1024 * 1024,
          env: {
            ...childEnv,
            GATEWAY_PORT: "0",
            PARTNER_PORT: "0",
            SMTP_PORT: "0",
            MAILPIT_UI_PORT: "0",
            TOXIPROXY_API_PORT: "0",
          },
          stdio: ["ignore", "pipe", "pipe"],
        },
      );
    },
    clearFixtures() {
      for (const name of fixtures) {
        if (docker("ps", "-aq", "--filter", `name=^/${name}$`)) docker("rm", "-f", name);
      }
      fixtures.length = 0;
    },
    refresh() {
      for (const [key, name, port] of [
        ["gateway", "payment-gateway", 8080],
        ["partner", "partner-api", 8080],
        ["mailpit", "mailpit", 8025],
        ["toxiproxy", "toxiproxy", 8474],
      ] as const)
        this.urls[key] = `http://${compose("port", name, String(port))}`;
    },
    gateway(path: string, options: RequestOptions = {}) {
      return request(this.urls.gateway, path, {
        ...options,
        headers: { Authorization: basic, ...options.headers },
      });
    },
    partner(path: string, options: RequestOptions = {}) {
      return request(this.urls.partner, path, {
        ...options,
        headers: { "X-Api-Key": "partner_test_key", ...options.headers },
      });
    },
    async chaos(service: Service, patch: Record<string, number>) {
      const response = await request(this.urls[service], "/_admin/chaos", {
        method: "PUT",
        body: patch,
      });
      assert.equal(response.status, 200);
      return response.body;
    },
    async calm() {
      compose("stop", "mail-chaos");
      for (const service of ["gateway", "partner"] as const) {
        const previous = (await request(this.urls[service], "/_admin/chaos")).body;
        const calm = Object.fromEntries(Object.keys(previous).map((key) => [key, 0]));
        if (service === "gateway") calm.webhook_max_attempts = 1;
        await this.chaos(service, calm);
      }
      const proxy = (await request(this.urls.toxiproxy, "/proxies/smtp")).body;
      for (const toxic of proxy.toxics) {
        assert.equal(
          (
            await request(this.urls.toxiproxy, `/proxies/smtp/toxics/${toxic.name}`, {
              method: "DELETE",
            })
          ).status,
          204,
        );
      }
      assert.equal(
        (
          await request(this.urls.toxiproxy, "/proxies/smtp", {
            method: "POST",
            body: { enabled: true },
          })
        ).status,
        200,
      );
    },
    async withChaos<T>(service: Service, patch: Record<string, number>, work: () => Promise<T>) {
      const previous = (await request(this.urls[service], "/_admin/chaos")).body;
      try {
        await this.chaos(service, patch);
        return await work();
      } finally {
        await this.chaos(service, previous);
      }
    },
    async recreate(service: string, environment: Record<string, string>) {
      services[service] ??= {};
      services[service].environment = { ...services[service].environment, ...environment };
      await writeFile(configFile, JSON.stringify({ services }));
      compose("up", "-d", "--no-deps", "--force-recreate", "--wait", service);
      this.refresh();
    },
    fixture(
      file: string,
      { alias, port, args = [] }: { alias: string; port?: number; args?: string[] },
    ) {
      const name = `${project}-${alias}`;
      fixtures.push(name);
      const image = compose("images", "-q", "payment-gateway").split("\n")[0];
      const runArgs = [
        "run",
        "-d",
        "--name",
        name,
        "--network",
        `${project}_default`,
        "--network-alias",
        alias,
      ];
      if (port) runArgs.push("-p", `127.0.0.1::${port}`);
      runArgs.push(
        "--mount",
        `type=bind,source=${resolve(import.meta.dirname, "fixtures", file)},target=/fixture.mts,readonly`,
        "--entrypoint",
        "node",
        image,
        "--experimental-strip-types",
        "/fixture.mts",
        ...args,
      );
      docker(...runArgs);
      return port ? `http://${docker("port", name, `${port}/tcp`)}` : name;
    },
  };
  try {
    compose("up", "-d", "--build", "--wait", "--wait-timeout", "120");
    env.refresh();
    assert.equal((await request(env.urls.toxiproxy, "/version")).status, 200);
    assert.equal((await request(env.urls.mailpit, "/api/v1/info")).status, 200);
    await env.calm();
  } catch (error) {
    let logs = "";
    try {
      logs = compose("logs", "--tail", "100");
    } catch {}
    const message = error instanceof Error ? error.message : String(error);
    const stderr = error instanceof Error && "stderr" in error ? error.stderr : "";
    throw new Error(`${message}\n${stderr ?? ""}\n${logs}`, { cause: error });
  }
  return env;
}
