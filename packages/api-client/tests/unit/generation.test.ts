import { spawnSync } from "node:child_process";
import {
  appendFile,
  cp,
  mkdir,
  mkdtemp,
  readFile,
  readdir,
  rm,
  symlink,
  unlink,
  writeFile,
} from "node:fs/promises";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

import { expect, it, onTestFinished } from "vitest";

const packageRoot = fileURLToPath(new URL("../..", import.meta.url));
const workspaceRoot = path.resolve(packageRoot, "../..");

async function snapshot(directory: string): Promise<Record<string, string>> {
  const result: Record<string, string> = {};
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const target = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      for (const [name, content] of Object.entries(await snapshot(target))) {
        result[path.join(entry.name, name)] = content;
      }
    } else {
      result[entry.name] = (await readFile(target)).toString("base64");
    }
  }
  return result;
}

async function fixture() {
  const root = await mkdtemp(path.join(tmpdir(), "eventhub-freshness-test-"));
  onTestFinished(() => rm(root, { recursive: true, force: true }));
  const client = path.join(root, "packages/api-client");
  await mkdir(client, { recursive: true });
  for (const name of ["scripts", "src", "package.json", "kubb.config.ts"]) {
    await cp(path.join(packageRoot, name), path.join(client, name), { recursive: true });
  }
  await cp(path.join(workspaceRoot, ".oxfmtrc.json"), path.join(root, ".oxfmtrc.json"));
  for (const contract of ["eventhub", "payment-gateway"]) {
    await cp(
      path.join(workspaceRoot, "packages/contracts", contract),
      path.join(root, "packages/contracts", contract),
      { recursive: true },
    );
  }
  await symlink(path.join(workspaceRoot, "node_modules"), path.join(root, "node_modules"), "dir");
  await symlink(path.join(packageRoot, "node_modules"), path.join(client, "node_modules"), "dir");
  await appendFile(
    path.join(client, "src/transport/client.ts"),
    "\n// Uncommitted manual change.\n",
  );
  return client;
}

function run(client: string, check = true) {
  const result = spawnSync("bun", ["run", "scripts/generate.ts", ...(check ? ["--check"] : [])], {
    cwd: client,
    encoding: "utf8",
    timeout: 30_000,
  });
  expect(result.error).toBeUndefined();
  return { status: result.status, output: result.stdout + result.stderr };
}

it("accepts fresh output without changing generated or dirty manual files", async () => {
  const client = await fixture();
  const before = await snapshot(path.join(client, "src"));
  const result = run(client);
  expect(result.output).toContain("Generated output is fresh");
  expect(result.status).toBe(0);
  expect(await snapshot(path.join(client, "src"))).toEqual(before);
}, 30_000);

it.each(["changed", "deleted", "added-hidden"] as const)(
  "rejects %s generated files without repairing the worktree",
  async (variant) => {
    const client = await fixture();
    const file = path.join(client, "src/generated/types/Readiness.ts");
    if (variant === "changed") await appendFile(file, "\n// Stale generated content.\n");
    if (variant === "deleted") await unlink(file);
    if (variant === "added-hidden")
      await writeFile(path.join(client, "src/generated/.kubb/untracked.ts"), "export {}\n");
    const before = await snapshot(path.join(client, "src"));
    const result = run(client);
    expect(result.status).toBe(1);
    expect(result.output).toContain(
      variant === "changed" ? "Generated content is stale" : "Generated file list is stale",
    );
    expect(await snapshot(path.join(client, "src"))).toEqual(before);
  },
  30_000,
);

it("regenerates reproducibly and only cleans the generated zone", async () => {
  const client = await fixture();
  const manual = await snapshot(path.join(client, "src/transport"));
  expect(run(client, false).status).toBe(0);
  const first = await snapshot(path.join(client, "src/generated"));
  expect(run(client, false).status).toBe(0);
  expect(await snapshot(path.join(client, "src/generated"))).toEqual(first);
  expect(await snapshot(path.join(client, "src/transport"))).toEqual(manual);
}, 30_000);
