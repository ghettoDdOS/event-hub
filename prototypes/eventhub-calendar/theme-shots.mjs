import { mkdir } from "node:fs/promises";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";

const requireWeb = createRequire(new URL("../../apps/web/package.json", import.meta.url));
const { chromium } = requireWeb("playwright");
const base = process.env.PREVIEW_URL || "http://127.0.0.1:4327";
const output = fileURLToPath(new URL("./shots/themes/", import.meta.url));
const themes = [
  ["signal", "/calendar/signal/"],
  ["print", "/calendar/print/"],
  ["night", "/calendar/night/"],
  ["edition", "/edition/"],
];

await mkdir(output, { recursive: true });
const browser = await chromium.launch();

try {
  for (const [theme, path] of themes) {
    for (const [screen, query] of [
      ["catalog", ""],
      ["event", "?event=llm"],
    ]) {
      for (const [size, viewport] of [
        ["desktop", { width: 1440, height: 900 }],
        ["mobile", { width: 390, height: 844 }],
      ]) {
        const page = await browser.newPage({ viewport, reducedMotion: "reduce" });
        await page.goto(`${base}${path}${query}`);
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({
          path: `${output}/${theme}-${screen}-${size}.png`,
          fullPage: true,
        });
        await page.close();
      }
    }
  }
} finally {
  await browser.close();
}

console.log(`Wrote ${themes.length * 4} theme screenshots to ${output}`);
