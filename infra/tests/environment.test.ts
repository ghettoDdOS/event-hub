import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { resolve } from "node:path";

import { test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const names = ["mail-chaos", "mailpit", "partner-api", "payment-gateway", "toxiproxy"];

type ComposeConfig = {
  services: Record<
    string,
    {
      ports?: { host_ip: string; target: number; published: string }[];
      networks: { default: { aliases: string[] } };
      healthcheck?: { test: string[] };
      depends_on: Record<string, { condition: string }>;
      environment: Record<string, string>;
      image?: string;
    }
  >;
  volumes: Record<string, unknown>;
};

for (const mode of ["override", "prod"]) {
  test(`effective ${mode} configuration isolates the five dependencies`, () => {
    const config: ComposeConfig = JSON.parse(
      execFileSync(
        "docker",
        [
          "compose",
          "--env-file",
          "/dev/null",
          "-p",
          "eventhub-config-test",
          "-f",
          "compose.yaml",
          "-f",
          `compose.${mode}.yaml`,
          "config",
          "--format",
          "json",
        ],
        { cwd: root, encoding: "utf8", env: { PATH: process.env.PATH, HOME: process.env.HOME } },
      ),
    );
    assert.deepEqual(Object.keys(config.services).sort(), names);
    assert.deepEqual(Object.keys(config.volumes).sort(), [
      "gateway-data",
      "mailpit-data",
      "partner-data",
    ]);
    assert.ok(config.services.toxiproxy.networks.default.aliases.includes("smtp"));
    for (const service of Object.values(config.services)) {
      for (const port of service.ports ?? []) assert.equal(port.host_ip, "127.0.0.1");
    }
    for (const name of ["payment-gateway", "partner-api", "mailpit", "toxiproxy"]) {
      assert.ok((config.services[name].healthcheck?.test.length ?? 0) > 1, name);
    }
    assert.equal(config.services["mail-chaos"].healthcheck, undefined);
    assert.equal(config.services["mail-chaos"].depends_on.toxiproxy.condition, "service_healthy");
    assert.equal(config.services.toxiproxy.depends_on.mailpit.condition, "service_healthy");
    const gateway = config.services["payment-gateway"].environment;
    assert.equal(gateway.GATEWAY_PUBLIC_URL, "http://localhost:8081");
    assert.equal(gateway.GATEWAY_WEBHOOK_URL, "http://host.docker.internal:8000/webhooks/gateway");
    assert.equal(gateway.GATEWAY_PAYMENT_TTL_MINUTES, "60");
    assert.equal(config.services["payment-gateway"].ports?.[0].target, 8080);
    assert.equal(config.services.mailpit.image, "axllent/mailpit:v1.32.0");
    assert.equal(config.services.toxiproxy.image, "ghcr.io/shopify/toxiproxy:2.12.0");
  });
  test(`effective ${mode} configuration honors custom ports and browser URL`, () => {
    const config: ComposeConfig = JSON.parse(
      execFileSync(
        "docker",
        [
          "compose",
          "--env-file",
          "/dev/null",
          "-p",
          "eventhub-custom-config",
          "-f",
          "compose.yaml",
          "-f",
          `compose.${mode}.yaml`,
          "config",
          "--format",
          "json",
        ],
        {
          cwd: root,
          encoding: "utf8",
          env: {
            PATH: process.env.PATH,
            HOME: process.env.HOME,
            GATEWAY_PORT: "18081",
            PARTNER_PORT: "18082",
            SMTP_PORT: "11025",
            MAILPIT_UI_PORT: "18025",
            TOXIPROXY_API_PORT: "18474",
            GATEWAY_PUBLIC_URL: "http://localhost:18081",
          },
        },
      ),
    );
    for (const [name, target, published] of [
      ["payment-gateway", 8080, "18081"],
      ["partner-api", 8080, "18082"],
      ["mailpit", 8025, "18025"],
      ["toxiproxy", 1025, "11025"],
      ["toxiproxy", 8474, "18474"],
    ] as const) {
      const port = config.services[name].ports?.find((item) => item.target === target);
      assert.ok(port);
      assert.equal(port.published, published);
      assert.equal(port.host_ip, "127.0.0.1");
    }
    assert.equal(
      config.services["payment-gateway"].environment.GATEWAY_PUBLIC_URL,
      "http://localhost:18081",
    );
  });
}
