import { spawnSync } from "node:child_process";
import {
  copyFileSync,
  existsSync,
  mkdtempSync,
  mkdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

import { scopedChecks } from "../../scripts/check-scope";

const pushChecks = [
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

function check(full = false, failing?: string, files = ["package.json"], hookContext = false) {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-check-"));
  try {
    copyFileSync(resolve(import.meta.dirname, "../../scripts/check.ts"), join(dir, "check.ts"));
    for (const name of ["check-scope.ts", "check-changes.ts"]) {
      const source = resolve(import.meta.dirname, "../../scripts", name);
      if (existsSync(source)) copyFileSync(source, join(dir, name));
    }
    const scripts = Object.fromEntries(
      [
        ...pushChecks,
        "test:integration",
        "test:php:integration",
        "test:product:smoke",
        "test:product:https",
        "test:e2e",
        "typecheck:tooling",
      ].map((name) => [name, `bun fixture.ts ${name}`]),
    );
    writeFileSync(join(dir, "package.json"), JSON.stringify({ scripts }));
    writeFileSync(
      join(dir, "fixture.ts"),
      `const name = process.argv[2]; console.log("CHECK:" + name); console.log("ARGS:" + name + ":" + JSON.stringify(process.argv.slice(3))); console.log("GIT_CONTEXT:" + Boolean(process.env.GIT_DIR || process.env.GIT_WORK_TREE)); process.exit(name === ${JSON.stringify(failing ?? "")} ? 7 : 0);\n`,
    );
    mkdirSync(join(dir, "scripts"));
    writeFileSync(
      join(dir, "scripts/typecheck.ts"),
      'console.log("CHECK:typecheck"); console.log("TYPES:" + JSON.stringify(process.argv.slice(2)));\n',
    );
    mkdirSync(join(dir, "bin"));
    writeFileSync(join(dir, "bin/docker"), "#!/bin/sh\nexit 0\n", { mode: 0o755 });
    const git = (...args: string[]) => {
      const result = spawnSync("git", args, {
        cwd: dir,
        encoding: "utf8",
        env: {
          ...process.env,
          GIT_CONFIG_COUNT: "1",
          GIT_CONFIG_KEY_0: "core.hooksPath",
          GIT_CONFIG_VALUE_0: "/dev/null",
        },
      });
      expect(result.status, result.stdout + result.stderr).toBe(0);
      return result.stdout.trim();
    };
    git("init", "--quiet");
    git("config", "user.name", "Check Test");
    git("config", "user.email", "check@example.test");
    git("add", ".");
    git("commit", "--quiet", "-m", "test: base");
    const base = git("rev-parse", "HEAD");
    for (const file of files) {
      mkdirSync(join(dir, file, ".."), { recursive: true });
      const path = join(dir, file);
      writeFileSync(path, existsSync(path) ? readFileSync(path, "utf8") + "\n" : "{}\n");
    }
    git("add", ".");
    git("commit", "--quiet", "--allow-empty", "-m", "test: change");
    const head = git("rev-parse", "HEAD");
    return spawnSync("bun", [join(dir, "check.ts"), ...(full ? ["full"] : ["--stdin", "origin"])], {
      cwd: dir,
      encoding: "utf8",
      input: `refs/heads/master ${head} refs/heads/master ${base}\n`,
      env: {
        ...process.env,
        PATH: `${join(dir, "bin")}:${process.env.PATH}`,
        ...(hookContext ? { GIT_DIR: join(dir, ".git"), GIT_WORK_TREE: dir } : {}),
      },
    });
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

function executed(stdout: string) {
  return stdout.split("\n").filter((line) => line.startsWith("CHECK:"));
}

test("documentation-only push runs formatting without PHP or browser prerequisites", () => {
  const result = check(false, undefined, ["docs/decisions.md", "apps/api/AGENTS.md"]);
  expect(result.error).toBeUndefined();
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual(["CHECK:fmt:check"]);
  expect(result.stdout).toContain('ARGS:fmt:check:["--","apps/api/AGENTS.md","docs/decisions.md"]');
});

test("pre-push uses its Git context for scope but does not pass it to checks", () => {
  const result = check(false, undefined, ["docs/decisions.md"], true);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual(["CHECK:fmt:check"]);
  expect(result.stdout).toContain("GIT_CONTEXT:false");
});

test.each(["api", "cms"])("PHP %s push checks only its own application", (app) => {
  const result = check(false, undefined, [`apps/${app}/src/Changed.php`]);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual([
    "CHECK:fmt:php:check",
    "CHECK:lint:php",
    "CHECK:test:php:unit",
  ]);
  expect(result.stdout).toContain(`ARGS:fmt:php:check:["--app","${app}"]`);
  expect(result.stdout).toContain(`ARGS:lint:php:["${app}"]`);
  expect(result.stdout).toContain(`ARGS:test:php:unit:["${app}"]`);
});

test("UI changes check consumers but do not require PHP or code generation", () => {
  const result = check(false, undefined, ["packages/ui/src/components/button.tsx"]);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual([
    "CHECK:fmt:check",
    "CHECK:lint",
    "CHECK:typecheck",
    "CHECK:test:unit",
    "CHECK:test:browser",
  ]);
  expect(result.stdout).toContain('TYPES:["apps/docs-ui","apps/web","packages/ui"]');
  expect(result.stdout).toContain('ARGS:test:browser:["apps/docs-ui","apps/web"]');
});

test("payment contract changes do not regenerate the unrelated EventHub client", () => {
  const result = check(false, undefined, [
    "packages/contracts/payment-gateway/openapi/paths/health.yaml",
  ]);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual([
    "CHECK:fmt:check",
    "CHECK:lint",
    "CHECK:typecheck",
    "CHECK:lint:contracts",
    "CHECK:test:integration",
  ]);
  expect(result.stdout).toContain('TYPES:["apps/payment-gateway"]');
});

test("check runner edits run tooling regressions without product runtimes", () => {
  const result = check(false, undefined, ["scripts/check.ts"]);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual([
    "CHECK:fmt:check",
    "CHECK:lint",
    "CHECK:typecheck:tooling",
    "CHECK:test:integration",
  ]);
  expect(result.stdout).toContain("infra/tests/check-command.test.ts");
  expect(result.stdout).not.toContain("php-hooks.test.ts");
});

test("EventHub contract changes check API and client consumers, but not CMS", () => {
  const checks = scopedChecks(["packages/contracts/eventhub/openapi/openapi.yaml"]);
  expect(checks).toContainEqual(["bun", "run", "lint:contracts"]);
  expect(checks).toContainEqual(["bun", "run", "generate:check"]);
  expect(checks).toContainEqual(["bun", "scripts/typecheck.ts", "apps/web", "packages/api-client"]);
  expect(checks).toContainEqual(["bun", "run", "lint:php", "api"]);
  expect(checks.flat()).not.toContain("cms");
});

test("gateway payload schema changes also check EventHub's signed callback contract", () => {
  const checks = scopedChecks([
    "packages/contracts/payment-gateway/openapi/components/schemas/Money.yaml",
  ]);
  expect(checks).toContainEqual(["bun", "run", "lint:contracts"]);
  expect(checks).toContainEqual(["bun", "run", "generate:check"]);
  expect(checks).toContainEqual(["bun", "run", "lint:php", "api"]);
  expect(checks).toContainEqual(["bun", "run", "test:integration", "apps/payment-gateway"]);
  expect(checks.flat()).not.toContain("cms");
});

test("API client transport changes check web as well as the client", () => {
  const checks = scopedChecks(["packages/api-client/src/transport.ts"]);
  expect(checks).toContainEqual(["bun", "run", "test:unit", "apps/web", "packages/api-client"]);
  expect(checks).toContainEqual(["bun", "run", "test:browser", "apps/web"]);
  expect(checks.flat()).not.toContain("lint:php");
});

test("shared TS presets check every TypeScript owner without PHP", () => {
  const checks = scopedChecks(["packages/typescript-config/node.json"]);
  expect(checks).toContainEqual([
    "bun",
    "scripts/typecheck.ts",
    "apps/docs-ui",
    "apps/mail-chaos",
    "apps/partner-api",
    "apps/payment-gateway",
    "apps/web",
    "packages/api-client",
    "packages/mock-support",
    "packages/test-support",
    "packages/ui",
  ]);
  expect(checks).toContainEqual(["bun", "run", "typecheck:tooling"]);
  expect(checks.flat()).not.toContain("lint:php");
});

test("formatter and linter policy changes check all files in their responsibility", () => {
  expect(scopedChecks([".oxfmtrc.json"])).toContainEqual(["bun", "run", "fmt:check"]);
  expect(scopedChecks(["oxlint.config.ts"])).toContainEqual(["bun", "run", "lint"]);
});

test("new workspaces cannot silently bypass checks without an ownership rule", () => {
  expect(() => scopedChecks(["apps/new-service/src/index.ts"])).toThrow("apps/new-service");
});

test("shared test helpers also check the infrastructure suites that import them", () => {
  const checks = scopedChecks(["packages/test-support/helpers.ts"]);
  const integration = checks.find((command) => command[2] === "test:integration");
  expect(integration).toEqual(
    expect.arrayContaining([
      "infra/tests/lifecycle.test.ts",
      "infra/tests/mail.test.ts",
      "infra/tests/production.test.ts",
      "apps/mail-chaos",
      "apps/partner-api",
      "apps/payment-gateway",
    ]),
  );
  expect(integration).not.toContain("infra/tests/php-hooks.test.ts");
});

test("full checks add isolated PHP, real HTTPS smoke and fixture web E2E", () => {
  const result = check(true);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(executed(result.stdout)).toEqual(
    [
      ...pushChecks,
      "test:integration",
      "test:php:integration",
      "test:product:smoke",
      "test:product:https",
      "test:e2e",
    ].map((name) => `CHECK:${name}`),
  );
});

test("root HTTPS command invokes the delivered backend runner", () => {
  const manifest = JSON.parse(
    readFileSync(resolve(import.meta.dirname, "../../package.json"), "utf8"),
  );
  expect(manifest.scripts["test:product:https"]).toBe("bash apps/api/bin/test-product-https.sh");
  expect(manifest.scripts["test:product:preflight"]).toBe(
    "bash apps/api/bin/test-product-preflight.sh",
  );
  expect(manifest.scripts["test:product:smoke"]).toContain("bun run test:product:preflight &&");
});

test("failed HTTPS smoke stops the full check before fixture E2E", () => {
  const result = check(true, "test:product:https");
  expect(result.status).toBe(7);
  expect(result.stdout).toContain("CHECK:test:product:https");
  expect(result.stdout).not.toContain("CHECK:test:e2e");
});

test("failed freshness propagates its exit status and prevents subsequent suites", () => {
  const result = check(false, "generate:check");
  expect(result.status).toBe(7);
  expect(result.stdout).toContain("CHECK:generate:check");
  expect(result.stdout).not.toContain("CHECK:test:");
});
