import { spawnSync } from "node:child_process";
import { existsSync, readFileSync, readdirSync } from "node:fs";
import { join } from "node:path";

const selected = new Set(process.argv.slice(2));
const scoped = selected.size > 0;
for (const area of ["apps", "packages"]) {
  if (!existsSync(area)) continue;
  for (const entry of readdirSync(area, { withFileTypes: true })) {
    if (!entry.isDirectory()) continue;
    const directory = join(area, entry.name);
    if (scoped && !selected.has(directory)) continue;
    if (!existsSync(join(directory, "tsconfig.json"))) continue;
    const manifest: { name?: string; scripts?: Record<string, string> } = JSON.parse(
      readFileSync(join(directory, "package.json"), "utf8"),
    );
    if (!manifest.scripts?.typecheck?.trim()) {
      console.error(`${manifest.name ?? directory}: отсутствует обязательный script typecheck`);
      process.exit(1);
    }
    const result = spawnSync("bun", ["run", "--cwd", directory, "typecheck"], { stdio: "inherit" });
    if (result.error || result.status !== 0) process.exit(result.status || 1);
    selected.delete(directory);
  }
}
if (selected.size) {
  console.error(`Не найдены TS workspaces: ${[...selected].join(", ")}`);
  process.exit(1);
}
