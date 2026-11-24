import { spawnSync } from "node:child_process";

import { changedPaths } from "./check-changes";
import { pushScripts, scopedChecks } from "./check-scope";

const full = process.argv[2] === "full";
if (full) {
  for (const args of [["info"], ["compose", "version"]]) {
    const result = spawnSync("docker", args, { stdio: "ignore" });
    if (result.error || result.status !== 0) {
      console.error(
        "Полная проверка требует Docker Engine и Compose с доступом к daemon. " +
          "Запустите Docker и проверьте docker info; подготовка стенда: docs/dependencies.md. " +
          "Проверки создают собственные одноразовые Compose-проекты.",
      );
      process.exit(1);
    }
  }
}

try {
  const checks = full
    ? [
        ...pushScripts,
        "test:integration",
        "test:php:integration",
        "test:product:smoke",
        "test:product:https",
        "test:e2e",
      ].map((name) => ["bun", "run", name])
    : scopedChecks(changedPaths(process.argv[2] === "--stdin", process.argv[3]));
  if (!checks.length) console.log("Нет изменений, требующих проверок.");
  const env = { ...process.env };
  if (checks.length) {
    // A Git hook's repository settings must not escape into test repositories.
    const git = spawnSync("git", ["rev-parse", "--local-env-vars"], { encoding: "utf8" });
    if (git.error || git.status !== 0)
      throw new Error("Не удалось определить локальные переменные Git для изоляции проверок.");
    for (const name of git.stdout.trim().split(/\s+/)) delete env[name];
  }
  for (const [command, ...args] of checks) {
    const result = spawnSync(command!, args, { stdio: "inherit", env });
    if (result.error || result.status !== 0) {
      console.error(
        `Проверка ${[command, ...args].join(" ")} не пройдена. См. docs/development.md для prerequisites.`,
      );
      process.exit(result.status || 1);
    }
  }
} catch (error) {
  console.error(error instanceof Error ? error.message : "Check failed");
  process.exit(1);
}
