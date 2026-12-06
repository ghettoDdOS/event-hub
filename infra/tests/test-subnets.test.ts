import { spawnSync } from "node:child_process";
import { resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const cleanEnv = { PATH: process.env.PATH, HOME: process.env.HOME };

test.each(["override", "prod"])("test subnet overrides only the %s dependency network", (mode) => {
  const result = spawnSync(
    "docker",
    [
      "compose",
      "--env-file",
      "/dev/null",
      "-p",
      "eventhub-test-config",
      "-f",
      "compose.yaml",
      "-f",
      `compose.${mode}.yaml`,
      "-f",
      "packages/test-support/compose.subnet.yaml",
      "config",
      "--format",
      "json",
    ],
    { cwd: root, encoding: "utf8", env: { ...cleanEnv, EVENTHUB_TEST_SUBNET: "10.253.240.0/24" } },
  );
  expect(result.status, result.stderr).toBe(0);
  const config = JSON.parse(result.stdout);
  expect(config.networks.default.ipam.config).toEqual([{ subnet: "10.253.240.0/24" }]);
  expect(config.services.toxiproxy.networks.default.aliases).toContain("smtp");
  expect(config.volumes["gateway-data"].name).toBe("eventhub-test-config_gateway-data");
});

test("isolated API overrides its own networks but keeps the dependency network external", () => {
  const result = spawnSync(
    "docker",
    [
      "compose",
      "--env-file",
      "apps/api/.env.product.example",
      "-p",
      "eventhub-api-test-config",
      "-f",
      "compose.product.yaml",
      "-f",
      "compose.product.dev.yaml",
      "-f",
      "packages/test-support/compose.api-subnet.yaml",
      "config",
      "--format",
      "json",
    ],
    {
      cwd: root,
      encoding: "utf8",
      env: {
        ...cleanEnv,
        DEPENDENCY_NETWORK: "eventhub-api-test-config-deps_default",
        API_TEST_PRODUCT_SUBNET: "10.253.241.0/24",
        API_TEST_EDGE_SUBNET: "10.253.242.0/24",
      },
    },
  );
  expect(result.status, result.stderr).toBe(0);
  const { networks } = JSON.parse(result.stdout);
  expect(networks.product.internal).toBe(true);
  expect(networks.product.ipam.config).toEqual([{ subnet: "10.253.241.0/24" }]);
  expect(networks.edge.ipam.config).toEqual([{ subnet: "10.253.242.0/24" }]);
  expect(networks.dependencies).toMatchObject({
    external: true,
    name: "eventhub-api-test-config-deps_default",
  });
});

test("test network opt-in cannot target an operator dependency project", () => {
  const result = spawnSync("bash", ["scripts/dependencies.sh", "ps"], {
    cwd: root,
    encoding: "utf8",
    env: { ...cleanEnv, PROJECT: "eventhub-dependencies", EVENTHUB_TEST_SUBNET: "10.253.240.0/24" },
  });
  expect(result.status).toBe(2);
  expect(result.stderr).toContain("EVENTHUB_TEST_SUBNET");
});

test.each(["EVENTHUB_TEST_SUBNET", "API_TEST_PRODUCT_SUBNET", "API_TEST_EDGE_SUBNET"])(
  "isolated API rejects a missing %s before allocating temporary resources",
  (missing) => {
    const subnets: Record<string, string> = {
      EVENTHUB_TEST_SUBNET: "10.253.240.0/24",
      API_TEST_PRODUCT_SUBNET: "10.253.241.0/24",
      API_TEST_EDGE_SUBNET: "10.253.242.0/24",
    };
    delete subnets[missing];
    const result = spawnSync(
      "bash",
      [
        "-c",
        'mktemp() { printf "Unexpected temporary allocation\\n" >&2; return 81; }; export -f mktemp; exec bash apps/api/bin/test-isolated.sh',
      ],
      { cwd: root, encoding: "utf8", env: { ...cleanEnv, ...subnets } },
    );
    expect(result.status).toBe(1);
    expect(result.stderr).toContain(missing);
    expect(result.stderr).not.toContain("Unexpected temporary allocation");
  },
);
