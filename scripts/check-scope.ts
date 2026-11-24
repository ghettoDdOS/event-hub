import { existsSync } from "node:fs";

export type Check = string[];

export const pushScripts = [
  "fmt:check",
  "fmt:php:check",
  "lint",
  "lint:php",
  "typecheck",
  "lint:contracts",
  "generate:check",
  "test:unit",
  "test:php:unit",
  "test:browser",
];

const tsAreas = [
  "apps/docs-ui",
  "apps/mail-chaos",
  "apps/partner-api",
  "apps/payment-gateway",
  "apps/web",
  "packages/api-client",
  "packages/mock-support",
  "packages/test-support",
];
const doubles = ["apps/mail-chaos", "apps/partner-api", "apps/payment-gateway"];
const consumers: Record<string, string[]> = {
  "packages/ui": ["apps/web", "apps/docs-ui"],
  "packages/api-client": ["apps/web"],
  "packages/mock-support": doubles,
  "packages/test-support": doubles,
  "packages/typescript-config": [...tsAreas, "packages/ui"],
};
const unitAreas = ["apps/web", "packages/api-client", "packages/ui", "packages/mock-support"];
const browserAreas = ["apps/web", "apps/docs-ui"];
const toolingTests = [
  "infra/tests/check-command.test.ts",
  "infra/tests/check-changes.test.ts",
  "infra/tests/quality-tooling.test.ts",
  "infra/tests/php-command.test.ts",
  "infra/tests/typecheck-command.test.ts",
  "infra/tests/vitest-discovery.test.ts",
];
const toolingFile =
  /^(?:scripts\/(?:check(?:-scope|-changes)?|php(?:-format)?|typecheck)\.ts|(?:lefthook\.yml|commitlint\.config\.ts|oxlint\.config\.ts|vitest\.config\.ts|tsconfig\.json|\.oxfmtrc\.json)|infra\/tsconfig\.json)$/;
const formatFile =
  /\.(?:[cm]?[jt]sx?|json[5c]?|ya?ml|md|markdown|mdx|css|scss|less|pcss|postcss|html|vue|graphqls?|gql|toml)$/;
const script = (name: string, ...args: string[]): Check => ["bun", "run", name, ...args];

export function scopedChecks(files: string[]): Check[] {
  if (files.some((file) => ["package.json", "bun.lock", "bunfig.toml"].includes(file)))
    return [
      ...pushScripts.map((name) => script(name)),
      script("test:integration", ...toolingTests),
    ];

  const active = files.filter(
    (file) =>
      !/\.(?:md|markdown|txt|pdf)$/i.test(file) &&
      !/^(?:docs|openspec|\.agents|\.codex)\//.test(file),
  );
  const areas = new Set<string>();
  let tooling = false;
  let infrastructure = false;
  let contracts = false;
  let generation = false;
  for (const file of active) {
    if (toolingFile.test(file) || toolingTests.includes(file)) {
      tooling = true;
      continue;
    }
    if (file.startsWith("packages/contracts/")) {
      contracts = true;
      if (file.startsWith("packages/contracts/payment-gateway/")) {
        areas.add("apps/payment-gateway");
        // EventHub receives the gateway notification using its upstream schema.
        if (file.startsWith("packages/contracts/payment-gateway/openapi/components/")) {
          generation = true;
          areas.add("apps/api");
          areas.add("packages/api-client");
        }
      } else if (file.startsWith("packages/contracts/partner-api/")) areas.add("apps/partner-api");
      else {
        generation = true;
        areas.add("apps/api");
        areas.add("packages/api-client");
        if (!file.startsWith("packages/contracts/eventhub/"))
          for (const app of doubles) areas.add(app);
      }
      continue;
    }
    const area = /^(apps|packages)\/[^/]+\//.exec(file)?.[0].slice(0, -1);
    if (area) {
      if (
        ![...tsAreas, "packages/ui", "packages/typescript-config", "apps/api", "apps/cms"].includes(
          area,
        )
      )
        throw new Error(
          `Неизвестная область ${area}: добавьте её проверки в scripts/check-scope.ts.`,
        );
      areas.add(area);
    } else infrastructure = true;
  }
  for (const area of areas) {
    for (const consumer of consumers[area] ?? []) areas.add(consumer);
  }
  if (areas.has("packages/test-support") || areas.has("packages/typescript-config")) tooling = true;
  if (active.includes("vitest.config.ts")) {
    for (const area of [...unitAreas, ...browserAreas]) areas.add(area);
  }
  generation ||= areas.has("packages/api-client");
  const sorted = [...areas].sort();
  const php = sorted
    .filter((area) => ["apps/api", "apps/cms"].includes(area))
    .map((area) => area.slice(5));
  const types = sorted.filter((area) => [...tsAreas, "packages/ui"].includes(area));
  const checks: Check[] = [];
  const formatted = files.filter(
    (file) => formatFile.test(file) && existsSync(file) && !/^(?:\.agents|\.codex)\//.test(file),
  );
  if (active.includes(".oxfmtrc.json")) checks.push(script("fmt:check"));
  else if (formatted.length) checks.push(script("fmt:check", "--", "--", ...formatted));
  for (const app of php) checks.push(script("fmt:php:check", "--app", app));
  const lint = new Set(types);
  if (tooling)
    for (const directory of [
      "scripts",
      "infra",
      ...active.filter((file) => /^[^/]+\.[cm]?[jt]s$/.test(file)),
    ])
      lint.add(directory);
  if (infrastructure) for (const directory of ["scripts", "infra"]) lint.add(directory);
  if (active.includes("oxlint.config.ts")) checks.push(script("lint"));
  else if (lint.size) checks.push(script("lint", "--", "--", ...[...lint].sort()));
  for (const app of php) checks.push(script("lint:php", app));
  if (types.length) checks.push(["bun", "scripts/typecheck.ts", ...types]);
  if (tooling || infrastructure) checks.push(script("typecheck:tooling"));
  if (contracts) checks.push(script("lint:contracts"));
  if (generation) checks.push(script("generate:check"));
  const units = sorted.filter((area) => unitAreas.includes(area));
  if (units.length) checks.push(script("test:unit", ...units));
  for (const app of php) checks.push(script("test:php:unit", app));
  const browsers = sorted.filter((area) => browserAreas.includes(area));
  if (browsers.length) checks.push(script("test:browser", ...browsers));
  if (infrastructure) checks.push(script("test:integration"));
  else {
    const integration = [
      ...(tooling ? toolingTests : []),
      ...(areas.has("packages/test-support")
        ? [
            "infra/tests/lifecycle.test.ts",
            "infra/tests/mail.test.ts",
            "infra/tests/production.test.ts",
          ]
        : []),
      ...sorted.filter((area) => doubles.includes(area)),
    ];
    if (integration.length) checks.push(script("test:integration", ...integration));
  }
  return checks;
}
