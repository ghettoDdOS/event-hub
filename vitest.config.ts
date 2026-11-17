import { playwright } from "@vitest/browser-playwright";
import { defineConfig } from "vitest/config";

export default defineConfig({
  test: {
    allowOnly: false,
    fileParallelism: false,
    hookTimeout: 180_000,
    retry: 0,
    testTimeout: 10_000,
    projects: [
      {
        test: {
          name: "unit",
          environment: "node",
          include: ["{apps,packages}/*/tests/unit/**/*.test.{ts,tsx}"],
        },
      },
      {
        test: {
          name: "integration",
          environment: "node",
          include: ["apps/*/tests/*.test.ts", "infra/tests/*.test.ts"],
        },
      },
      {
        test: {
          name: "browser",
          include: ["{apps,packages}/*/tests/browser/**/*.test.{ts,tsx}"],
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
