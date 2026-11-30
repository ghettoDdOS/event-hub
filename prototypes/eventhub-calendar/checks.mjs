import { spawn } from "node:child_process";
import { mkdir, writeFile } from "node:fs/promises";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

const cwd = fileURLToPath(new URL(".", import.meta.url));
const hallmark = join(cwd, "../../.agents/skills/hallmark");
const taste = join(cwd, "../../.agents/skills/design-taste-frontend");
const base = process.env.PREVIEW_URL || "http://127.0.0.1:4327";
const catalog = `${base}/calendar/`;
const detail = `${catalog}?event=llm`;
const edition = `${base}/edition/`;
const editionDetail = `${edition}?event=llm`;
const task = process.argv[2];
await mkdir(join(cwd, "reports"), { recursive: true });

async function check(name, script, args) {
  const output = [];
  const code = await new Promise((resolve, reject) => {
    const child = spawn(process.execPath, [script, ...args], { cwd, env: process.env });
    for (const stream of [child.stdout, child.stderr])
      stream.on("data", (chunk) => output.push(chunk));
    child.on("error", reject);
    child.on("close", resolve);
  });
  await writeFile(join(cwd, `reports/${name}.txt`), Buffer.concat(output));
  console.log(`${name}: ${code}`);
  if (code !== 0) process.exitCode = 1;
}

if (!task || task === "hallmark") {
  await check("hallmark", join(hallmark, "scripts/sloplint.mjs"), [
    "screen.css",
    "tokens.css",
    "screen.tsx",
    "filters.tsx",
    "--scope",
    "app",
    "--genre",
    "modern-minimal",
    "--render",
    "--url",
    catalog,
    "--url",
    detail,
    "--url",
    edition,
    "--url",
    editionDetail,
  ]);
}

if (!task || task === "taste") {
  await check("taste-gate", join(taste, "scripts/gate.mjs"), [catalog]);
  for (const [name, url] of [
    ["catalog", catalog],
    ["event", detail],
    ["edition", edition],
    ["edition-event", editionDetail],
  ]) {
    await check(`taste-layout-${name}`, join(taste, "assets/layout/check.mjs"), [
      "--url",
      url,
      "--sizes",
      "1440x900,1024x768,820x1180,768x1024,390x844,320x740",
    ]);
    await check(`taste-perf-${name}`, join(taste, "scripts/perf.mjs"), [url, "--runs", "1"]);
  }
}
