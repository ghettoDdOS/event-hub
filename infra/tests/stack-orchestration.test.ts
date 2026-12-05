import { readFileSync } from "node:fs";
import { resolve } from "node:path";

import { expect, test } from "vitest";

const root = resolve(import.meta.dirname, "../..");
const stack = readFileSync(resolve(root, "scripts/stack.sh"), "utf8");
const product = readFileSync(resolve(root, "scripts/product.sh"), "utf8");
const cms = readFileSync(resolve(root, "apps/cms/bin/cms.sh"), "utf8");

test("full stack installs CMS fixtures before starting the product runtime", () => {
  expect(stack.lastIndexOf("cms_bootstrap")).toBeLessThan(stack.indexOf('"${product[@]}" up'));
  expect(stack).toContain('"${cms[@]}" fixtures');
  expect(stack).toContain("EVENTHUB_INSTALL_FIXTURES");
});

test("full product synchronizes CMS content into the API projection after CMS starts", () => {
  const cmsStart = product.indexOf('"${dc[@]}" up -d --wait cms-web');
  const webStart = product.indexOf('"${dc[@]}" up -d web edge');
  const sync = product.indexOf("app:content:sync");

  expect(cmsStart).toBeGreaterThanOrEqual(0);
  expect(webStart).toBeGreaterThan(cmsStart);
  expect(sync).toBeGreaterThan(webStart);
});

test("CMS migrations receive the explicit fixture-mode switch", () => {
  expect(cms).toContain('-e EVENTHUB_INSTALL_FIXTURES="${EVENTHUB_INSTALL_FIXTURES:-}"');
});
