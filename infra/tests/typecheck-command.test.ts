import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

test("workspace with tsconfig cannot silently omit its mandatory typecheck script", () => {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-typecheck-"));
  try {
    mkdirSync(join(dir, "packages/example"), { recursive: true });
    writeFileSync(join(dir, "packages/example/package.json"), '{"name":"@eventhub/example"}');
    writeFileSync(join(dir, "packages/example/tsconfig.json"), "{}");
    const result = spawnSync("bun", [resolve(import.meta.dirname, "../../scripts/typecheck.ts")], {
      cwd: dir,
      encoding: "utf8",
    });
    expect(result.error).toBeUndefined();
    expect(result.status).not.toBe(0);
    expect(result.stderr).toContain("@eventhub/example: отсутствует обязательный script typecheck");
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
