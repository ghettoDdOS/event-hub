import { spawnSync } from "node:child_process";
import { mkdtemp, readFile, readdir, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const packageRoot = fileURLToPath(new URL("..", import.meta.url));
const generated = path.join(packageRoot, "src/generated");
const check = process.argv.includes("--check");
const temporary = check ? await mkdtemp(path.join(tmpdir(), "eventhub-codegen-")) : undefined;

function run(binary: string, args: string[], env = process.env) {
  const result = spawnSync(binary, args, { cwd: packageRoot, env, stdio: "inherit" });
  if (result.error || result.status !== 0)
    throw new Error(`Codegen command failed: ${path.basename(binary)}`);
}

async function files(directory: string, prefix = ""): Promise<string[]> {
  const entries = await readdir(path.join(directory, prefix), { withFileTypes: true });
  const result: string[] = [];
  for (const entry of entries) {
    const relative = path.join(prefix, entry.name);
    if (entry.isSymbolicLink()) throw new Error("Generated output must not contain symlinks");
    if (entry.isDirectory()) result.push(...(await files(directory, relative)));
    else if (entry.isFile()) result.push(relative);
    else throw new Error("Unexpected generated entry");
  }
  return result.sort();
}

try {
  const output = temporary ?? generated;
  const env = {
    ...process.env,
    KUBB_DISABLE_TELEMETRY: "1",
    EVENTHUB_CODEGEN_OUTPUT: temporary ?? "",
  };
  run(
    path.join(packageRoot, "node_modules/.bin/kubb"),
    ["validate", "../contracts/eventhub/openapi/openapi.yaml"],
    env,
  );
  run(path.join(packageRoot, "node_modules/.bin/kubb"), ["generate"], env);
  run(path.join(packageRoot, "../../node_modules/.bin/oxfmt"), [output]);
  if (temporary) {
    const [actual, expected] = await Promise.all([files(generated), files(temporary)]);
    if (JSON.stringify(actual) !== JSON.stringify(expected))
      throw new Error("Generated file list is stale; run bun run generate");
    for (const file of expected) {
      const [left, right] = await Promise.all([
        readFile(path.join(generated, file)),
        readFile(path.join(temporary, file)),
      ]);
      if (!left.equals(right))
        throw new Error(`Generated content is stale: ${file}; run bun run generate`);
    }
    console.log(`Generated output is fresh (${expected.length} files)`);
  }
} catch (error) {
  console.error(error instanceof Error ? error.message : "Codegen failed");
  process.exitCode = 1;
} finally {
  if (temporary) await rm(temporary, { recursive: true, force: true });
}
