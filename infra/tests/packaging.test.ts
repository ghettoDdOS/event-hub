import assert from "node:assert/strict";
import { readFile, readdir } from "node:fs/promises";
import { resolve } from "node:path";

import { test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const read = (path: string) => readFile(resolve(root, path), "utf8");
const applications = [
  ["payment-gateway", "gateway.js"],
  ["partner-api", "partner.js"],
  ["mail-chaos", "mail-chaos.js"],
];

test("independent CommonJS applications copy only their own source and the shared package", async () => {
  for (const [name, entry] of applications) {
    const manifest = JSON.parse(await read(`apps/${name}/package.json`));
    assert.equal(manifest.type, "commonjs");
    assert.equal(manifest.private, true);
    assert.equal(manifest.scripts.start, `node src/${entry}`);
    const dockerfile = await read(`apps/${name}/Dockerfile`);
    assert.match(dockerfile, /^FROM node:22-alpine$/m);
    assert.match(dockerfile, /^USER node$/m);
    assert.match(
      dockerfile,
      new RegExp(`^CMD \\["node", "src/${entry.replace(".", "\\.")}"\\]$`, "m"),
    );
    const copies = dockerfile.split("\n").filter((line) => line.startsWith("COPY "));
    assert.deepEqual(copies, [
      `COPY apps/${name}/package.json ./apps/${name}/package.json`,
      `COPY apps/${name}/src/ ./apps/${name}/src/`,
      "COPY packages/mock-support/ ./packages/mock-support/",
    ]);
  }
  assert.equal(JSON.parse(await read("packages/mock-support/package.json")).type, "commonjs");
  const entries = await readdir(resolve(root, "packages/mock-support"), {
    withFileTypes: true,
  });
  assert.deepEqual(
    entries
      .filter((entry) => entry.isFile())
      .map((entry) => entry.name)
      .sort(),
    ["AGENTS.md", "common.js", "package.json", "tsconfig.json"],
  );
});
