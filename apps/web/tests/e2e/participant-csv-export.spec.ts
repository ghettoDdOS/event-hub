import { readFile } from "node:fs/promises";

import type { ParticipantCsvExport } from "@eventhub/api-client/types";
import { expect, test, type Page } from "@playwright/test";

import en from "../../src/shared/i18n/messages/en.json" with { type: "json" };
import ru from "../../src/shared/i18n/messages/ru.json" with { type: "json" };

const eventId = "8bb589ff-680e-4323-8d55-89d81b62e86a";
const exportId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const path = `/workspace/events/${eventId}/participants`;
const apiOrigin = process.env.NEXT_PUBLIC_API_URL ?? "https://api.eventhub.example.test";
const csv = Buffer.from(
  "\uFEFFe-mail,имя,дата записи,статус записи\r\nsynthetic@example.test,Анна,,Бронь\r\n",
);
const ready: ParticipantCsvExport = {
  eventId,
  exportId,
  filterStatus: null,
  status: "ready",
  downloadAvailable: true,
  createdAt: "2026-12-04T10:00:00Z",
  readyAt: "2026-12-04T10:01:00Z",
  expiresAt: "2026-12-05T10:01:00Z",
};

async function keyboardActivate(page: Page, name: string) {
  const button = page.getByRole("button", { name, exact: true });
  for (let index = 0; index < 25; index++) {
    await page.keyboard.press("Tab");
    if (await button.evaluate((element) => element === document.activeElement)) break;
  }
  await expect(button).toBeFocused();
  await page.keyboard.press("Enter");
}

for (const locale of ["ru", "en"] as const) {
  test(`exports the filter, not the current page, while the participant list stays usable in ${locale}`, async ({
    page,
    context,
    baseURL,
  }, { project }) => {
    await context.addCookies([
      {
        name: "eventhub_session",
        value: `workspace-csv-navigation-${locale}-${project.name}`,
        url: baseURL!,
      },
    ]);
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    const posts: { body: unknown; key: string | undefined; url: string }[] = [];
    let state: ParticipantCsvExport = { ...ready, status: "preparing", downloadAvailable: false };
    await page.route(`${apiOrigin}/api/**`, async (route) => {
      const request = route.request();
      const url = new URL(request.url());
      const headers = {
        "Cache-Control": "no-store",
        "X-Request-ID": "csv-route",
        "Access-Control-Expose-Headers": "X-Request-ID",
      };
      if (url.pathname === "/api/csrf") {
        await route.fulfill({ json: { token: "synthetic-csv-csrf" }, headers });
      } else if (request.method() === "POST") {
        posts.push({
          body: request.postDataJSON(),
          key: request.headers()["idempotency-key"],
          url: request.url(),
        });
        await route.fulfill({ status: 202, json: state, headers });
      } else if (url.pathname.endsWith("/download")) {
        await route.fulfill({
          body: csv,
          contentType: "text/csv; charset=UTF-8",
          headers: { ...headers, "Cache-Control": "no-store, private" },
        });
      } else {
        await route.fulfill({ json: state, headers });
      }
    });
    await page.goto(`/${locale}${path}?cursor=participants-next`);
    const messages = locale === "ru" ? ru : en;
    const m = messages.ParticipantCsvExport;
    await keyboardActivate(page, m.create);
    const status = page.getByRole("status", { name: m.label });
    await expect(status).toHaveText(m.preparing);
    await expect(page.getByRole("button", { name: m.preparing, exact: true })).toBeDisabled();
    expect(posts).toHaveLength(1);
    expect(posts[0]!.body).toEqual({ status: null });
    expect(posts[0]!.url).toBe(`${apiOrigin}/api/events/${eventId}/participants/exports`);
    expect(posts[0]!.key).toBeTruthy();

    const firstPage = page.getByRole("link", { name: messages.Workspace.firstPage, exact: true });
    await expect(firstPage).toHaveCSS("display", "flex");
    await expect(
      page.getByRole("link", {
        name: messages.Workspace.registrationStatus.confirmed,
        exact: true,
      }),
    ).toHaveCSS("display", "flex");
    const labelBounds = await firstPage.evaluate((element) => {
      const range = document.createRange();
      range.selectNodeContents(element);
      const label = range.getBoundingClientRect();
      const link = element.getBoundingClientRect();
      return { top: label.top - link.top, bottom: link.bottom - label.bottom };
    });
    expect(labelBounds.top).toBeGreaterThanOrEqual(0);
    expect(labelBounds.bottom).toBeGreaterThanOrEqual(0);
    await firstPage.click();
    await expect(
      page.getByRole("rowheader", { name: "Expired private participant" }),
    ).toBeVisible();
    await page
      .getByRole("link", { name: messages.Workspace.registrationStatus.confirmed, exact: true })
      .click();
    await expect(page.getByRole("rowheader", { name: "First private participant" })).toBeVisible();
    await page.getByRole("link", { name: messages.Workspace.nextPage, exact: true }).click();
    await expect(page.getByRole("rowheader", { name: "Second private participant" })).toBeVisible();
    await expect(status).toHaveText(m.preparing);
    await expect(page.getByRole("group", { name: m.label })).toContainText(m.all);
    expect(posts).toHaveLength(1);
    state = ready;
    await expect(status).toHaveText(m.ready);
    const downloaded = page.waitForEvent("download");
    await keyboardActivate(page, m.download);
    const download = await downloaded;
    expect(download.suggestedFilename()).toBe("participants.csv");
    expect(await readFile((await download.path())!)).toEqual(csv);
    await expect(status).toHaveText(m.saved);
    await page.screenshot({ path: test.info().outputPath("integrated-csv.png"), fullPage: true });
    expect(await page.content()).not.toContain("synthetic-csv-csrf");
    expect(await page.content()).not.toContain("synthetic@example.test");
    expect(
      await page.locator("body").evaluate((body) => body.scrollWidth <= window.innerWidth),
    ).toBe(true);
    expect(errors).toEqual([]);
  });
}

