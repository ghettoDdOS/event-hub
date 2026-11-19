import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";

import { afterEach, expect, test } from "vitest";

const repositories: string[] = [];
const zero = "0".repeat(40);

function git(dir: string, ...args: string[]) {
  const result = spawnSync("git", ["-c", "core.hooksPath=/dev/null", ...args], {
    cwd: dir,
    encoding: "utf8",
  });
  expect(result.status, result.stdout + result.stderr).toBe(0);
  return result.stdout.trim();
}

function commit(dir: string, file: string) {
  mkdirSync(dirname(join(dir, file)), { recursive: true });
  writeFileSync(join(dir, file), file + "\n");
  git(dir, "add", ".");
  git(dir, "commit", "--quiet", "-m", "test: fixture");
  return git(dir, "rev-parse", "HEAD");
}

function repository() {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-push-range-"));
  repositories.push(dir);
  writeFileSync(
    join(dir, "runner.ts"),
    `
import { changedPaths } from ${JSON.stringify(resolve(import.meta.dirname, "../../scripts/check-changes.ts"))};
try { console.log(JSON.stringify(changedPaths(process.argv[2] === "--stdin", process.argv[3]))); }
catch (error) { console.error(String(error)); process.exit(1); }
`,
  );
  git(dir, "init", "--quiet", "-b", "main");
  git(dir, "config", "user.name", "Range Test");
  git(dir, "config", "user.email", "range@example.test");
  const base = commit(dir, "README.md");
  git(dir, "remote", "add", "origin", "unused");
  git(dir, "update-ref", "refs/remotes/origin/main", base);
  git(dir, "branch", "--set-upstream-to=origin/main");
  return { dir, base };
}

function changes(dir: string, input?: string) {
  return spawnSync("bun", ["runner.ts", ...(input !== undefined ? ["--stdin", "origin"] : [])], {
    cwd: dir,
    encoding: "utf8",
    input,
  });
}

function files(dir: string, input?: string) {
  const result = changes(dir, input);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  return JSON.parse(result.stdout).sort();
}

afterEach(() => {
  for (const dir of repositories.splice(0)) rmSync(dir, { recursive: true, force: true });
});

test("manual check compares all outgoing commits to upstream, not dirty worktree", () => {
  const { dir } = repository();
  commit(dir, "apps/api/src/First.php");
  commit(dir, "docs/last.md");
  writeFileSync(join(dir, "untracked.ts"), "debugger;\n");
  expect(files(dir)).toEqual(["apps/api/src/First.php", "docs/last.md"]);
});

test("a change reverted in a later commit still belongs to the pushed range", () => {
  const { dir, base } = repository();
  commit(dir, "apps/api/src/Reverted.php");
  git(dir, "rm", "apps/api/src/Reverted.php");
  git(dir, "commit", "--quiet", "-m", "test: revert");
  const head = git(dir, "rev-parse", "HEAD");
  expect(files(dir, `refs/heads/main ${head} refs/heads/main ${base}\n`)).toEqual([
    "apps/api/src/Reverted.php",
  ]);
});

test("merge-only changes reverted by another merge are still checked", () => {
  const { dir, base } = repository();
  git(dir, "checkout", "--quiet", "-b", "first", base);
  commit(dir, "docs/first.md");
  git(dir, "checkout", "--quiet", "main");
  git(dir, "merge", "--quiet", "--no-ff", "--no-commit", "first");
  const added = commit(dir, "apps/api/src/MergeOnly.php");
  git(dir, "checkout", "--quiet", "-b", "second", added);
  commit(dir, "docs/second.md");
  git(dir, "checkout", "--quiet", "main");
  git(dir, "merge", "--quiet", "--no-ff", "--no-commit", "second");
  git(dir, "rm", "apps/api/src/MergeOnly.php");
  git(dir, "commit", "--quiet", "-m", "test: merge removal");
  const head = git(dir, "rev-parse", "HEAD");
  expect(files(dir, `refs/heads/main ${head} refs/heads/main ${base}\n`)).toEqual([
    "apps/api/src/MergeOnly.php",
    "docs/first.md",
    "docs/second.md",
  ]);
});

test("stdin combines multiple pushed refs, including a non-checked-out branch", () => {
  const { dir, base } = repository();
  const api = commit(dir, "apps/api/src/First.php");
  git(dir, "checkout", "--quiet", "-b", "web", base);
  const web = commit(dir, "apps/web/src/other.ts");
  expect(
    files(
      dir,
      `refs/heads/main ${api} refs/heads/main ${base}\nrefs/heads/web ${web} refs/heads/web ${base}\n`,
    ),
  ).toEqual(["apps/api/src/First.php", "apps/web/src/other.ts"]);
});

test("new branch checks commits not already known on that remote", () => {
  const { dir } = repository();
  const head = commit(dir, "apps/web/src/new.ts");
  expect(files(dir, `refs/heads/new ${head} refs/heads/new ${zero}\n`)).toEqual([
    "apps/web/src/new.ts",
  ]);
});

test("force-push rewind still checks the removed code", () => {
  const { dir, base } = repository();
  const previous = commit(dir, "apps/cms/local/Removed.php");
  expect(files(dir, `refs/heads/main ${base} refs/heads/main ${previous}\n`)).toEqual([
    "apps/cms/local/Removed.php",
  ]);
});

test("rename includes old and new owners and preserves special filenames", () => {
  const { dir } = repository();
  const original = "apps/api/src/quote' and $dollar.php";
  const previous = commit(dir, original);
  mkdirSync(join(dir, "apps/cms/local"), { recursive: true });
  const renamed = "apps/cms/local/file with\nnewline.php";
  git(dir, "mv", original, renamed);
  git(dir, "commit", "--quiet", "-m", "test: move");
  const head = git(dir, "rev-parse", "HEAD");
  expect(files(dir, `refs/heads/main ${head} refs/heads/main ${previous}\n`)).toEqual(
    [original, renamed].sort(),
  );
});

test("branch deletion and empty stdin need no source checks", () => {
  const { dir, base } = repository();
  expect(files(dir, `refs/heads/main ${zero} refs/heads/main ${base}\n`)).toEqual([]);
  expect(files(dir, "")).toEqual([]);
});

test("unavailable remote commit fails closed instead of skipping checks", () => {
  const { dir, base } = repository();
  const result = changes(dir, `refs/heads/main ${base} refs/heads/main ${"1".repeat(40)}\n`);
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("Не удалось определить изменения push");
});

test("malformed hook input fails instead of running a partial range", () => {
  const { dir } = repository();
  const result = changes(dir, "broken input\n");
  expect(result.status).toBe(1);
  expect(result.stderr).toContain("некорректный список");
});

test("manual check without upstream fails explicitly", () => {
  const { dir } = repository();
  git(dir, "branch", "--unset-upstream");
  expect(changes(dir).status).toBe(1);
});
