import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../../", import.meta.url));

export function resolveWebSentry(overrides = {}) {
  const config = execFileSync(
    "docker",
    [
      "compose",
      "--env-file",
      "apps/api/.env.product.example",
      "--env-file",
      "apps/api/.env.product-full.example",
      "-p",
      "eventhub-acceptance-sentry-config",
      "-f",
      "compose.product.yaml",
      "-f",
      "compose.product.prod.yaml",
      "-f",
      "compose.product.full.yaml",
      "-f",
      "compose.product.full.prod.yaml",
      "config",
      "--format",
      "json",
    ],
    {
      cwd: root,
      encoding: "utf8",
      env: { PATH: process.env.PATH, HOME: process.env.HOME, ...overrides },
    },
  );
  const { build, environment } = JSON.parse(config).services.web;
  return {
    publicDsn: build.args.NEXT_PUBLIC_SENTRY_DSN,
    serverDsn: environment.SENTRY_DSN,
    buildServerDsn: build.args.SENTRY_DSN,
  };
}
