import { mkdir, symlink } from "node:fs/promises";
import { fileURLToPath } from "node:url";

const at = (path) => fileURLToPath(new URL(path, import.meta.url));
await mkdir(at("./node_modules/@eventhub/"), { recursive: true });
const links = {
  react: "../../packages/ui/node_modules/react",
  "react-dom": "../../packages/ui/node_modules/react-dom",
  "lucide-react": "../../packages/ui/node_modules/lucide-react",
  "@types": "../../packages/ui/node_modules/@types/",
  "@eventhub/ui": "../../packages/ui/",
};
for (const [name, directory] of Object.entries(links)) {
  try {
    await symlink(at(directory), at(`./node_modules/${name}`), "dir");
  } catch (error) {
    if (error.code !== "EEXIST") throw error;
  }
}

const { build, createServer } =
  await import("../../apps/docs-ui/node_modules/vite/dist/node/index.js");
const configFile = at("./vite.config.mjs");
const development = process.argv.includes("--dev");
if (!development) await build({ configFile });
const server = await createServer({
  configFile,
  mode: development ? "development" : "preview",
  server: { port: Number(process.env.PORT || 4327) },
});
await server.listen();
server.printUrls();
