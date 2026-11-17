import { spawnSync } from "node:child_process";
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");

test("package-local Vitest config owns discovery without fallback running its tests twice", () => {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-vitest-"));
  try {
    symlinkSync(join(root, "node_modules"), join(dir, "node_modules"), "dir");
    copyFileSync(join(root, "vitest.config.ts"), join(dir, "vitest.config.ts"));
    writeFileSync(join(dir, "package.json"), '{"type":"module"}');
    for (const name of ["local", "legacy"]) {
      mkdirSync(join(dir, `packages/${name}/tests/unit`), { recursive: true });
      writeFileSync(
        join(dir, `packages/${name}/tests/unit/sample.test.ts`),
        'import { test, expect } from "vitest"; test("sample", () => expect(1).toBe(1));',
      );
    }
    writeFileSync(
      join(dir, "packages/local/vitest.config.ts"),
      'export default { root: import.meta.dirname, test: { name: "local:unit", include: ["tests/unit/**/*.test.ts"] } };',
    );
    const result = spawnSync(
      join(root, "node_modules/.bin/vitest"),
      ["list", "--filesOnly", "--json"],
      {
        cwd: dir,
        encoding: "utf8",
        env: { PATH: process.env.PATH, HOME: process.env.HOME, NO_COLOR: "1" },
      },
    );
    expect(result.error).toBeUndefined();
    expect(result.status, result.stderr).toBe(0);
    const tests: { projectName: string; file: string }[] = JSON.parse(result.stdout);
    expect(tests.filter((entry) => entry.file.includes("packages/local/"))).toEqual([
      expect.objectContaining({ projectName: "local:unit" }),
    ]);
    expect(tests.filter((entry) => entry.file.includes("packages/legacy/"))).toEqual([
      expect.objectContaining({ projectName: "unit" }),
    ]);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
