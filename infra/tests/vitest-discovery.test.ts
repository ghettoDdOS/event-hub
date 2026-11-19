import { spawnSync } from "node:child_process";
import {
  copyFileSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");

test.each([
  ["test:unit", ["unit"]],
  ["test:browser", ["browser", "storybook"]],
  ["test:integration", ["integration"]],
] as const)("%s selects nested workspace projects exactly once", (command, modes) => {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-vitest-nested-"));
  try {
    symlinkSync(join(root, "node_modules"), join(dir, "node_modules"), "dir");
    copyFileSync(join(root, "vitest.config.ts"), join(dir, "vitest.config.ts"));
    const manifest = JSON.parse(readFileSync(join(root, "package.json"), "utf8"));
    writeFileSync(join(dir, "package.json"), JSON.stringify(manifest));
    const app = join(dir, "apps/probe");
    const projects = ["unit", "browser", "storybook", "integration"].map((mode) => {
      mkdirSync(join(app, `tests/${mode}`), { recursive: true });
      writeFileSync(
        join(app, `tests/${mode}/sample.test.ts`),
        'import { test, expect } from "vitest"; test("sample", () => expect(1).toBe(1));',
      );
      return {
        root: app,
        test: { name: `probe:${mode}`, environment: "node", include: [`tests/${mode}/*.test.ts`] },
      };
    });
    writeFileSync(
      join(app, "package.json"),
      JSON.stringify({ name: "@eventhub/probe", type: "module" }),
    );
    writeFileSync(
      join(app, "vitest.config.ts"),
      `export default ${JSON.stringify({ root: app, test: { projects } })};`,
    );
    const reportFile = join(dir, "report.json");
    const result = spawnSync(
      "bun",
      ["run", command, "--reporter=json", `--outputFile=${reportFile}`],
      {
        cwd: dir,
        encoding: "utf8",
        timeout: 20_000,
        env: { PATH: process.env.PATH, HOME: process.env.HOME, NO_COLOR: "1" },
      },
    );
    expect(result.error).toBeUndefined();
    expect(result.status, result.stdout + result.stderr).toBe(0);
    const report: { numTotalTests: number; testResults: { name: string }[] } = JSON.parse(
      readFileSync(reportFile, "utf8"),
    );
    expect(report.numTotalTests).toBe(modes.length);
    expect(report.testResults.map((entry) => entry.name).sort()).toEqual(
      modes.map((mode) => join(app, `tests/${mode}/sample.test.ts`)).sort(),
    );
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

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
