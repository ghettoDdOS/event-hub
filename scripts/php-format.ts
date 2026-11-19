import { spawnSync } from "node:child_process";
import { existsSync, realpathSync } from "node:fs";
import { resolve, relative, sep } from "node:path";

const mode = process.argv[2];
if (mode !== "fix" && mode !== "check") {
  console.error("Использование: bun scripts/php-format.ts fix|check [staged paths...]");
  process.exit(1);
}
const args = process.argv.slice(3);
let selectedApp: string | undefined;
if (args[0] === "--app") {
  args.shift();
  selectedApp = args.shift();
  if (!selectedApp || !["api", "cms"].includes(selectedApp)) {
    console.error("PHP formatter scope: укажите --app api|cms");
    process.exit(1);
  }
}
const paths = args.filter((path) => path !== "--");
const apps = [
  ["api", process.env.API_IMAGE ?? "eventhub-scaffold-backend-php:8.5.12"],
  [
    "cms",
    "quay.io/bitrix24/php@sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2",
  ],
] as const;

try {
  for (const [app, image] of apps) {
    if (selectedApp && app !== selectedApp) continue;
    const directory = resolve("apps", app);
    const selected: string[] = [];
    for (const path of paths) {
      const file = resolve(path);
      if (!file.startsWith(`${directory}${sep}`)) continue;
      const local = relative(directory, file);
      if (!local.endsWith(".php") && !(app === "api" && local === "bin/console")) continue;
      if (!existsSync(file)) continue;
      if (!realpathSync(file).startsWith(`${realpathSync(directory)}${sep}`)) {
        throw new Error(`PHP formatter: symlink за пределы приложения: ${path}`);
      }
      if (
        local
          .split(sep)
          .some((part) => ["vendor", "bitrix", "upload", "var", "Fixtures"].includes(part))
      )
        continue;
      selected.push(`./${local}`);
    }
    if (paths.length && !selected.length) continue;
    if (!existsSync(resolve(directory, "vendor/bin/php-cs-fixer"))) {
      throw new Error(`${app}: нужен app-local vendor из composer.lock; см. docs/development.md`);
    }
    const args = [
      "run",
      "--rm",
      "--pull=never",
      "--network",
      "none",
      "--user",
      `${process.getuid?.() ?? 1000}:${process.getgid?.() ?? 1000}`,
      "--mount",
      `type=bind,source=${directory},target=/app${mode === "check" ? ",readonly" : ""}`,
      "--mount",
      `type=bind,source=${realpathSync(resolve(directory, "vendor"))},target=/app/vendor,readonly`,
      "--workdir",
      "/app",
      "--entrypoint",
      "php",
      image,
      "vendor/bin/php-cs-fixer",
      "fix",
      "--config=.php-cs-fixer.dist.php",
      "--using-cache=no",
      "--path-mode=intersection",
      "--sequential",
    ];
    // CS Fixer fix can exit 0 for invalid syntax; dry-run exposes the lint failure.
    const targets = paths.length ? selected : ["."];
    const preflight = spawnSync("docker", [...args, "--dry-run", "--diff", "--", ...targets], {
      stdio: "inherit",
    });
    if (preflight.error || ![0, ...(mode === "fix" ? [8] : [])].includes(preflight.status ?? -1)) {
      console.error(`${app}: PHP format/syntax check не пройден; см. docs/development.md`);
      process.exit(preflight.status || 1);
    }
    if (mode === "check" || preflight.status === 0) continue;
    const result = spawnSync("docker", [...args, "--", ...targets], { stdio: "inherit" });
    if (result.error || result.status !== 0) {
      console.error(
        `${app}: PHP formatter не пройден. Нужны Docker и локальный PHP image; см. docs/development.md`,
      );
      process.exit(result.status || 1);
    }
  }
} catch (error) {
  console.error(error instanceof Error ? error.message : "PHP formatter failed");
  process.exit(1);
}
