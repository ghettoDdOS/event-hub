import { spawnSync } from "node:child_process";
import {
  copyFileSync,
  cpSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { afterEach, expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const repositories: string[] = [];
const staged = "export const first = 'staged'\n\nexport const last = \"base\";\n";
const unstaged = "export const first = 'staged'\n\nexport const last = \"unstaged\";\n";
const formatted = 'export const first = "staged";\n\nexport const last = "base";\n';

function run(cwd: string, command: string, args: string[]) {
  return spawnSync(command, args, {
    cwd,
    encoding: "utf8",
    env: { ...process.env, LEFTHOOK: "1", LEFTHOOK_VERBOSE: "0", NO_COLOR: "1" },
  });
}

function git(cwd: string, ...args: string[]) {
  const result = run(cwd, "git", args);
  expect(result.error).toBeUndefined();
  expect(result.status, result.stdout + result.stderr).toBe(0);
  return result.stdout;
}

function repository(filename = "example.ts") {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-quality-"));
  repositories.push(dir);
  symlinkSync(join(root, "node_modules"), join(dir, "node_modules"), "dir");
  for (const name of [
    "package.json",
    "lefthook.yml",
    "commitlint.config.ts",
    "oxlint.config.ts",
    ".oxfmtrc.json",
  ]) {
    if (existsSync(join(root, name))) copyFileSync(join(root, name), join(dir, name));
  }
  writeFileSync(join(dir, ".gitignore"), "node_modules\n");
  mkdirSync(join(dir, "scripts"));
  if (existsSync(join(root, "scripts/check.ts")))
    copyFileSync(join(root, "scripts/check.ts"), join(dir, "scripts/check.ts"));
  for (const name of ["check-changes.ts", "check-scope.ts"])
    copyFileSync(join(root, "scripts", name), join(dir, "scripts", name));
  git(dir, "init", "--quiet");
  git(dir, "config", "user.name", "Tooling Test");
  git(dir, "config", "user.email", "tooling@example.test");
  writeFileSync(join(dir, filename), "export const first = 'base'\n\nexport const last = 'base'\n");
  git(dir, "add", ".");
  git(dir, "-c", "core.hooksPath=/dev/null", "commit", "--quiet", "-m", "test: initial");
  const install = run(dir, "bun", ["run", "hooks:install"]);
  expect(install.status, install.stdout + install.stderr).toBe(0);
  return dir;
}

function hook(dir: string) {
  return run(dir, join(root, "node_modules/.bin/lefthook"), ["run", "pre-commit"]);
}

afterEach(() => {
  for (const dir of repositories.splice(0)) rmSync(dir, { recursive: true, force: true });
});

test("installed hook formats a real commit with a Russian Conventional Commit subject", () => {
  const dir = repository("file with spaces.ts");
  writeFileSync(join(dir, "file with spaces.ts"), staged);
  git(dir, "add", "file with spaces.ts");
  git(dir, "commit", "-m", "feat: добавить проверку");
  expect(git(dir, "show", "HEAD:file with spaces.ts")).toBe(formatted);
  expect(git(dir, "status", "--porcelain")).toBe("");
});

test.each(["example.ts", "file with spaces.ts", "quote' and $dollar.ts", "--check.ts"])(
  "partial staging keeps unstaged work out of index: %s",
  (filename) => {
    const dir = repository(filename);
    writeFileSync(join(dir, filename), staged);
    git(dir, "add", "--", filename);
    writeFileSync(join(dir, filename), unstaged);
    const result = hook(dir);
    expect(result.status, result.stdout + result.stderr).toBe(0);
    expect(git(dir, "show", `:${filename}`)).toBe(formatted);
    expect(readFileSync(join(dir, filename), "utf8")).toBe(
      formatted.replace('"base"', '"unstaged"'),
    );
    expect(git(dir, "diff", "--", filename)).toContain("unstaged");
    expect(git(dir, "stash", "list")).toBe("");
  },
);

test("deleted staged files are not passed to formatters", () => {
  const dir = repository("deleted file.ts");
  git(dir, "rm", "deleted file.ts");
  const result = hook(dir);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(git(dir, "diff", "--cached", "--name-status")).toBe("D\tdeleted file.ts\n");
  expect(existsSync(join(dir, "deleted file.ts"))).toBe(false);
});

test("deleting a referenced OpenAPI file triggers full contract lint", () => {
  const dir = repository();
  const contracts = join(dir, "packages/contracts");
  cpSync(join(root, "packages/contracts"), contracts, {
    recursive: true,
    filter: (source) => !source.split("/").includes("node_modules"),
  });
  symlinkSync(
    join(root, "packages/contracts/node_modules"),
    join(contracts, "node_modules"),
    "dir",
  );
  git(dir, "add", "packages/contracts");
  git(dir, "-c", "core.hooksPath=/dev/null", "commit", "--quiet", "-m", "test: contracts");
  git(dir, "rm", "packages/contracts/payment-gateway/openapi/paths/health.yaml");
  const result = hook(dir);
  expect(result.status, result.stdout + result.stderr).not.toBe(0);
  expect(result.stdout + result.stderr).toContain("no-unresolved-refs");
});

test("formatter failure preserves original index and unstaged work and allows retry", () => {
  const dir = repository("broken file.ts");
  const broken = "export const first = ;\n\nexport const last = 'base'\n";
  const work = broken.replace("'base'", "'unstaged'");
  writeFileSync(join(dir, "broken file.ts"), broken);
  git(dir, "add", "broken file.ts");
  writeFileSync(join(dir, "broken file.ts"), work);
  expect(hook(dir).status).not.toBe(0);
  expect(git(dir, "show", ":broken file.ts")).toBe(broken);
  expect(readFileSync(join(dir, "broken file.ts"), "utf8")).toBe(work);
  writeFileSync(join(dir, "broken file.ts"), staged);
  git(dir, "add", "broken file.ts");
  writeFileSync(join(dir, "broken file.ts"), unstaged);
  expect(hook(dir).status).toBe(0);
  expect(git(dir, "show", ":broken file.ts")).toBe(formatted);
  expect(readFileSync(join(dir, "broken file.ts"), "utf8")).toContain("unstaged");
});

test("formatting conflict with unstaged hunk stops without changing index or losing work", () => {
  const dir = repository("conflict file.ts");
  const index = "export const first = 'staged'\n\nexport const last = 'base'\n";
  const work = index.replace("'base'", "'unstaged'");
  writeFileSync(join(dir, "conflict file.ts"), index);
  git(dir, "add", "conflict file.ts");
  writeFileSync(join(dir, "conflict file.ts"), work);
  expect(hook(dir).status).not.toBe(0);
  expect(git(dir, "show", ":conflict file.ts")).toBe(index);
  expect(readFileSync(join(dir, "conflict file.ts"), "utf8")).toBe(work);
  expect(git(dir, "stash", "list")).toBe("");
});

test.each(["example.ts", "--check.ts"])(
  "lint error rejects commit without including unstaged work: %s",
  (filename) => {
    const dir = repository(filename);
    const index = "debugger;\nexport const value = 1;\n";
    const work = index + "\nexport const local = 2;\n";
    writeFileSync(join(dir, filename), index);
    git(dir, "add", "--", filename);
    writeFileSync(join(dir, filename), work);
    const result = run(dir, "git", ["commit", "-m", "fix: проверить lint"]);
    expect(result.status, result.stdout + result.stderr).not.toBe(0);
    expect(result.stdout + result.stderr).toContain("no-debugger");
    expect(git(dir, "log", "-1", "--format=%s")).toBe("test: initial\n");
    expect(git(dir, "show", `:${filename}`)).toBe(index);
    expect(readFileSync(join(dir, filename), "utf8")).toBe(work);
  },
);

test("invalid commit message is rejected without rewriting the message", () => {
  const dir = repository();
  writeFileSync(join(dir, "example.ts"), staged);
  git(dir, "add", "example.ts");
  const message = "невалидное сообщение\n";
  const path = join(dir, "message with spaces.txt");
  writeFileSync(path, message);
  const result = run(dir, join(root, "node_modules/.bin/lefthook"), [
    "run",
    "commit-msg",
    "--",
    path,
  ]);
  expect(result.status, result.stdout + result.stderr).not.toBe(0);
  expect(result.stdout + result.stderr).toContain("type-empty");
  expect(readFileSync(path, "utf8")).toBe(message);
});

test("standalone lint catches React JSX errors", () => {
  const dir = repository();
  writeFileSync(join(dir, "invalid.tsx"), 'export const field = <input value="a" value="b" />;\n');
  const result = run(dir, "bun", ["run", "lint", "invalid.tsx"]);
  expect(result.error).toBeUndefined();
  expect(result.status).not.toBe(0);
  expect(result.stdout + result.stderr).toContain("jsx-no-duplicate-props");
});

test("changing shared lint configuration checks all source files", () => {
  const dir = repository();
  writeFileSync(
    join(dir, "oxlint.config.ts"),
    readFileSync(join(dir, "oxlint.config.ts"), "utf8") + "\n// Shared policy changed.\n",
  );
  git(dir, "add", "oxlint.config.ts");
  writeFileSync(join(dir, "other.ts"), "debugger;\n");
  const result = hook(dir);
  expect(result.status, result.stdout + result.stderr).not.toBe(0);
  expect(result.stdout + result.stderr).toContain("no-debugger");
  expect(git(dir, "diff", "--cached", "--name-only")).not.toContain("other.ts");
});

test("uninstall removes installed hooks in disposable repository", () => {
  const dir = repository();
  expect(existsSync(join(dir, ".git/hooks/pre-commit"))).toBe(true);
  const result = run(dir, "bun", ["run", "hooks:uninstall"]);
  expect(result.status, result.stdout + result.stderr).toBe(0);
  expect(existsSync(join(dir, ".git/hooks/pre-commit"))).toBe(false);
});

test("pre-push forwards Git refs and rejects a failed check without changing index or worktree", () => {
  const dir = repository();
  const base = git(dir, "rev-parse", "HEAD").trim();
  writeFileSync(join(dir, "README.md"), "# Change\n");
  git(dir, "add", "README.md");
  git(dir, "-c", "core.hooksPath=/dev/null", "commit", "--quiet", "-m", "docs: change");
  const head = git(dir, "rev-parse", "HEAD").trim();
  writeFileSync(join(dir, "README.md"), "# Unformatted   \n");
  writeFileSync(join(dir, "example.ts"), unstaged);
  const index = git(dir, "diff", "--cached");
  const work = git(dir, "diff");
  const result = spawnSync(
    join(root, "node_modules/.bin/lefthook"),
    ["run", "pre-push", "--", "origin", "unused"],
    {
      cwd: dir,
      encoding: "utf8",
      input: `refs/heads/master ${head} refs/heads/master ${base}\n`,
      env: { ...process.env, LEFTHOOK: "1", LEFTHOOK_VERBOSE: "0", NO_COLOR: "1" },
    },
  );
  expect(result.error).toBeUndefined();
  expect(result.status, result.stdout + result.stderr).not.toBe(0);
  expect(result.stdout + result.stderr).toContain("fmt:check");
  expect(git(dir, "diff", "--cached")).toBe(index);
  expect(git(dir, "diff")).toBe(work);
});
