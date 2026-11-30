import { defineConfig, devices } from "@playwright/test";

const port = Number(process.env.WEB_E2E_PORT ?? 3217);
const origin = `http://127.0.0.1:${port}`;
const apiPort = Number(process.env.WEB_E2E_API_PORT ?? 3227);
const apiOrigin = `http://127.0.0.1:${apiPort}`;
export default defineConfig({
  testDir: "./tests/e2e",
  fullyParallel: true,
  forbidOnly: true,
  retries: 0,
  workers: 2,
  reporter: "list",
  use: { baseURL: origin, trace: "retain-on-failure", serviceWorkers: "block" },
  projects: [
    { name: "desktop", use: { ...devices["Desktop Chrome"] } },
    { name: "mobile", use: { ...devices["iPhone 13"], defaultBrowserType: "chromium" } },
  ],
  webServer: [
    {
      command: "node tests/fixtures/api.ts",
      url: `${apiOrigin}/_fixture/ready`,
      reuseExistingServer: false,
      env: { WEB_E2E_API_PORT: String(apiPort) },
    },
    {
      command: "bun run start",
      url: `${origin}/ru/technical`,
      reuseExistingServer: false,
      env: {
        PORT: String(port),
        NEXT_PUBLIC_API_URL: process.env.NEXT_PUBLIC_API_URL ?? "https://api.eventhub.example.test",
        API_INTERNAL_URL: apiOrigin,
        SENTRY_DSN: "",
        NEXT_PUBLIC_SENTRY_DSN: "",
      },
    },
  ],
});
