import { existsSync, readdirSync } from "node:fs";
import { join } from "node:path";

import { playwright } from "@vitest/browser-playwright";
import { defineConfig } from "vitest/config";

const localProjects = ["apps", "packages"].flatMap((area) => {
  const directory = join(import.meta.dirname, area);
  if (!existsSync(directory)) return [];
  return readdirSync(directory, { withFileTypes: true })
    .filter((entry) => entry.isDirectory())
    .map((entry) => `${area}/${entry.name}/vitest.config.ts`)
    .filter((config) => existsSync(join(import.meta.dirname, config)));
});
const localTests = localProjects.map(
  (config) => `${config.slice(0, -"vitest.config.ts".length)}**`,
);

export default defineConfig({
  test: {
    allowOnly: false,
    fileParallelism: false,
    hookTimeout: 180_000,
    retry: 0,
    testTimeout: 10_000,
    projects: [
      ...localProjects,
      {
        test: {
          name: "unit",
          environment: "node",
          include: ["{apps,packages}/*/tests/unit/**/*.test.{ts,tsx}"],
          exclude: localTests,
        },
      },
      {
        test: {
          name: "integration",
          environment: "node",
          include: ["apps/*/tests/*.test.ts", "infra/tests/*.test.ts"],
          exclude: localTests,
        },
      },
      {
        test: {
          name: "browser",
          include: ["{apps,packages}/*/tests/browser/**/*.test.{ts,tsx}"],
          exclude: localTests,
          browser: {
            enabled: true,
            headless: true,
            provider: playwright(),
            instances: [{ browser: "chromium" }],
          },
        },
      },
    ],
  },
});
