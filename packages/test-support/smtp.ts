import { resolve } from "node:path";

import { id } from "./helpers.ts";
import type { startEnvironment } from "./helpers.ts";

export function smtpFromContainer(
  env: Awaited<ReturnType<typeof startEnvironment>>,
  marker = id(),
) {
  const image = env.compose("images", "-q", "payment-gateway").split("\n")[0];
  return JSON.parse(
    env.docker(
      "run",
      "--rm",
      "--network",
      `${env.project}_default`,
      "--mount",
      `type=bind,source=${resolve(import.meta.dirname, "fixtures/smtp-client.mts")},target=/smtp.mts,readonly`,
      "--entrypoint",
      "node",
      image,
      "--experimental-strip-types",
      "/smtp.mts",
      "smtp",
      "1025",
      marker,
    ),
  );
}
