import { expect, test, type Page } from "@playwright/test";

const event = "/en/events/75b71339-59e8-4e75-b86b-50c559d532fe";
const principal = {
  accountId: "32eb36dc-8d15-4858-a23a-c2ce2ca5a320",
  name: "Fixture Participant",
  emailVerified: true,
  roles: ["participant"],
  employee: false,
};

async function mockIdentity(page: Page, origin: string) {
  const headers = {
    "Access-Control-Allow-Origin": origin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Expose-Headers": "X-Request-ID",
    "Cache-Control": "no-store",
    "X-Request-ID": "fixture-account",
  };
  await page.route("**/api/csrf", (route) =>
    route.fulfill({ headers, json: { token: "fixture-csrf" } }),
  );
  await page.route("**/api/identity/session", async (route) => {
    const request = route.request();
    expect(request.headers()["x-csrf-token"]).toBe("fixture-csrf");
    if (request.method() === "POST") {
      expect(request.postDataJSON()).toEqual({
        email: "participant@example.test",
        password: "example password",
      });
      await page
        .context()
        .addCookies([
          { name: "eventhub_session", value: "fixture-identity", url: origin, httpOnly: true },
        ]);
      await route.fulfill({ headers, json: { account: principal, csrf: { token: "rotated" } } });
    } else {
      expect(request.method()).toBe("DELETE");
      await page.context().clearCookies({ name: "eventhub_session" });
      await route.fulfill({ headers, status: 204 });
    }
  });
}

async function signIn(page: Page) {
  await page.getByLabel("Email").fill("participant@example.test");
  await page.getByLabel("Password", { exact: true }).fill("example password");
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
}

test("preserves the valid return path when the existing session has expired", async ({
  page,
  baseURL,
}, testInfo) => {
  await page
    .context()
    .addCookies([{ name: "eventhub_session", value: "expired", url: baseURL!, httpOnly: true }]);
  await mockIdentity(page, baseURL!);
  await page.goto(`/en/login?${new URLSearchParams({ returnTo: event })}`);
  await expect(page.getByRole("button", { name: "Sign in", exact: true })).toBeEnabled();
  await expect(page.getByLabel("Email")).toHaveAttribute("autocomplete", "username");
  await expect(page.getByLabel("Password", { exact: true })).toHaveAttribute(
    "autocomplete",
    "current-password",
  );
  await page.screenshot({ path: testInfo.outputPath("sign-in.png") });
  await signIn(page);
  await expect(page).toHaveURL(event);
  await expect(page.getByRole("heading", { name: "Engineering workshop" })).toBeVisible();
});

test("continues from another tab and consumes the stored return path", async ({
  page,
  context,
  baseURL,
}) => {
  await page.goto(`/en/login?${new URLSearchParams({ returnTo: event })}`);
  await expect(page.getByRole("button", { name: "Sign in", exact: true })).toBeEnabled();
  const second = await context.newPage();
  await mockIdentity(second, baseURL!);
  await second.goto("/en/login");
  await signIn(second);
  await expect(second).toHaveURL(event);
  await context.clearCookies({ name: "eventhub_session" });
  await second.goto("/en/login");
  await signIn(second);
  await expect(second).toHaveURL("/en");
});

for (const query of [
  new URLSearchParams({ returnTo: "https://outside.test" }),
  new URLSearchParams([
    ["returnTo", event],
    ["returnTo", event],
  ]),
]) {
  test(`falls back to the catalog for an invalid return (${query.size})`, async ({
    page,
    baseURL,
  }) => {
    await mockIdentity(page, baseURL!);
    await page.goto(`/en/login?${query}`);
    await signIn(page);
    await expect(page).toHaveURL("/en");
  });
}

test("logout replaces the private view and revisiting it does not disclose account data", async ({
  page,
  baseURL,
}) => {
  await mockIdentity(page, baseURL!);
  await page.goto("/en/login");
  await signIn(page);
  await expect(page).toHaveURL("/en");
  await page.getByRole("link", { name: "Account" }).click();
  await expect(page.getByText(principal.name)).toBeVisible();
  await page.getByRole("button", { name: "Sign out" }).click();
  await expect(page).toHaveURL("/en");
  await expect(page.getByText(principal.name)).toHaveCount(0);
  await page.goto("/en/login");
  await expect(page.getByRole("heading", { name: "Sign in" })).toBeVisible();
  await expect(page.getByText(principal.name)).toHaveCount(0);
});
