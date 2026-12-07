import { expect, test } from "@playwright/test";

const orderId = "8bb589ff-680e-4323-8d55-89d81b62e86a";
const registrationId = "6bb589ff-680e-4323-8d55-89d81b62e86a";
const api = `/api/orders/${orderId}`;
const headers = {
  "cache-control": "no-store",
  "x-request-id": "cancel-fixture",
  "access-control-expose-headers": "X-Request-ID",
};

test("re-previews stale terms and releases only the colleague's place before the refund settles", async ({
  page,
  context,
  baseURL,
}, { project }) => {
  await context.addCookies([
    { name: "eventhub_session", value: `workspace-colleague-${project.name}`, url: baseURL! },
  ]);
  const body = { scope: "selected", registrationIds: [registrationId] };
  let previews = 0;
  const confirmations: { token?: string; key?: string }[] = [];
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers }),
  );
  await page.route(`**${api}/cancellation-previews`, async (route) => {
    expect(route.request().postDataJSON()).toEqual(body);
    await route.fulfill({
      headers,
      json: {
        previewToken: `terms-${++previews}`,
        registrationIds: [registrationId],
        refund: { status: "processing" },
      },
    });
  });
  await page.route(`**${api}/cancellations`, async (route) => {
    expect(route.request().postDataJSON()).toEqual(body);
    const requestHeaders = route.request().headers();
    expect(requestHeaders["x-csrf-token"]).toBe("fixture-csrf");
    confirmations.push({
      token: requestHeaders["cancellation-preview"],
      key: requestHeaders["idempotency-key"],
    });
    if (confirmations.length === 1) {
      await route.fulfill({
        status: 409,
        headers,
        contentType: "application/problem+json",
        body: JSON.stringify({
          type: "about:blank",
          title: "Conflict",
          status: 409,
          code: "CANCELLATION_PREVIEW_STALE",
          requestId: "cancel-fixture",
        }),
      });
      return;
    }
    if (confirmations.length === 2) {
      await route.abort();
      return;
    }
    await route.fulfill({
      headers,
      json: {
        cancellationId: orderId,
        orderId,
        cancelledAt: "2028-04-04T10:00:00Z",
        releasedRegistrationIds: [registrationId],
        refund: { status: "processing" },
      },
    });
  });
  await page.goto("/en/workspace/registrations");
  await page.getByRole("button", { name: "Cancel registration" }).click();
  const dialog = page.getByRole("dialog", { name: "Review cancellation" });
  await expect(dialog.getByRole("status")).toContainText("Places to release: 1");
  await expect(dialog.getByRole("status")).toContainText("Refund processing");
  await expect(dialog.getByRole("button", { name: "Keep reservation" })).toBeFocused();
  expect(confirmations).toHaveLength(0);
  await dialog.getByRole("button", { name: "Confirm cancellation" }).click();
  await expect(dialog.getByRole("alert")).toHaveText("Conditions changed. Review the new preview.");
  await expect(dialog.getByRole("button", { name: "Confirm cancellation" })).toBeEnabled();
  expect(confirmations).toHaveLength(1);
  expect(previews).toBe(2);
  await dialog.getByRole("button", { name: "Confirm cancellation" }).click();
  await expect(dialog.getByText("Could not verify the result.", { exact: false })).toBeVisible();
  await dialog.getByRole("button", { name: "Confirm cancellation" }).click();
  await expect(page.getByText("Place released.")).toBeVisible();
  const receipt = page.getByRole("status").filter({ hasText: "Place released." });
  await expect(receipt).toBeFocused();
  await expect(receipt).toContainText("Refund processing");
  await expect(page.getByText("Refund processing", { exact: true })).toBeVisible();
  await expect(page.getByText("Confirmed", { exact: true })).toHaveCount(0);
  expect(confirmations).toEqual([
    { token: "terms-1", key: expect.any(String) },
    { token: "terms-2", key: expect.any(String) },
    { token: "terms-2", key: confirmations[1]?.key },
  ]);
  expect(confirmations[0]?.key).not.toBe(confirmations[1]?.key);
});

test("cancels the whole unpaid order on the existing order page", async ({
  page,
  context,
  baseURL,
}) => {
  const heldOrderId = "68362dac-f3a5-4060-b062-a692f736143f";
  await context.addCookies([{ name: "eventhub_session", value: "booking-account", url: baseURL! }]);
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-csrf" }, headers }),
  );
  await page.route(`**/api/orders/${heldOrderId}/cancellation-previews`, async (route) => {
    expect(route.request().postDataJSON()).toEqual({ scope: "whole" });
    await route.fulfill({
      headers,
      json: {
        previewToken: "whole-terms",
        registrationIds: [registrationId],
        refund: { status: "notApplicable" },
      },
    });
  });
  let confirmed = 0;
  await page.route(`**/api/orders/${heldOrderId}/cancellations`, async (route) => {
    expect(route.request().postDataJSON()).toEqual({ scope: "whole" });
    expect(route.request().headers()["cancellation-preview"]).toBe("whole-terms");
    confirmed++;
    await route.fulfill({
      headers,
      json: {
        cancellationId: orderId,
        orderId: heldOrderId,
        cancelledAt: "2026-12-01T10:01:00Z",
        releasedRegistrationIds: [registrationId],
        refund: { status: "notApplicable" },
      },
    });
  });
  await page.goto(`/en/orders/${heldOrderId}`);
  const trigger = page.getByRole("button", { name: "Cancel order" });
  await expect(trigger).toBeVisible();
  await expect(page.getByRole("button", { name: "Cancel registration" })).toHaveCount(0);
  for (
    let step = 0;
    step < 20 && !(await trigger.evaluate((node) => node === document.activeElement));
    step++
  ) {
    await page.keyboard.press("Tab");
  }
  await expect(trigger).toBeFocused();
  await page.keyboard.press("Enter");
  const dialog = page.getByRole("dialog", { name: "Review cancellation" });
  await expect(dialog).toHaveAccessibleDescription(
    "Check which places will be released and what happens to the payment.",
  );
  await expect(dialog.getByRole("status")).toContainText("No refund is needed.");
  const keep = dialog.getByRole("button", { name: "Keep reservation" });
  const confirm = dialog.getByRole("button", { name: "Confirm cancellation" });
  await expect(keep).toBeFocused();
  await page.keyboard.press("Tab");
  await expect(confirm).toBeFocused();
  await page.keyboard.press("Tab");
  await expect(keep).toBeFocused();
  await page.keyboard.press("Escape");
  await expect(dialog).toHaveCount(0);
  await expect(trigger).toBeFocused();
  expect(confirmed).toBe(0);
  await page.keyboard.press("Enter");
  await expect(confirm).toBeEnabled();
  await page.keyboard.press("Tab");
  await expect(confirm).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(page.getByText("The order has been cancelled.")).toBeVisible();
  await expect(trigger).toHaveCount(0);
  expect(confirmed).toBe(1);
});
