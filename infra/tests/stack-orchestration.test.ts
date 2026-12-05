import { spawnSync } from "node:child_process";
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");

function runStack(action: string, settings = "", failures = "", cmsState = "empty") {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-stack-test-"));
  try {
    mkdirSync(join(dir, "scripts"));
    mkdirSync(join(dir, "apps/cms/bin"), { recursive: true });
    copyFileSync(join(root, "scripts/stack.sh"), join(dir, "scripts/stack.sh"));
    copyFileSync(join(root, "Makefile"), join(dir, "Makefile"));
    const trace = join(dir, "trace");
    const envFile = join(dir, "operator env");
    writeFileSync(trace, "");
    writeFileSync(join(dir, "start.tar.gz"), "");
    writeFileSync(join(dir, "composer.phar"), "");
    writeFileSync(
      envFile,
      `PRODUCT_PROJECT=bootstrap-product
DEPENDENCY_PROJECT=bootstrap-dependencies
PRODUCT_ENV_FILE=.env
CMS_ENV_FILE=.env
DEPENDENCY_ENV_FILE=.env
CMS_START_ARTIFACT=start.tar.gz
CMS_COMPOSER_PHAR=composer.phar
CMS_ACCEPT_LICENSE=yes
EVENTHUB_FIXTURE_PASSWORD=fixture-test-secret
${settings}
`,
    );
    for (const [file, runner, routing] of [
      ["scripts/product.sh", "product", "${PRODUCT_PROJECT}:${PRODUCT_ENV_FILE}"],
      ["scripts/dependencies.sh", "dependencies", "${PROJECT}:${ENV_FILE}"],
      ["apps/cms/bin/cms.sh", "cms", "${CMS_PROJECT_NAME}:${CMS_ENV_FILE}"],
    ]) {
      writeFileSync(
        join(dir, file),
        `printf '%s\\t%s\\t%s\\n' '${runner}' "${routing}" "$*" >> "$TRACE"
case "|$FAILURES|" in
  *"|${runner}:$*"*) exit 7 ;;
esac
if [[ '${runner}' == cms && "$*" == volume-state ]]; then
  printf '%s\\n' "$CMS_STATE"
  exit
fi
printf '%s %s\\n' '${runner}' "$*"
`,
      );
    }
    const result = spawnSync("make", [`stack-${action}`], {
      cwd: dir,
      encoding: "utf8",
      env: {
        PATH: process.env.PATH,
        EVENTHUB_ENV_FILE: envFile,
        TRACE: trace,
        FAILURES: failures,
        CMS_STATE: cmsState,
      },
    });
    const calls = readFileSync(trace, "utf8")
      .trim()
      .split("\n")
      .filter(Boolean)
      .map((line) => {
        const [runner, target, args] = line.split("\t");
        const project = runner === "dependencies" ? "bootstrap-dependencies" : "bootstrap-product";
        expect(target).toBe(`${project}:${envFile}`);
        return `${runner} ${args}`;
      });
    expect(result.error).toBeUndefined();
    expect(result.stdout + result.stderr).not.toContain("fixture-test-secret");
    return { ...result, calls };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

test("full startup validates configuration and passes one env through each stage", () => {
  const result = runStack("up", "", "cms:tools-ready");
  expect(result.status, result.stderr).toBe(0);
  expect(result.calls).toEqual([
    "product config",
    "cms volume-state",
    "dependencies up",
    "cms bootstrap start.tar.gz",
    "cms tools-ready",
    "cms install-tools composer.phar",
    "cms migrations install",
    "cms migrations up",
    "cms fixtures",
    "cms content-ready",
    "product up",
  ]);
});

test.each([
  ["MODE=dev", "MODE"],
  ["PRODUCT_STACK=api", "PRODUCT_STACK"],
  ["DEPENDENCY_PROJECT=bootstrap-product", "projects"],
  ["CMS_PROJECT_NAME=unrelated", "CMS_PROJECT_NAME"],
  ["DEPENDENCY_NETWORK=unrelated", "DEPENDENCY_NETWORK"],
  ["TLS_CA_FILE=missing", "TLS_CA_FILE"],
  ["EVENTHUB_INSTALL_FIXTURES=maybe", "EVENTHUB_INSTALL_FIXTURES"],
  ["EVENTHUB_FIXTURE_PASSWORD=short", "EVENTHUB_FIXTURE_PASSWORD"],
])("rejects invalid configuration before calling runners (%s)", (settings, field) => {
  const result = runStack("up", settings);
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain(field);
  expect(result.calls).toEqual([]);
});

test("invalid product configuration prevents startup", () => {
  const result = runStack("up", "", "product:config");
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain("product config");
  expect(result.calls).toEqual(["product config"]);
});

test.each([
  ["CMS_START_ARTIFACT=missing", "CMS_START_ARTIFACT"],
  ["CMS_COMPOSER_PHAR=missing", "CMS_COMPOSER_PHAR"],
  ["CMS_ACCEPT_LICENSE=no", "CMS_ACCEPT_LICENSE"],
])("clean startup checks its prerequisites before changing the stack (%s)", (settings, field) => {
  const result = runStack("up", settings);
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain(field);
  expect(result.calls).toEqual(["product config", "cms volume-state"]);
});

test("failed CMS bootstrap does not proceed to schema or product startup", () => {
  const result = runStack("up", "", "cms:bootstrap start.tar.gz");
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain("CMS bootstrap");
  expect(result.calls).toEqual([
    "product config",
    "cms volume-state",
    "dependencies up",
    "cms bootstrap start.tar.gz",
  ]);
});

test("resumes a confirmed CMS after bootstrap without requiring the installer again", () => {
  const result = runStack(
    "up",
    "CMS_START_ARTIFACT=\nCMS_ACCEPT_LICENSE=no",
    "cms:tools-ready",
    "existing",
  );
  expect(result.status, result.stderr).toBe(0);
  expect(result.calls).toEqual([
    "product config",
    "cms volume-state",
    "dependencies up",
    "cms compose up -d --wait --wait-timeout 120 cms-db cms-php",
    "cms core-ready",
    "cms tools-ready",
    "cms install-tools composer.phar",
    "cms migrations install",
    "cms migrations up",
    "cms fixtures",
    "cms content-ready",
    "product up",
  ]);
});

test("migration failure stops product startup and the next run retries without bootstrap", () => {
  const result = runStack("up", "", "cms:migrations up", "existing");
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain("CMS apply migrations");
  expect(result.calls.at(-1)).toBe("cms migrations up");
  expect(result.calls).not.toContain("cms bootstrap start.tar.gz");
  const retry = runStack("up", "CMS_COMPOSER_PHAR=", "", "existing");
  expect(retry.status, retry.stderr).toBe(0);
  expect(retry.calls).toContain("cms migrations up");
  expect(retry.calls).not.toContain("cms bootstrap start.tar.gz");
  expect(retry.calls.at(-1)).toBe("product up");
});

test("repeat startup with fixtures disabled still applies schema without touching demo data", () => {
  const result = runStack(
    "up",
    "EVENTHUB_INSTALL_FIXTURES=no\nEVENTHUB_FIXTURE_PASSWORD=",
    "",
    "existing",
  );
  expect(result.status, result.stderr).toBe(0);
  expect(result.calls.slice(-3)).toEqual(["cms migrations up", "cms content-ready", "product up"]);
});

function runProduct(
  fixtures: "yes" | "no",
  options: {
    failDemo?: boolean;
    before?: number;
    after?: number;
    sync?: string;
    syncExit?: number;
    catalog?: "complete" | "missing" | "wrong-price";
  } = {},
) {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-product-fixtures-test-"));
  try {
    mkdirSync(join(dir, "scripts"));
    copyFileSync(join(root, "scripts/product.sh"), join(dir, "scripts/product.sh"));
    const trace = join(dir, "trace");
    const envFile = join(dir, "env");
    writeFileSync(trace, "");
    writeFileSync(envFile, "");
    writeFileSync(
      join(dir, "docker"),
      `#!/usr/bin/env bash
printf '%s\\n' "$*" >> "$TRACE"
if [[ " $* " == *' config --format json '* ]]; then
  printf '%s\\n' '{"services":{"edge":{"environment":{"WEB_HOST":"eventhub.example.test","API_HOST":"api.eventhub.example.test","CMS_HOST":"cms.example.test"}},"api":{"environment":{"WEB_ORIGIN":"https://eventhub.example.test:8443","SESSION_COOKIE_DOMAIN":"eventhub.example.test","CMS_API_URL":"https://cms.example.test:8443"}},"web":{"environment":{"NEXT_PUBLIC_API_URL":"https://api.eventhub.example.test:8443"}}}}'
fi
case " $* " in
  *' /app/bootstrap/migrations.php demo '*) [[ "$FAIL_DEMO" != yes ]] || exit 7 ;;
  *' app:content:status '*)
    if [[ -f "$TRACE.synced" ]]; then generation=$AFTER; else generation=$BEFORE; fi
    printf '{"generation":%s}\\n' "$generation"
    ;;
  *' app:content:sync '*)
    touch "$TRACE.synced"
    printf '{"result":"%s"}\\n' "$SYNC_RESULT"
    exit "$SYNC_EXIT"
    ;;
  *'/api/events?'*'q=Engineering%20workshop'*)
    printf '%s\\n' '{"items":[{"title":"Engineering workshop","priceMinor":150000}]}'
    ;;
  *'/api/events?'*'q=Open%20meetup'*)
    case "$CATALOG" in
      complete) printf '%s\\n' '{"items":[{"title":"Open meetup","priceMinor":0}]}' ;;
      missing) printf '%s\\n' '{"items":[]}' ;;
      wrong-price) printf '%s\\n' '{"items":[{"title":"Open meetup","priceMinor":100}]}' ;;
    esac
    ;;
esac
`,
      { mode: 0o700 },
    );
    const result = spawnSync("bash", ["scripts/product.sh", "up"], {
      cwd: dir,
      encoding: "utf8",
      env: {
        PATH: `${dir}:${process.env.PATH}`,
        TRACE: trace,
        FAIL_DEMO: options.failDemo ? "yes" : "no",
        BEFORE: String(options.before ?? 0),
        AFTER: String(options.after ?? 1),
        SYNC_RESULT: options.sync ?? "applied",
        SYNC_EXIT: String(options.syncExit ?? 0),
        CATALOG: options.catalog ?? "complete",
        MODE: "prod",
        PRODUCT_STACK: "full",
        PRODUCT_PROJECT: "bootstrap-product",
        DEPENDENCY_PROJECT: "bootstrap-dependencies",
        PRODUCT_ENV_FILE: envFile,
        CMS_ENV_FILE: envFile,
        EVENTHUB_STACK_DEPENDENCIES_READY: "yes",
        EVENTHUB_INSTALL_FIXTURES: fixtures,
      },
    });
    expect(result.error).toBeUndefined();
    return { ...result, calls: readFileSync(trace, "utf8").trim().split("\n") };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

test("product starts the API and HTTPS before assigned demo content and imports after it", () => {
  const result = runProduct("yes");
  expect(result.status, result.stderr).toBe(0);
  const phase = (fragment: string) => result.calls.findIndex((call) => call.includes(fragment));
  const seed = phase("app:fixtures:install");
  const edge = phase("up -d web edge");
  const demo = phase("/app/bootstrap/migrations.php demo");
  const sync = phase("app:content:sync");
  expect(seed).toBeGreaterThan(-1);
  expect(edge).toBeGreaterThan(seed);
  expect(demo).toBeGreaterThan(edge);
  expect(result.calls[demo]).toContain("EVENTHUB_INSTALL_FIXTURES=yes");
  expect(sync).toBeGreaterThan(demo);
  expect(result.stdout).toContain("fresh");
  expect(result.calls.filter((call) => call.includes("/api/events?"))).toHaveLength(2);
  expect(phase("/api/events?")).toBeGreaterThan(sync);
});

test("a failed demo organizer setup stops startup before content import", () => {
  const result = runProduct("yes", { failDemo: true });
  expect(result.status).toBe(7);
  expect(result.stderr).toContain("CMS demo content");
  expect(result.calls.some((call) => call.includes("app:content:sync"))).toBe(false);
});

test("product startup skips CMS demo content when fixtures are disabled", () => {
  const result = runProduct("no");
  expect(result.status, result.stderr).toBe(0);
  expect(result.calls.some((call) => call.includes("/app/bootstrap/migrations.php demo"))).toBe(
    false,
  );
  expect(result.calls.some((call) => call.includes("app:content:sync"))).toBe(true);
  expect(result.calls.some((call) => call.includes("/api/events?"))).toBe(false);
});

test.each([
  { sync: "applied", syncExit: 0 },
  { sync: "upstream_unavailable", syncExit: 1 },
])("initial import fails without an accepted generation ($sync)", ({ sync, syncExit }) => {
  const result = runProduct("yes", { sync, syncExit, after: 0 });
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain("no accepted generation");
  expect(result.stdout).not.toContain("fresh");
});

test.each(["missing", "wrong-price"] as const)(
  "initial fixture import fails when the demo catalog is %s",
  (catalog) => {
    const result = runProduct("yes", { catalog });
    expect(result.status).not.toBe(0);
    expect(result.stderr).toContain("demo catalog");
  },
);

test("repeat startup reports a degraded accepted generation when CMS is unavailable", () => {
  const result = runProduct("yes", {
    before: 3,
    after: 3,
    sync: "upstream_unavailable",
    syncExit: 1,
  });
  expect(result.status, result.stderr).toBe(0);
  expect(result.stderr).toContain("degraded");
  expect(result.stderr).toContain("generation 3");
  expect(result.stdout).not.toContain("fresh");
  expect(result.calls.some((call) => call.includes("/api/events?"))).toBe(false);
});

test("repeat startup with a successful sync does not require the original demo titles", () => {
  const result = runProduct("yes", { before: 3, after: 4, catalog: "missing" });
  expect(result.status, result.stderr).toBe(0);
  expect(result.stdout).toContain("fresh");
  expect(result.calls.some((call) => call.includes("/api/events?"))).toBe(false);
});

test.each(["invalid_snapshot", "storage_unavailable", "busy", "upstream_unavailable"])(
  "repeat startup does not hide an unconfirmed sync (%s)",
  (sync) => {
    const result = runProduct("yes", { before: 3, after: 0, sync, syncExit: 1 });
    expect(result.status).not.toBe(0);
    expect(result.stdout).not.toContain("fresh");
    expect(result.stderr).not.toContain("degraded");
  },
);

test.each(["invalid_snapshot", "storage_unavailable", "busy"])(
  "an existing generation does not mask an unconfirmed sync (%s)",
  (sync) => {
    const result = runProduct("yes", {
      before: 3,
      after: 3,
      sync,
      syncExit: sync === "busy" ? 0 : 1,
    });
    expect(result.status).not.toBe(0);
    expect(result.stdout).not.toContain("fresh");
    expect(result.stderr).not.toContain("degraded");
  },
);

test.each([
  ["cms:volume-state", "cms volume-state"],
  ["cms:core-ready", "cms core-ready"],
])("unconfirmed CMS state never falls back to bootstrap (%s)", (failures, lastStage) => {
  const result = runStack("up", "", failures, "existing");
  expect(result.status).not.toBe(0);
  expect(result.calls.at(-1)).toBe(lastStage);
  expect(result.calls).not.toContain("cms bootstrap start.tar.gz");
});

test("shutdown stops product before dependencies without requesting volume deletion", () => {
  const result = runStack("down");
  expect(result.status, result.stderr).toBe(0);
  expect(result.calls).toEqual(["product down", "dependencies down"]);
});

test.each(["ps", "logs"])("stack-%s reports both projects even if one runner fails", (action) => {
  const success = runStack(action);
  expect(success.status, success.stderr).toBe(0);
  expect(success.stdout).toContain(`dependencies ${action}`);
  expect(success.stdout).toContain(`product ${action}`);

  const failure = runStack(action, "", `dependencies:${action}`);
  expect(failure.status).not.toBe(0);
  expect(failure.calls).toEqual([`dependencies ${action}`, `product ${action}`]);
});