for (const locale of ["ru", "en"] as const) {
  test(`explains the limit and regenerates an expired export in ${locale}`, async ({
    page,
    context,
    baseURL,
  }, { project }) => {
    if (project.name === "mobile") await page.setViewportSize({ width: 320, height: 800 });
    await context.addCookies([
      { name: "eventhub_session", value: `workspace-csv-${locale}-${project.name}`, url: baseURL! },
    ]);
    const m = (locale === "ru" ? ru : en).ParticipantCsvExport;
    const posts: { status: unknown; key: string | undefined }[] = [];
    await page.route(`${apiOrigin}/api/**`, async (route) => {
      const request = route.request();
      const headers = {
        "Cache-Control": "no-store",
        "X-Request-ID": "csv-route",
        "Access-Control-Expose-Headers": "X-Request-ID",
      };
      if (request.url().endsWith("/csrf")) {
        await route.fulfill({ json: { token: "synthetic-csv-csrf" }, headers });
      } else if (request.method() === "POST") {
        const status = request.postDataJSON().status;
        posts.push({ status, key: request.headers()["idempotency-key"] });
        await route.fulfill({
          status: 202,
          json:
            posts.length === 1
              ? {
                  ...ready,
                  filterStatus: status,
                  status: "failed",
                  downloadAvailable: false,
                  failureCode: "EXPORT_TOO_LARGE",
                }
              : { ...ready, filterStatus: status },
          headers,
        });
      } else if (request.url().endsWith("/download")) {
        await route.fulfill({
          status: 410,
          contentType: "application/problem+json",
          json: {
            type: "about:blank",
            title: "internal diagnostic",
            status: 410,
            code: "EXPORT_EXPIRED",
            requestId: "csv-route",
          },
          headers,
        });
      } else {
        throw new Error(`Unexpected CSV request: ${request.method()}`);
      }
    });
    await page.goto(`/${locale}/workspace/events`);
    await page
      .getByRole("link", {
        name: locale === "ru" ? "Рабочая конференция" : "Workspace conference",
        exact: true,
      })
      .click();
    await expect(page).toHaveURL(`/${locale}${path}`);
    await page.getByRole("button", { name: m.create, exact: true }).click();
    await expect(page.getByRole("group", { name: m.label }).getByRole("alert")).toHaveText(
      m.tooLarge,
    );
    await expect(page.getByRole("button", { name: m.download, exact: true })).toHaveCount(0);
    await page
      .getByRole("link", {
        name: locale === "ru" ? "Подтверждено" : "Confirmed",
        exact: true,
      })
      .click();
    await page.getByRole("button", { name: m.again, exact: true }).click();
    const status = page.getByRole("status", { name: m.label });
    await expect(status).toHaveText(m.ready);
    await page.getByRole("button", { name: m.download, exact: true }).click();
    await expect(status).toHaveText(m.expired);
    await page.getByRole("button", { name: m.again, exact: true }).click();
    await expect(status).toHaveText(m.ready);
    expect(posts.map((post) => post.status)).toEqual([null, "confirmed", "confirmed"]);
    expect(new Set(posts.map((post) => post.key)).size).toBe(3);
    await page.screenshot({
      path: test.info().outputPath(`integrated-csv-${locale}.png`),
      fullPage: true,
    });
    const bounds = await page.getByRole("group", { name: m.label }).boundingBox();
    expect(bounds!.x).toBeGreaterThanOrEqual(0);
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(page.viewportSize()!.width);
    expect(
      await page.locator("body").evaluate((body) => body.scrollWidth <= window.innerWidth),
    ).toBe(true);
    expect(await page.content()).not.toContain("internal diagnostic");
  });
}

