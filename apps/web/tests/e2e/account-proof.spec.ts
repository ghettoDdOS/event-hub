import { expect, test } from "@playwright/test";

const proof = "A".repeat(43);
const password = "Example password 42!";

test("mail link sends the proof only on explicit submit and rejects reuse", async ({
  page,
  baseURL,
}) => {
  const headers = {
    "Access-Control-Allow-Origin": baseURL!,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-proof",
  };
  let submissions = 0;
  const requests: string[] = [];
  page.on("request", (request) => requests.push(request.url()));
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-proof-csrf" }, headers }),
  );
  await page.route("**/api/identity/email-verifications", async (route) => {
    expect(route.request().method()).toBe("POST");
    expect(route.request().headers()["x-csrf-token"]).toBe("fixture-proof-csrf");
    expect(route.request().postDataJSON()).toEqual({ proof, password });
    if (++submissions === 1) return route.fulfill({ status: 204, headers });
    return route.fulfill({
      status: 422,
      contentType: "application/problem+json",
      headers,
      json: {
        type: "about:blank",
        title: "Used proof",
        status: 422,
        code: "INVALID_PROOF",
        requestId: "fixture-proof",
      },
    });
  });

  const link = `/en/verify-email#proof=${proof}`;
  const submit = page.getByRole("button", { name: "Confirm email" });
  await page.goto(link);
  await expect(submit).toBeEnabled();
  await expect(page).toHaveURL("/en/verify-email");
  expect(submissions).toBe(0);
  await page.getByLabel("New password").fill(password);
  await submit.click();
  await expect(page.getByRole("status")).toContainText("Email confirmed");
  await expect(page.getByRole("link", { name: "Sign in" })).toHaveAttribute("href", "/en/login");
  await page.goto("/en");
  await page.goto(link);
  await page.getByLabel("New password").fill(password);
  await submit.click();
  const error = page.getByRole("main").getByRole("alert").getByRole("paragraph");
  await expect(error).toContainText("invalid or has expired");
  await expect(error).toBeFocused();
  expect(submissions).toBe(2);
  expect(requests.every((url) => !url.includes(proof))).toBe(true);
});

test("Russian account forms submit to the Identity endpoints and reset without an HTTP proof URL", async ({
  page,
  baseURL,
}) => {
  const headers = {
    "Access-Control-Allow-Origin": baseURL!,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-proof",
  };
  const email = "participant@example.test";
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ json: { token: "fixture-proof-csrf" }, headers }),
  );
  const requests: string[] = [];
  page.on("request", (request) => requests.push(request.url()));
  for (const [path, endpoint, label] of [
    ["register", "registrations", "Создать аккаунт"],
    [
      "resend-verification",
      "email-verification-requests",
      "Отправить письмо подтверждения повторно",
    ],
    ["forgot-password", "password-recovery-requests", "Отправить ссылку для сброса пароля"],
  ] as const) {
    await page.route(`**/api/identity/${endpoint}`, (route) => {
      expect(route.request().postDataJSON()).toEqual({
        email,
        locale: "ru",
        ...(path === "register" ? { name: "Участник", password } : {}),
      });
      return route.fulfill({ status: 202, headers });
    });
    await page.goto(`/ru/${path}`);
    await page.getByLabel("Электронная почта").fill(email);
    if (path === "register") {
      await page.getByLabel("Имя и фамилия").fill("Участник");
      await page.getByLabel("Новый пароль").fill(password);
    }
    await page.getByRole("button", { name: label }).click();
    await expect(page.getByRole("status")).toContainText("мы отправим письмо");
  }
  let resets = 0;
  await page.route("**/api/identity/password-resets", (route) => {
    resets++;
    expect(route.request().postDataJSON()).toEqual({ proof, password });
    return route.fulfill({ status: 204, headers });
  });
  await page.goto(`/ru/reset-password#proof=${proof}`);
  const submit = page.getByRole("button", { name: "Сменить пароль" });
  await expect(submit).toBeEnabled();
  await expect(page).toHaveURL("/ru/reset-password");
  expect(resets).toBe(0);
  await page.getByLabel("Новый пароль").fill(password);
  await submit.click();
  await expect(page.getByRole("status")).toContainText("Пароль изменён");
  expect(resets).toBe(1);
  expect(requests.every((url) => !url.includes(proof))).toBe(true);
});
