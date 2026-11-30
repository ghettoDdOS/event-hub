import { fileURLToPath } from "node:url";

import { playwright } from "@vitest/browser-playwright";
import { defineConfig } from "vitest/config";

const root = fileURLToPath(new URL(".", import.meta.url));

export default defineConfig({
  root,
  test: {
    allowOnly: false,
    retry: 0,
    projects: [
      {
        root,
        test: { name: "web:unit", environment: "node", include: ["tests/unit/**/*.test.ts"] },
      },
      {
        root,
        define: {
          "process.env.NEXT_PUBLIC_API_URL": JSON.stringify("https://api.fixture.test"),
        },
        resolve: { dedupe: ["react", "react-dom"] },
        optimizeDeps: {
          include: [
            "@eventhub/ui > @base-ui/react/checkbox",
            "@eventhub/ui > @base-ui/react/dialog",
            "@eventhub/ui > @base-ui/react/select",
            "next-intl/routing",
            "react",
            "react-dom",
            "react-dom/client",
            "react/jsx-dev-runtime",
          ],
        },
        test: {
          name: "web:browser",
          include: ["tests/browser/**/*.test.tsx"],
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
