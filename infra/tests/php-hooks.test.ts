import { spawnSync } from "node:child_process";
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  statSync,
  symlinkSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const first = "<?php\n\ndeclare(strict_types=1);\n\n$first='staged';\n\n$last = 'base';\n";
const formatted = first.replace("$first='staged'", "$first = 'staged'");

function run(dir: string, command: string, args: string[]) {
  return spawnSync(command, args, {
    cwd: dir,
    encoding: "utf8",
    env: { ...process.env, LEFTHOOK: "1", NO_COLOR: "1" },
    timeout: 60_000,
  });
}

function git(dir: string, ...args: string[]) {
  const result = run(dir, "git", args);
  expect(result.error).toBeUndefined();
  expect(result.status, result.stdout + result.stderr).toBe(0);
  return result.stdout;
}

function repository(app: string) {
  const dir = mkdtempSync(join(tmpdir(), "eventhub-php-hooks-"));
  symlinkSync(join(root, "node_modules"), join(dir, "node_modules"));
  mkdirSync(join(dir, "scripts"));
  copyFileSync(join(root, "scripts/php-format.ts"), join(dir, "scripts/php-format.ts"));
  for (const name of ["package.json", "lefthook.yml", "commitlint.config.ts", ".oxfmtrc.json"]) {
    copyFileSync(join(root, name), join(dir, name));
  }
  writeFileSync(join(dir, ".gitignore"), "node_modules\nvendor\n");
  const appDir = join(dir, `apps/${app}`);
  for (const path of [
    "src",
    "config",
    "migrations",
    "tests",
    "tooling",
    "public",
    "bin",
    "local",
    "bootstrap",
    "research",
  ])
    mkdirSync(join(appDir, path), { recursive: true });
  symlinkSync(join(root, `apps/${app}/vendor`), join(appDir, "vendor"));
  copyFileSync(
    join(root, `apps/${app}/.php-cs-fixer.dist.php`),
    join(appDir, ".php-cs-fixer.dist.php"),
  );
  copyFileSync(join(root, `apps/${app}/composer.json`), join(appDir, "composer.json"));
  if (app === "api")
    writeFileSync(join(appDir, "bin/console"), "<?php\n\ndeclare(strict_types=1);\n");
  git(dir, "init", "--quiet");
  git(dir, "config", "user.name", "PHP Tooling Test");
  git(dir, "config", "user.email", "tooling@example.test");
  git(dir, "add", ".");
  git(dir, "-c", "core.hooksPath=/dev/null", "commit", "-qm", "test: initial");
  const install = run(dir, "bun", ["run", "hooks:install"]);
  expect(install.status, install.stdout + install.stderr).toBe(0);
  return dir;
}

