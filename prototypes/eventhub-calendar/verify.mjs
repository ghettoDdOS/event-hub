import assert from "node:assert/strict";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";

import { chromium } from "playwright";

const requireWeb = createRequire(new URL("../../apps/web/package.json", import.meta.url));
const requireDocs = createRequire(new URL("../../apps/docs-ui/package.json", import.meta.url));
const requireA11y = createRequire(requireDocs.resolve("@storybook/addon-a11y"));
const { expect } = requireWeb("@playwright/test");
const axeSource = requireA11y.resolve("axe-core/axe.min.js");
const base = process.env.PREVIEW_URL || "http://127.0.0.1:4327";
const shots = process.argv.includes("--shots");
const browser = await chromium.launch();

try {
  const page = await browser.newPage({
    viewport: { width: 1440, height: 900 },
    reducedMotion: "reduce",
  });
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("console", (message) => {
    if (message.type() === "error" || message.type() === "warning") errors.push(message.text());
  });

  async function open(path) {
    const response = await page.goto(new URL(path, base).href);
    assert.equal(response.status(), 200);
    await page.waitForFunction(() => document.readyState === "complete");
    await page.evaluate(() => document.fonts.ready);
  }

  async function axe(label) {
    await page.addScriptTag({ path: axeSource });
    const issues = await page.evaluate(async () =>
      (await window.axe.run()).violations.map(({ id, nodes }) => ({
        id,
        elements: nodes.map(({ target }) => target),
      })),
    );
    assert.deepEqual(issues, [], label);
  }

  async function verifyFit(label) {
    const fit = await page.evaluate(() => {
      const width = document.documentElement.clientWidth;
      const controls = [
        ...document.querySelectorAll("main input:not([type=hidden]), main button, main a"),
      ];
      return {
        width,
        scrollWidth: document.documentElement.scrollWidth,
        overflow: controls
          .filter((control) => {
            const { left, right, width: used } = control.getBoundingClientRect();
            return used && (left < -1 || right > width + 1);
          })
          .map((control) => control.textContent || control.id),
      };
    });
    assert.equal(fit.scrollWidth, fit.width, label);
    assert.deepEqual(fit.overflow, [], label);
  }

  await open("/");
  await expect(page.getByRole("link", { name: "Снятое мероприятие" })).toBeVisible();
  await page.locator('a.typeface-option[data-typeface="flex"]').press("Enter");
  await expect(page.locator("html")).toHaveAttribute("data-typeface", "flex");
  const wideTitle = page.getByRole("heading", { level: 1 });
  assert.equal(await wideTitle.evaluate((el) => getComputedStyle(el).fontStretch), "151%");
  const wideSearch = page.getByRole("searchbox", { name: "Поиск" });
  await wideSearch.fill("LLM");
  await wideSearch.press("Enter");
  await expect(page).toHaveURL(/font=flex.*q=LLM/);
  await page.getByRole("link", { name: "LLM в продакшене" }).press("Enter");
  await expect(wideTitle).toBeFocused();
  await page.getByRole("link", { name: "EN (English)" }).press("Enter");
  await expect(page.locator("html")).toHaveAttribute("data-typeface", "flex");
  await page.getByRole("link", { name: "Back to calendar" }).press("Enter");
  await expect(page.getByRole("link", { name: "LLMs in production" })).toBeFocused();
  await expect(page).toHaveURL(/font=flex.*q=LLM/);

  await open("/edition/");
  await expect(page.locator(".edition-item")).toHaveCount(6);
  await axe("edition desktop");
  await page.getByRole("link", { name: "К событиям" }).press("Enter");
  await expect(page.getByRole("heading", { name: "Все события" })).toBeVisible();
  const editionSeats = page.getByRole("checkbox", { name: "Только с местами" });
  await editionSeats.press("Space");
  await expect(page.locator(".edition-item")).toHaveCount(3);
  const editionEvent = page.getByRole("link", { name: "LLM в продакшене", exact: true });
  await editionEvent.press("Enter");
  await expect(page.getByRole("heading", { name: "Программа" })).toBeVisible();
  await axe("edition detail desktop");
  await page.getByRole("link", { name: "К афише" }).press("Enter");
  await expect(editionEvent).toBeFocused();
  await expect(editionSeats).toBeChecked();
  await open("/edition/?q=zzzz");
  await expect(page.getByRole("heading", { name: "События не найдены" })).toBeVisible();
  await open("/edition/?event=withdrawn");
  await expect(page.getByRole("heading", { name: "Событие недоступно" })).toBeVisible();

  for (const width of [1024, 820, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 844 });
    for (const lang of ["ru", "en"]) {
      for (const route of [
        `/edition/?lang=${lang}`,
        `/edition/?lang=${lang}&event=agents`,
        `/calendar/print/?lang=${lang}&font=days&event=agents`,
        `/calendar/night/?lang=${lang}&font=flex`,
        `/?lang=${lang}`,
      ]) {
        await open(route);
        await verifyFit(`${route}, ${width}px`);
      }
    }
  }
  await page.setViewportSize({ width: 1440, height: 900 });
  await open("/");
  await page.getByRole("link", { name: /Календарь событий: Кобальт/ }).click();
  await expect(page.locator(".event-row")).toHaveCount(6);
  await page.keyboard.press("Tab");
  await expect(page.getByRole("link", { name: "К содержимому" })).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(page.getByRole("heading", { level: 1 })).toBeFocused();

  const city = page.getByRole("combobox", { name: "Город" });
  await city.focus();
  assert.equal(await city.evaluate((element) => getComputedStyle(element).outlineStyle), "solid");
  await page.keyboard.press("Enter");
  await expect(page.getByRole("option", { name: "Все города" })).toBeFocused();
  await page.keyboard.press("ArrowDown");
  await expect(page.getByRole("option", { name: "Москва" })).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(city.locator('[data-slot="select-value"]')).toHaveText("Москва");
  await expect(city).toBeFocused();
  await expect(page.locator(".event-row")).toHaveCount(2);
  await expect(page).toHaveURL(/city=moscow/);
  await page.keyboard.press("Space");
  await expect(page.getByRole("option", { name: "Москва" })).toBeFocused();
  await page.keyboard.press("Escape");
  await expect(page.getByRole("listbox")).toHaveCount(0);
  await expect(city).toBeFocused();

  const dates = page.getByRole("button", { name: /Даты/ });
  await dates.focus();
  await page.keyboard.press("Enter");
  const dialog = page.getByRole("dialog", { name: "Диапазон дат" });
  await expect(dialog).toBeVisible();
  const from = dialog.getByRole("combobox", { name: "С", exact: true });
  const to = dialog.getByRole("combobox", { name: "По", exact: true });
  await expect(from).toBeFocused();
  await page.keyboard.press("Shift+Tab");
  await expect(dialog.getByRole("button", { name: "Применить" })).toBeFocused();
  await page.keyboard.press("Tab");
  await expect(from).toBeFocused();
  await page.keyboard.press("Space");
  await page.getByRole("listbox").waitFor();
  await page.keyboard.press("Escape");
  await expect(from).toBeFocused();
  await expect(dialog).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(dialog).toHaveCount(0);
  await expect(dates).toBeFocused();

  await dates.press("Enter");
  await from.click();
  await page.getByRole("option", { name: "12 дек.", exact: true }).click();
  await to.click();
  await page.getByRole("option", { name: "11 дек.", exact: true }).click();
  await dialog.getByRole("button", { name: "Применить" }).click();
  await expect(dialog.getByRole("alert")).toHaveText("Последняя дата не может быть раньше первой.");
  await expect(to).toBeFocused();
  await to.press("Enter");
  await page.getByRole("option", { name: "12 дек.", exact: true }).click();
  await axe("open date dialog");
  await dialog.getByRole("button", { name: "Применить" }).press("Enter");
  await expect(dialog).toHaveCount(0);
  await expect(dates).toBeFocused();
  await expect(page.locator(".event-row")).toHaveCount(1);
  await expect(page).toHaveURL(/from=2026-12-12&to=2026-12-12/);

  const seats = page.getByRole("checkbox", { name: "Только с местами" });
  await seats.press("Space");
  await expect(seats).toBeChecked();
  await expect(page).toHaveURL(/seats=1/);
  const event = page.getByRole("link", { name: "LLM в продакшене" });
  await event.press("Enter");
  await expect(page.getByRole("heading", { level: 1 })).toBeFocused();
  await expect(page.getByRole("heading", { name: "Программа" })).toBeVisible();
  await expect(page.getByText("Местное время, UTC+3")).toBeVisible();
  await page.getByRole("link", { name: "К календарю" }).press("Enter");
  await expect(event).toBeFocused();
  await expect(page).toHaveURL(/city=moscow.*seats=1#row-llm/);
  await event.press("Enter");
  await page.goBack();
  await expect(page.locator(".event-row")).toHaveCount(1);
  await page.getByRole("link", { name: "EN (English)" }).click();
  await expect(page.locator("html")).toHaveAttribute("lang", "en");
  const english = new URL(page.url()).searchParams;
  assert.equal(english.get("lang"), "en");
  assert.equal(english.get("city"), "moscow");
  assert.equal(english.get("seats"), "1");
  await expect(page.getByRole("link", { name: "LLMs in production" })).toBeVisible();
  const query = page.getByRole("searchbox", { name: "Search" });
  await query.fill("no-match");
  await query.press("Enter");
  await expect(page.getByRole("heading", { name: "No events found" })).toBeVisible();
  await page.getByRole("button", { name: "Reset filters" }).press("Enter");
  await expect(query).toBeFocused();
  await expect(query).toHaveValue("");
  await expect(page.locator(".event-row")).toHaveCount(6);
  await page.goBack();
  await expect(query).toHaveValue("no-match");
  await expect(page.getByRole("status")).toHaveText("0 events");

  await open("/calendar/?event=withdrawn");
  await expect(page.getByRole("heading", { name: "Событие недоступно" })).toBeVisible();
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", /noindex/);
  await expect(page.locator("main")).not.toContainText("LLM");
  assert.equal((await page.request.get(`${base}/calendar/?event=unknown`)).status(), 404);

  for (const [theme, poster, display] of [
    ["signal", "rgb(255, 133, 61)", "Unbounded"],
    ["print", "rgb(199, 30, 46)", "Dela Gothic One"],
    ["night", "rgb(35, 34, 36)", "Russo One"],
  ]) {
    await open(`/calendar/${theme}/`);
    await expect(page.locator("html")).toHaveAttribute("data-palette", theme);
    assert.equal(
      await page
        .locator(".poster")
        .evaluate((element) => getComputedStyle(element).backgroundColor),
      poster,
    );
    assert.match(
      await page.locator("h1").evaluate((element) => getComputedStyle(element).fontFamily),
      new RegExp(display.replaceAll(" ", ".*")),
    );
    await page.getByRole("link", { name: "LLM в продакшене" }).press("Enter");
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
  }

  for (const [width, height] of [
    [1440, 900],
    [1024, 768],
    [820, 1180],
    [768, 1024],
    [390, 844],
    [320, 740],
  ]) {
    await page.setViewportSize({ width, height });
    for (const lang of ["ru", "en"]) {
      for (const [label, suffix] of [
        ["catalog", ""],
        ["event", "&event=llm"],
      ]) {
        await open(`/calendar/?lang=${lang}${suffix}`);
        await verifyFit(`${label}, ${lang}, ${width}px`);
        if (lang === "ru" && (width === 1440 || width === 390)) {
          await axe(`${label}, ${width}px`);
          if (shots) {
            const file = fileURLToPath(
              new URL(
                `./shots/${label}-${width === 1440 ? "desktop" : "mobile"}.png`,
                import.meta.url,
              ),
            );
            await page.screenshot({ path: file, fullPage: true });
          }
        }
      }
    }
  }

  const touch = await browser.newPage({
    viewport: { width: 320, height: 740 },
    hasTouch: true,
    isMobile: true,
  });
  await touch.goto(`${base}/calendar/`);
  const seatsLabel = touch.locator('label[for="seats"]');
  const mobileSeats = touch.getByRole("checkbox", { name: "Только с местами" });
  await seatsLabel.tap();
  await expect(mobileSeats).toBeChecked();
  await expect(touch.locator(".event-row")).toHaveCount(3);
  const firstRow = touch.locator(".event-row").first();
  await firstRow.scrollIntoViewIfNeeded();
  const rowBox = await firstRow.boundingBox();
  const labelBox = await seatsLabel.boundingBox();
  assert.ok(rowBox && rowBox.height >= 44 && labelBox && labelBox.height >= 44);
  await touch.touchscreen.tap(rowBox.x + rowBox.width - 12, rowBox.y + 16);
  await expect(touch.getByRole("heading", { name: "LLM в продакшене" })).toBeVisible();

  const withoutJs = await browser.newPage({ javaScriptEnabled: false });
  await withoutJs.goto(`${base}/calendar/?lang=en&city=moscow`);
  await expect(withoutJs.locator(".event-row")).toHaveCount(2);
  await withoutJs.getByRole("link", { name: "LLMs in production" }).click();
  await expect(withoutJs.getByRole("heading", { name: "Programme" })).toBeVisible();

  assert.deepEqual(errors, [], "browser console");
  console.log(
    "PASS: filters, keyboard and focus, touch targets, history, RU/EN, empty/withdrawn, SSR without JS, axe and 320–1440 px.",
  );
} finally {
  await browser.close();
}
