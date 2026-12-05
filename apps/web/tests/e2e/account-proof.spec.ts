import { expect, test } from "@playwright/test";

const proof = "A".repeat(43);
const event = "/en/events/1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";

test("resends a recovery link and resets the password without sending the proof in a URL", async ({
  page,
  context,
  baseURL,
}) => {
  const headers = {
    "Access-Control-Allow-Origin": new URL(baseURL!).origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Access-Control-Allow-Methods": "GET, POST",
    "Access-Control-Allow-Headers": "Content-Type, X-CSRF-Token",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-recovery",
  };
  const requests: string[] = [];
  context.on("request", (request) => requests.push(request.url()));
  await context.route("**/api/csrf", (route) =>
    route.fulfill({ headers, json: { token: "fixture-csrf" } }),
  );
  let deliveries = 0;
  await context.route("**/api/identity/password-recovery-requests", async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers });
      return;
    }
    expect(route.request().postDataJSON()).toEqual({ email: "person@example.test", locale: "en" });
    deliveries++;
    await route.fulfill({ status: 202, headers });
  });
  let uses = 0;
  await context.route("**/api/identity/password-resets", async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers });
      return;
    }
    expect(route.request().headers()["x-csrf-token"]).toBe("fixture-csrf");
    expect(route.request().postDataJSON()).toEqual({ proof, password: "my new password" });
    uses++;
    await route.fulfill({ status: 204, headers });
  });
  await page.goto(`/en/forgot-password?${new URLSearchParams({ next: event })}`);
  await page.getByLabel("Email address").fill("person@example.test");
  await page.getByRole("button", { name: "Send link", exact: true }).click();
  await expect(page.getByRole("status")).toContainText("Check your inbox");
  await page.getByRole("button", { name: "Send another email" }).click();
  await expect.poll(() => deliveries).toBe(2);
  const tab = await context.newPage();
  await tab.goto(`/en/reset-password#proof=${proof}`);
  await expect(tab).toHaveURL(`${baseURL}/en/reset-password`);
  expect(uses).toBe(0);
  await tab.getByLabel("New password").fill("my new password");
  await tab.getByRole("button", { name: "Save password" }).click();
  await expect(tab.getByRole("status")).toContainText("Password saved");
  await expect(tab.getByRole("link", { name: "Sign in" })).toHaveAttribute(
    "href",
    `/en/sign-in?${new URLSearchParams({ next: event })}`,
  );
  expect(requests.some((url) => url.includes(proof))).toBe(false);
});

test("requests another verification email and continues to the Russian catalog without context", async ({
  page,
  context,
  baseURL,
}) => {
  const headers = {
    "Access-Control-Allow-Origin": new URL(baseURL!).origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Access-Control-Allow-Methods": "GET, POST",
    "Access-Control-Allow-Headers": "Content-Type, X-CSRF-Token",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-verification",
  };
  await context.route("**/api/csrf", (route) =>
    route.fulfill({ headers, json: { token: "fixture-csrf" } }),
  );
  await context.route("**/api/identity/email-verification-requests", async (route) => {
    if (route.request().method() !== "OPTIONS")
      expect(route.request().postDataJSON()).toEqual({
        email: "person@example.test",
        locale: "ru",
      });
    await route.fulfill({ status: route.request().method() === "OPTIONS" ? 204 : 202, headers });
  });
  await context.route("**/api/identity/email-verifications", async (route) => {
    if (route.request().method() !== "OPTIONS")
      expect(route.request().postDataJSON()).toEqual({ proof, password: "my new password" });
    await route.fulfill({ status: 204, headers });
  });
  await page.goto("/ru/resend-verification");
  await page.getByLabel("Электронная почта").fill("person@example.test");
  await page.getByRole("button", { name: "Отправить ссылку", exact: true }).click();
  await expect(page.getByRole("status")).toContainText("Проверьте почту");
  await page.goto(`/ru/verify-email#proof=${proof}`);
  await expect(page).toHaveURL(`${baseURL}/ru/verify-email`);
  await page.getByLabel("Новый пароль").fill("my new password");
  await page.getByRole("button", { name: "Подтвердить почту" }).click();
  await expect(page.getByRole("status")).toContainText("Почта подтверждена");
  await expect(page.getByRole("link", { name: "Войти", exact: true })).toHaveAttribute(
    "href",
    `/ru/sign-in?${new URLSearchParams({ next: "/ru" })}`,
  );
});

test("registers, confirms from a second tab, and rejects a reused code", async ({
  page,
  context,
  baseURL,
}) => {
  const headers = {
    "Access-Control-Allow-Origin": new URL(baseURL!).origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Access-Control-Allow-Methods": "GET, POST",
    "Access-Control-Allow-Headers": "Content-Type, X-CSRF-Token",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-proof",
  };
  let uses = 0;
  await context.route("**/api/csrf", (route) =>
    route.fulfill({ headers, json: { token: "fixture-csrf" } }),
  );
  await context.route("**/api/identity/registrations", async (route) => {
    if (route.request().method() !== "OPTIONS") {
      expect(route.request().postDataJSON()).toEqual({
        name: "Example Person",
        email: "person@example.test",
        password: "example password",
        locale: "en",
      });
    }
    await route.fulfill({ status: route.request().method() === "OPTIONS" ? 204 : 202, headers });
  });
  await context.route("**/api/identity/email-verifications", async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers });
      return;
    }
    expect(route.request().url()).not.toContain(proof);
    expect(route.request().postDataJSON()).toEqual({ proof, password: "my new password" });
    if (++uses === 1) await route.fulfill({ status: 204, headers });
    else
      await route.fulfill({
        status: 422,
        headers,
        contentType: "application/problem+json",
        json: {
          type: "about:blank",
          title: "Invalid proof",
          code: "INVALID_PROOF",
          status: 422,
          requestId: "fixture-proof",
        },
      });
  });

  await page.goto(`/en/register?${new URLSearchParams({ next: event })}`);
  await page.getByLabel("Name", { exact: true }).fill("Example Person");
  await page.getByLabel("Email address").fill("person@example.test");
  await page.getByLabel("Password", { exact: true }).fill("example password");
  await page.getByRole("button", { name: "Create an account" }).click();
  await expect(page.getByRole("status")).toContainText("Check your inbox");

  const tab = await context.newPage();
  async function openProof() {
    const response = await tab.goto(`/en/verify-email#proof=${proof}`);
    expect(await response?.text()).not.toContain(proof);
    await expect(tab).toHaveURL(`${baseURL}/en/verify-email`);
    await tab.getByLabel("New password").fill("my new password");
  }
  await openProof();
  expect(uses).toBe(0);
  await tab.getByRole("button", { name: "Confirm your email" }).click();
  await expect(tab.getByRole("status")).toContainText("Email confirmed");
  const signIn = await tab.getByRole("link", { name: "Sign in" }).getAttribute("href");
  expect(new URL(signIn!, baseURL).searchParams.get("next")).toBe(event);
  await tab.goto("about:blank");
  await openProof();
  expect(uses).toBe(1);
  await tab.getByRole("button", { name: "Confirm your email" }).click();
  await expect(tab.getByRole("main").getByRole("alert")).toContainText("already used");
  await expect(tab.getByRole("main").getByRole("alert").getByText("already used")).toBeFocused();
});
