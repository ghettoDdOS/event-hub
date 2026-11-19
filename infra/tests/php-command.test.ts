import { spawnSync } from "node:child_process";
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

function lint(options: {
  cache?: boolean;
  env?: boolean;
  ownMount?: boolean;
  dockerUnavailable?: boolean;
  mode?: string;
  app?: string;
}) {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-php-command-"));
  try {
    copyFileSync(resolve(import.meta.dirname, "../../scripts/php.ts"), join(dir, "php.ts"));
    for (const app of ["api", "cms"]) {
      if (options.app && options.app !== app) continue;
      mkdirSync(join(dir, `apps/${app}/vendor`), { recursive: true });
      writeFileSync(join(dir, `apps/${app}/vendor/autoload.php`), "<?php\n");
      writeFileSync(
        join(dir, `apps/${app}/package.json`),
        JSON.stringify({
          scripts: {
            lint: `bun -e 'console.log("EXECUTED_LINT:${app}")'`,
            ...(options.app ? { "test:unit": `bun -e 'console.log("EXECUTED_UNIT:${app}")'` } : {}),
          },
        }),
      );
    }
    mkdirSync(join(dir, "apps/api/var/cache/dev"), { recursive: true });
    if (options.cache)
      writeFileSync(
        join(dir, "apps/api/var/cache/dev/App_KernelDevDebugContainer.xml"),
        "<container/>",
      );
    mkdirSync(join(dir, "apps/cms/bin"), { recursive: true });
    writeFileSync(
      join(dir, "apps/cms/bin/cms.sh"),
      "#!/bin/sh\nprintf 'fixture-cms-container\\n'\n",
    );
    mkdirSync(join(dir, "bin"));
    writeFileSync(
      join(dir, "bin/docker"),
      `#!/usr/bin/env node
if (${Boolean(options.dockerUnavailable)}) process.exit(1);
if (process.argv[2] === "inspect") console.log(JSON.stringify([{
  Source: ${JSON.stringify(options.ownMount ? join(dir, "apps/cms") : tmpdir())},
  Destination: "/app"
}]));
`,
      { mode: 0o755 },
    );
    const envFile = join(dir, "private.env");
    writeFileSync(envFile, "CMS_DB_PASSWORD=never-print-this-test-value\n");
    return spawnSync(
      "bun",
      ["php.ts", options.mode ?? "lint", ...(options.app ? [options.app] : [])],
      {
        cwd: dir,
        encoding: "utf8",
        env: {
          ...process.env,
          PATH: `${join(dir, "bin")}:${process.env.PATH}`,
          CMS_ENV_FILE: options.env ? envFile : "",
        },
      },
    );
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

test("unavailable Docker fails without a host PHP fallback", () => {
  const result = lint({ dockerUnavailable: true });
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("docker");
  expect(result.stderr).toContain("prerequisites");
  expect(result.stdout).not.toContain("EXECUTED_LINT");
});

test("a missing mandatory app script fails instead of skipping the application", () => {
  const result = lint({ mode: "test:unit" });
  expect(result.status).toBe(1);
  expect(result.stderr).toContain('Script not found "test:unit"');
});

test("PHPStan missing dev XML fails explicitly before invoking application checks", () => {
  const result = lint({});
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("прогрейте dev cache");
  expect(result.stdout).not.toContain("EXECUTED_LINT");
});

test("missing CMS env fails without accepting API-only PHP analysis as success", () => {
  const result = lint({ cache: true });
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("CMS_ENV_FILE");
  expect(result.stdout).not.toContain("EXECUTED_LINT");
});

test("CMS runtime mounted from another worktree is rejected without running analysis", () => {
  const result = lint({ cache: true, env: true });
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("не соответствует текущему worktree");
  expect(result.stdout).not.toContain("EXECUTED_LINT");
  expect(result.stdout + result.stderr).not.toContain("never-print-this-test-value");
});

test("own runtime dispatches both app-local analysis scripts", () => {
  const result = lint({ cache: true, env: true, ownMount: true });
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim().split("\n")).toEqual(["EXECUTED_LINT:api", "EXECUTED_LINT:cms"]);
  expect(result.stdout + result.stderr).not.toContain("never-print-this-test-value");
});

test("API-only analysis does not require CMS vendor or runtime", () => {
  const result = lint({ app: "api", cache: true });
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim()).toBe("EXECUTED_LINT:api");
});

test("CMS-only analysis does not require API vendor or dev cache", () => {
  const result = lint({ app: "cms", env: true, ownMount: true });
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim()).toBe("EXECUTED_LINT:cms");
});

test.each(["api", "cms"])("%s-only unit tests do not require the other vendor", (app) => {
  const result = lint({ app, mode: "test:unit" });
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim()).toBe(`EXECUTED_UNIT:${app}`);
});

test("unknown PHP scope fails instead of silently checking nothing", () => {
  const result = lint({ app: "unknown" });
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("api|cms");
});

test.each(["api", "cms"])("scoped %s format check needs only its own vendor", (app) => {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-php-format-scope-"));
  try {
    mkdirSync(join(dir, `apps/${app}/vendor/bin`), { recursive: true });
    writeFileSync(join(dir, `apps/${app}/vendor/bin/php-cs-fixer`), "");
    mkdirSync(join(dir, "bin"));
    writeFileSync(join(dir, "bin/docker"), "#!/bin/sh\nprintf '%s\\n' \"$@\"\n", { mode: 0o755 });
    const result = spawnSync(
      "bun",
      [resolve(import.meta.dirname, "../../scripts/php-format.ts"), "check", "--app", app],
      {
        cwd: dir,
        encoding: "utf8",
        env: { ...process.env, PATH: `${join(dir, "bin")}:${process.env.PATH}` },
      },
    );
    expect(result.status, result.stdout + result.stderr).toBe(0);
    expect(result.stdout).toContain(`source=${dir}/apps/${app},target=/app,readonly`);
    expect(result.stdout).toContain("--dry-run");
    expect(result.stdout).toContain("--\n.\n");
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
