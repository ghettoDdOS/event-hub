import { spawnSync } from "node:child_process";
import { copyFileSync, mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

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

function check(full = false, failing?: string) {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-check-"));
  try {
    copyFileSync(resolve(import.meta.dirname, "../../scripts/check.ts"), join(dir, "check.ts"));
    const scripts = Object.fromEntries(
      [
        ...pushChecks,
        "test:integration",
        "test:php:integration",
        "test:product:smoke",
        "test:product:https",
        "test:e2e",
      ].map((name) => [
        name,
        `bun -e 'console.log("CHECK:${name}"); process.exit(${name === failing ? 7 : 0})'`,
      ]),
    );
    writeFileSync(join(dir, "package.json"), JSON.stringify({ scripts }));
    mkdirSync(join(dir, "bin"));
    writeFileSync(join(dir, "bin/docker"), "#!/bin/sh\nexit 0\n", { mode: 0o755 });
    return spawnSync("bun", [join(dir, "check.ts"), ...(full ? ["full"] : [])], {
      cwd: dir,
      encoding: "utf8",
      env: { ...process.env, PATH: `${join(dir, "bin")}:${process.env.PATH}` },
    });
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

test("push checks include PHP analysis/unit and freshness without product side effects", () => {
  const result = check();
  expect(result.error).toBeUndefined();
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim().split("\n")).toEqual(pushChecks.map((name) => `CHECK:${name}`));
});

test("full checks add isolated PHP, real HTTPS smoke and fixture web E2E", () => {
  const result = check(true);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(result.stdout.trim().split("\n")).toEqual(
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
