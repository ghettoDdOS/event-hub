import { fileURLToPath } from "node:url";

import tailwind from "../../apps/docs-ui/node_modules/@tailwindcss/vite/dist/index.mjs";
import react from "../../apps/docs-ui/node_modules/@vitejs/plugin-react/dist/index.js";
import { createServer } from "../../apps/docs-ui/node_modules/vite/dist/node/index.js";

const at = (path) => fileURLToPath(new URL(path, import.meta.url));
const modules = at("../../packages/ui/node_modules/");
const server = await createServer({
  configFile: false,
  root: at("."),
  publicDir: at("../eventhub-calendar/public"),
  cacheDir: at("./node_modules/.vite"),
  plugins: [react(), tailwind()],
  resolve: {
    alias: [
      {
        find: "@eventhub/ui/styles.css",
        replacement: at("../../packages/ui/src/styles/globals.css"),
      },
      {
        find: /^@eventhub\/ui\/(.*)$/,
        replacement: `${at("../../packages/ui/src/components/")}$1.tsx`,
      },
      ...["react", "react-dom", "lucide-react"].map((find) => ({
        find,
        replacement: modules + find,
      })),
    ],
  },
  server: {
    host: "127.0.0.1",
    port: Number(process.env.PORT || 4331),
    strictPort: true,
    fs: { allow: [at("../../")] },
  },
});
await server.listen();
server.printUrls();