test("does not offer an export without an authorized valid list read", async ({ page }) => {
  for (const suffix of ["", "?status=invalid"]) {
    await page.goto(`/en${path}${suffix}`);
    await expect(page.getByRole("main").getByRole("alert")).toBeVisible();
    await expect(page.getByRole("group", { name: en.ParticipantCsvExport.label })).toHaveCount(0);
    await expect(page.getByRole("table")).toHaveCount(0);
  }
});

for (const locale of ["ru", "en"] as const) {
  for (const action of ["create", "poll", "download"] as const) {
    test(`clears participant data after CSV ${action} access is denied in ${locale}`, async ({
      page,
      context,
      baseURL,
    }, { project }) => {
      await context.addCookies([
        {
          name: "eventhub_session",
          value: `workspace-csv-denied-${locale}-${action}-${project.name}`,
          url: baseURL!,
        },
      ]);
      const messages = locale === "ru" ? ru : en;
      const m = messages.ParticipantCsvExport;
      await page.route(`${apiOrigin}/api/**`, async (route) => {
        const request = route.request();
        const headers = {
          "Cache-Control": "no-store",
          "X-Request-ID": "csv-denied",
          "Access-Control-Expose-Headers": "X-Request-ID",
        };
        if (request.url().endsWith("/csrf")) {
          await route.fulfill({ json: { token: "synthetic-csv-csrf" }, headers });
        } else if (request.method() === "POST" && action !== "create") {
          await route.fulfill({
            status: 202,
            json:
              action === "poll"
                ? { ...ready, status: "preparing", downloadAvailable: false }
                : ready,
            headers,
          });
        } else {
          await route.fulfill({
            status: 403,
            contentType: "application/problem+json",
            json: {
              type: "about:blank",
              title: "Forbidden",
              status: 403,
              code: "ORGANIZATIONAL_ACCESS_REQUIRED",
              requestId: "csv-denied",
            },
            headers,
          });
        }
      });
      await page.goto(`/${locale}${path}`);
      await expect(
        page.getByRole("rowheader", { name: "Expired private participant" }),
      ).toBeVisible();
      await page.getByRole("button", { name: m.create, exact: true }).click();
      if (action === "download") {
        await page.getByRole("button", { name: m.download, exact: true }).click();
      }
      const main = page.getByRole("main");
      await expect(main.getByRole("alert")).toHaveText([m.access]);
      await expect(main.getByRole("table")).toHaveCount(0);
      await expect(main.getByRole("group", { name: m.label })).toHaveCount(0);
      await expect(main).not.toContainText("Expired private participant");
      await expect(main).not.toContainText("Expired.private.participant@example.test");
      await expect(main).not.toContainText(messages.Workspace.overCapacity);
    });
  }
}
