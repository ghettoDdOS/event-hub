import { spawnSync } from "node:child_process";
import { readFileSync } from "node:fs";

function git(...args: string[]) {
  const result = spawnSync("git", args, { encoding: "utf8", maxBuffer: 32 * 1024 * 1024 });
  if (result.error || result.status !== 0)
    throw new Error(
      `Не удалось определить изменения push: git ${args.join(" ")}. ${result.stderr ?? ""}`,
    );
  return result.stdout;
}

export function changedPaths(stdin: boolean, remote?: string): string[] {
  const files = new Set<string>();
  const collect = (output: string) => {
    for (const file of output.split("\0")) if (file) files.add(file);
  };
  const range = (local: string, previous?: string) => {
    if (previous) {
      // Include both the final diff (also for rewinds) and changes in every pushed commit.
      collect(git("diff", "--name-only", "--no-renames", "-z", previous, local, "--"));
    }
    collect(
      git(
        "log",
        "--format=",
        "--diff-merges=first-parent",
        "--name-only",
        "--no-renames",
        "-z",
        local,
        ...(previous ? [`^${previous}`] : ["--not", `--remotes=${remote}`]),
        "--",
      ),
    );
  };
  if (!stdin) {
    const previous = git("rev-parse", "--verify", "@{upstream}^{commit}").trim();
    range("HEAD", previous);
  } else {
    if (!remote || remote.startsWith("-")) throw new Error("Pre-push: не указан remote.");
    const input = readFileSync(0, "utf8").trim();
    for (const line of input ? input.split("\n") : []) {
      const fields = line.trim().split(/\s+/);
      const [, local, , previous] = fields;
      if (
        fields.length !== 4 ||
        ![local, previous].every((oid) => /^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(oid ?? ""))
      )
        throw new Error("Pre-push: некорректный список Git refs.");
      if (/^0+$/.test(local!)) continue;
      range(local!, /^0+$/.test(previous!) ? undefined : previous);
    }
  }
  return [...files];
}
