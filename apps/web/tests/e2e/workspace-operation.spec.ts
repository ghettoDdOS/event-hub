import { expect, test } from "@playwright/test";

const operationId = "9bb589ff-680e-4323-8d55-89d81b62e86a";
const route = `/en/workspace/operations/${operationId}`;
const api = `/api/admin/operations/${operationId}`;
const headers = {
  "cache-control": "no-store",
  "x-request-id": "operation-fixture",
  "access-control-expose-headers": "X-Request-ID",
};

test("confirms one retry of the original operation and reads its current stage", async ({
  page,
  context,
  baseURL,
}, { project }) => {
  await context.addCookies([
    { name: "eventhub_session", value: `workspace-admin-${project.name}`, url: baseURL! },
  ]);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers }),
  );
  const attempts: { method: string; key?: string; csrf?: string; body: string | null }[] = [];
  await page.route(`**${api}/retry`, async (route) => {
    const request = route.request();
    const requestHeaders = request.headers();
    attempts.push({
      method: request.method(),
      key: requestHeaders["idempotency-key"],
      csrf: requestHeaders["x-csrf-token"],
      body: request.postData(),
    });
    await route.fulfill({
      status: 202,
      headers,
      json: { operationId, retryId: "7bb589ff-680e-4323-8d55-89d81b62e86a", status: "accepted" },
    });
  });
  await page.route(`**${api}`, (route) =>
    route.fulfill({
      headers,
      json: {
        operationId,
        kind: "payment.refund",
        stage: "started",
        code: null,
        history: [
          {
            mode: "operator_retry",
            stage: "queued",
            code: null,
            queuedAt: "2028-04-04T12:00:00Z",
            updatedAt: "2028-04-04T12:00:00Z",
          },
        ],
        historyTruncated: false,
      },
    }),
  );
  const response = await page.goto(route);
  expect(response?.headers()["cache-control"]).toContain("no-store");
  await expect(
    page.getByText("Provider outcome is unknown.", { exact: true }).first(),
  ).toBeVisible();
  const trigger = page.getByRole("button", { name: "Request retry" });
  await trigger.click();
  const dialog = page.getByRole("dialog", { name: "Retry the original operation?" });
  await expect(dialog.getByRole("button", { name: "Cancel" })).toBeFocused();
  await page.keyboard.press("Escape");
  await expect(dialog).toHaveCount(0);
  await expect(trigger).toBeFocused();
  expect(attempts).toHaveLength(0);
  await trigger.click();
  await dialog.getByRole("button", { name: "Confirm retry" }).click();
  await expect(page.getByRole("status")).toHaveText("Retry accepted. Execution is not confirmed.");
  await expect(page.getByRole("table").getByText("Queued", { exact: true })).toBeVisible();
  await expect(page.getByText("Started", { exact: true })).toBeVisible();
  await expect(trigger).toBeDisabled();
  expect(attempts).toEqual([
    { method: "POST", key: expect.any(String), csrf: "fixture-csrf", body: null },
  ]);
});

test("revoked admin cannot repeat and no protected operation stays visible", async ({
  page,
  request,
  context,
  baseURL,
}, { project }) => {
  const forbidden = await request.get(route, {
    headers: { Cookie: `eventhub_session=workspace-organizer-${project.name}` },
  });
  const html = await forbidden.text();
  expect(html).toContain("Access denied.");
  expect(html).not.toMatch(/Provider outcome is unknown|Request retry|payment\.refund/);

  await context.addCookies([
    { name: "eventhub_session", value: `workspace-admin-revoked-${project.name}`, url: baseURL! },
  ]);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers }),
  );
  await page.route(`**${api}/retry`, (route) =>
    route.fulfill({
      status: 403,
      headers,
      contentType: "application/problem+json",
      body: JSON.stringify({
        type: "about:blank",
        title: "private rejection diagnostic",
        status: 403,
        code: "ADMIN_REQUIRED",
        requestId: "operation-fixture",
      }),
    }),
  );
  await page.goto(route);
  await page.getByRole("button", { name: "Request retry" }).click();
  await page.getByRole("button", { name: "Confirm retry" }).click();
  await expect(page.getByRole("main").getByRole("alert")).toHaveText("Access denied.");
  await expect(page.getByRole("table")).toHaveCount(0);
  await expect(page.getByRole("button", { name: "Request retry" })).toHaveCount(0);
  await expect(page.getByRole("status")).toHaveCount(0);
  expect(await page.locator("main").innerText()).not.toContain("private rejection diagnostic");
});

test("keeps the retry key after an uncertain response and never reports a rejected retry as accepted", async ({
  page,
  context,
  baseURL,
}, { project }) => {
  await context.addCookies([
    {
      name: "eventhub_session",
      value: `workspace-admin-uncertain-${project.name}`,
      url: baseURL!,
    },
  ]);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers }),
  );
  const keys: (string | undefined)[] = [];
  await page.route(`**${api}/retry`, async (route) => {
    keys.push(route.request().headers()["idempotency-key"]);
    if (keys.length === 1) {
      await route.abort("connectionreset");
      return;
    }
    await route.fulfill({
      status: 409,
      headers,
      contentType: "application/problem+json",
      body: JSON.stringify({
        type: "about:blank",
        title: "Retry rejected",
        status: 409,
        code: "OPERATION_NOT_RETRYABLE",
        requestId: "operation-fixture",
      }),
    });
  });
  await page.route(`**${api}`, (route) =>
    route.fulfill({
      headers,
      json: {
        operationId,
        kind: "payment.refund",
        stage: "started",
        code: null,
        history: [
          {
            mode: "original",
            stage: "failed",
            code: "external_outcome_unknown",
            queuedAt: "2028-04-04T12:00:00Z",
            updatedAt: "2028-04-04T12:00:00Z",
          },
        ],
        historyTruncated: false,
      },
    }),
  );
  await page.goto(route);
  const trigger = page.getByRole("button", { name: "Request retry" });
  const confirm = page.getByRole("button", { name: "Confirm retry" });
  await trigger.click();
  await confirm.click();
  await expect(
    page.getByText("The retry response could not be verified.", { exact: false }),
  ).toBeVisible();
  await trigger.click();
  await confirm.click();
  await expect(
    page.getByText("The server did not accept the retry in its current state."),
  ).toBeVisible();
  await expect(page.getByRole("status")).toHaveCount(0);
  expect(keys).toEqual([expect.any(String), keys[0]]);
});
