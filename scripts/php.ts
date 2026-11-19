import { spawnSync } from "node:child_process";
import { existsSync, realpathSync } from "node:fs";
import { resolve } from "node:path";

function run(command: string, args: string[], capture = false) {
  const result = spawnSync(command, args, {
    encoding: "utf8",
    stdio: capture ? ["ignore", "pipe", "pipe"] : "inherit",
  });
  if (result.error || result.status !== 0) {
    throw new Error(
      `PHP check: ${command} завершился с ошибкой; prerequisites: docs/development.md`,
    );
  }
  return result.stdout;
}

function vendor(app: string) {
  if (!existsSync(`apps/${app}/vendor/autoload.php`))
    throw new Error(
      `${app}: отсутствует vendor; установите зависимости из composer.lock в PHP runtime`,
    );
}

function cmsRuntime() {
  if (!process.env.CMS_ENV_FILE || !existsSync(process.env.CMS_ENV_FILE)) {
    throw new Error(
      "CMS: задайте CMS_ENV_FILE своего подготовленного runtime; см. apps/cms/README.md",
    );
  }
  const container = run(
    "bash",
    ["apps/cms/bin/cms.sh", "compose", "ps", "-q", "cms-php"],
    true,
  ).trim();
  if (!container || container.includes("\n"))
    throw new Error("CMS: требуется один запущенный cms-php своего worktree");
  const mounts: { Source: string; Destination: string }[] = JSON.parse(
    run("docker", ["inspect", "--format", "{{json .Mounts}}", container], true),
  );
  if (
    !mounts.some(
      (mount) =>
        mount.Destination === "/app" &&
        realpathSync(mount.Source) === realpathSync(resolve("apps/cms")),
    )
  )
    throw new Error(
      "CMS: /app runtime не соответствует текущему worktree; чужие контейнеры не используются",
    );
}

try {
  const mode = process.argv[2];
  if (!["lint", "test:unit", "test:integration"].includes(mode ?? ""))
    throw new Error("Использование: bun scripts/php.ts lint|test:unit|test:integration");
  const apps = process.argv.slice(3);
  if (apps.some((app) => !["api", "cms"].includes(app)))
    throw new Error("PHP scope: укажите api|cms");
  const selected = apps.length ? apps : ["api", "cms"];
  run("docker", ["info"], true);
  if (mode === "lint") {
    for (const app of selected) vendor(app);
    if (
      selected.includes("api") &&
      !existsSync("apps/api/var/cache/dev/App_KernelDevDebugContainer.xml")
    )
      throw new Error(
        "API PHPStan: прогрейте dev cache через apps/api/bin/runtime.sh php bin/console cache:warmup --env=dev",
      );
    if (selected.includes("cms")) cmsRuntime();
    for (const app of selected) run("bun", ["run", "--cwd", `apps/${app}`, "lint"]);
  } else if (mode === "test:unit") {
    for (const app of selected) vendor(app);
    for (const app of selected) run("bun", ["run", "--cwd", `apps/${app}`, "test:unit"]);
  } else {
    if (selected.includes("cms")) {
      vendor("cms");
      cmsRuntime();
    }
    // API's owner provisions a unique test DB/SMTP project; never use the product DB.
    if (selected.includes("api")) run("bun", ["run", "--cwd", "apps/api", "test:isolated"]);
    if (selected.includes("cms")) {
      run("bun", ["run", "--cwd", "apps/cms", "test:integration"]);
      run("bun", ["run", "--cwd", "apps/cms", "test:runtime"]);
    }
  }
} catch (error) {
  console.error(error instanceof Error ? error.message : "PHP check failed");
  process.exit(1);
}
