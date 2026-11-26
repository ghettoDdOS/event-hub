import { readFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";

import tailwindcss from "../../apps/docs-ui/node_modules/@tailwindcss/vite/dist/index.mjs";
import react from "../../apps/docs-ui/node_modules/@vitejs/plugin-react/dist/index.js";
import { themeAt } from "./themes.mjs";

const path = (relative) => fileURLToPath(new URL(relative, import.meta.url));

export default ({ mode }) => ({
  root: path("."),
  cacheDir: path("./node_modules/.vite"),
  resolve: { dedupe: ["react", "react-dom"] },
  plugins: [
    react(),
    tailwindcss(),
    {
      name: "eventhub-local-preview",
      configureServer(server) {
        server.middlewares.use(async (request, response, next) => {
          const url = new URL(request.url, "http://127.0.0.1");
          const built = mode === "preview";
          if (built && /^\/assets\/[\w-]+\.(js|css)$/.test(url.pathname)) {
            try {
              const file = await readFile(path(`./dist${url.pathname}`));
              const type = url.pathname.endsWith(".css") ? "text/css" : "text/javascript";
              response.writeHead(200, { "Content-Type": `${type}; charset=utf-8` }).end(file);
            } catch (error) {
              next(error);
            }
            return;
          }
          const canonical = `${url.pathname}/`;
          if (themeAt(canonical)) {
            response.writeHead(308, { Location: `${canonical}${url.search}` }).end();
            return;
          }
          if (url.pathname !== "/" && !themeAt(url.pathname)) return next();
          try {
            const shell = await readFile(path(built ? "dist/index.html" : "index.html"), "utf8");
            const { renderPreview } = await server.ssrLoadModule("/server.tsx");
            const { lang, theme, font, screen, metadata, status } = renderPreview(url);
            const document = shell
              .replace(
                'lang="ru"',
                `lang="${lang}" data-palette="${theme}" data-typeface="${font}"`,
              )
              .replace("<!-- metadata -->", () => metadata)
              .replace("<!-- screen -->", () => screen);
            const html = built ? document : await server.transformIndexHtml(url.pathname, document);
            response.writeHead(status, { "Content-Type": "text/html; charset=utf-8" }).end(html);
          } catch (error) {
            server.ssrFixStacktrace(error);
            next(error);
          }
        });
      },
    },
  ],
  server: {
    host: "127.0.0.1",
    port: 4327,
    strictPort: true,
    fs: {
      allow: [
        path("."),
        path("../eventhub-catalog/events.mjs"),
        path("../../packages/ui"),
        path("../../node_modules"),
      ],
    },
  },
  ssr: { noExternal: ["@eventhub/ui"] },
});
