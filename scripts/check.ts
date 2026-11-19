import { spawnSync } from "node:child_process";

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

const checks = [
  "fmt:check",
  "fmt:php:check",
  "lint",
  "lint:php",
  "typecheck",
  "lint:contracts",
  "generate:check",
  "test:unit",
  "test:php:unit",
  "test:browser",
];
// HTTPS smoke covers Web/API; restored CMS acceptance is a separate coordinated gate.
if (full)
  checks.push(
    "test:integration",
    "test:php:integration",
    "test:product:smoke",
    "test:product:https",
    "test:e2e",
  );
for (const script of checks) {
  const result = spawnSync("bun", ["run", script], { stdio: "inherit" });
  if (result.error || result.status !== 0) {
    console.error(`Проверка ${script} не пройдена. См. docs/development.md для prerequisites.`);
    process.exit(result.status || 1);
  }
}