test("running installed hooks does not resync hooks after a config edit", () => {
  const dir = repository("api");
  try {
    const hook = join(dir, ".git/hooks/pre-commit");
    const before = { contents: readFileSync(hook, "utf8"), mtime: statSync(hook).mtimeMs };
    const config = join(dir, "lefthook.yml");
    expect(readFileSync(config, "utf8")).toMatch(/^no_auto_install: true$/m);
    writeFileSync(
      config,
      `${readFileSync(config, "utf8")}\npost-checkout:\n  commands:\n    fixture:\n      run: bun --version\n`,
    );
    git(dir, "add", "lefthook.yml");
    git(dir, "commit", "-m", "test: изменить конфигурацию");
    const result = run(dir, "git", ["commit", "--allow-empty", "-m", "test: проверить hooks"]);
    expect(result.status, result.stdout + result.stderr).toBe(0);
    expect(result.stdout + result.stderr).not.toContain("sync hooks:");
    expect(readFileSync(hook, "utf8")).toBe(before.contents);
    expect(statSync(hook).mtimeMs).toBe(before.mtime);
    expect(existsSync(join(dir, ".git/hooks/post-checkout"))).toBe(false);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test.each(["api", "cms"])(
  "installed PHP %s hook formats a real commit",
  (app) => {
    const dir = repository(app);
    try {
      const file = `apps/${app}/${app === "api" ? "src" : "local"}/commit.php`;
      writeFileSync(join(dir, file), first);
      git(dir, "add", file);
      const result = run(dir, "git", ["commit", "-m", "fix: отформатировать PHP при коммите"]);
      expect(result.status, result.stdout + result.stderr).toBe(0);
      expect(result.stdout + result.stderr).toContain("php-format");
      expect(result.stdout + result.stderr).toContain("conventional");
      expect(git(dir, "show", `HEAD:${file}`)).toBe(formatted);
      expect(readFileSync(join(dir, file), "utf8")).toBe(formatted);
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  },
  60_000,
);

test.each(["api", "cms"])(
  "PHP %s formatter keeps partial staging and ignores unrelated files",
  (app) => {
    const dir = repository(app);
    try {
      const file = `apps/${app}/${app === "api" ? "src" : "local"}/quote' and $dollar.php`;
      const other = `apps/${app}/${app === "api" ? "src" : "local"}/untouched.php`;
      writeFileSync(join(dir, file), first.replace("'staged'", "'initial'"));
      git(dir, "add", file);
      git(dir, "-c", "core.hooksPath=/dev/null", "commit", "-qm", "test: base");
      writeFileSync(join(dir, file), first);
      git(dir, "add", file);
      writeFileSync(join(dir, file), first.replace("'base'", "'unstaged'"));
      writeFileSync(join(dir, other), first);
      const result = run(dir, join(root, "node_modules/.bin/lefthook"), ["run", "pre-commit"]);
      expect(result.status, result.stdout + result.stderr).toBe(0);
      expect(git(dir, "show", `:${file}`)).toBe(formatted);
      expect(readFileSync(join(dir, file), "utf8")).toBe(formatted.replace("'base'", "'unstaged'"));
      expect(readFileSync(join(dir, other), "utf8")).toBe(first);
      expect(git(dir, "diff", "--cached", "--name-only")).toBe(`${file}\n`);
      git(dir, "commit", "-m", "fix: отформатировать PHP");
      expect(git(dir, "show", `HEAD:${file}`)).toBe(formatted);
      expect(readFileSync(join(dir, file), "utf8")).toBe(formatted.replace("'base'", "'unstaged'"));
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  },
  60_000,
);

test("PHP formatter refuses a symlink outside its application", () => {
  const dir = repository("api");
  try {
    const outside = join(dir, "outside.php");
    writeFileSync(outside, first);
    symlinkSync(outside, join(dir, "apps/api/src/link.php"));
    const result = run(dir, "bun", ["scripts/php-format.ts", "fix", "apps/api/src/link.php"]);
    expect(result.status).toBe(1);
    expect(result.stderr).toContain("symlink");
    expect(readFileSync(outside, "utf8")).toBe(first);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("PHP syntax failure preserves both versions and excluded fixtures are not formatted", () => {
  const dir = repository("api");
  try {
    const file = "apps/api/src/broken.php";
    const invalid = "<?php\n$x = ;\n";
    writeFileSync(join(dir, file), invalid);
    git(dir, "add", file);
    writeFileSync(join(dir, file), invalid + "// unstaged\n");
    const result = run(dir, join(root, "node_modules/.bin/lefthook"), ["run", "pre-commit"]);
    expect(result.status, result.stdout + result.stderr).not.toBe(0);
    expect(git(dir, "show", `:${file}`)).toBe(invalid);
    expect(readFileSync(join(dir, file), "utf8")).toBe(invalid + "// unstaged\n");
    mkdirSync(join(dir, "apps/api/tests/Fixtures"));
    const fixture = join(dir, "apps/api/tests/Fixtures/excluded.php");
    writeFileSync(fixture, first);
    const check = run(dir, "bun", [
      "scripts/php-format.ts",
      "fix",
      "apps/api/tests/Fixtures/excluded.php",
    ]);
    expect(check.status, check.stdout + check.stderr).toBe(0);
    expect(readFileSync(fixture, "utf8")).toBe(first);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}, 60_000);

test("full PHP format check discovers files and reports drift without writing", () => {
  const dir = repository("api");
  try {
    const file = join(dir, "apps/api/src/unformatted.php");
    writeFileSync(file, first);
    const result = run(dir, "bun", ["scripts/php-format.ts", "check"]);
    expect(result.status, result.stdout + result.stderr).toBe(8);
    expect(readFileSync(file, "utf8")).toBe(first);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}, 60_000);
