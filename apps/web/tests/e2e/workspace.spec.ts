import { expect, test } from "@playwright/test";

const fixtureOrigin = `http://127.0.0.1:${process.env.WEB_E2E_API_PORT ?? 3227}`;
const participants = "/en/workspace/events/8bb589ff-680e-4323-8d55-89d81b62e86a/participants";

test("lists private working events, switches locale and opens their participants", async ({
  page,
  context,
  baseURL,
}, { project }) => {
  await context.addCookies([
    { name: "eventhub_session", value: `workspace-events-${project.name}`, url: baseURL! },
  ]);
  const initial = await page.goto("/ru/workspace/events");
  expect(initial?.headers()["cache-control"]).toContain("no-store");
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute("content", "noindex, nofollow");
  await expect(page.getByText("Рабочая конференция", { exact: true })).toBeVisible();
  await page.getByRole("link", { name: "English" }).click();
  await expect(page.getByText("Workspace conference", { exact: true })).toBeVisible();
  await page.getByRole("link", { name: "Next page" }).click();
  await expect(page.getByText("Workspace second event")).toBeVisible();
  await page.getByRole("link", { name: "First page" }).click();
  await page.getByRole("link", { name: "Workspace conference" }).click();
  await expect(page).toHaveURL(participants);
});

for (const outcome of [403, 503]) {
  test(`filters and paginates participants, then removes protected data on ${outcome}`, async ({
    page,
    context,
    baseURL,
    request,
  }, { project }) => {
    const session = `workspace-participants-${project.name}-${outcome}`;
    await context.addCookies([{ name: "eventhub_session", value: session, url: baseURL! }]);
    await page.goto(participants);
    await expect(page.getByRole("group", { name: "Participant CSV", exact: true })).toBeVisible();
    await expect(page.getByText("Capacity exceeded", { exact: true })).toBeVisible();
    const table = page.getByRole("table", { name: "Participants" });
    for (const name of ["Name", "Email", "Status"]) {
      await expect(table.getByRole("columnheader", { name, exact: true })).toBeVisible();
    }
    await expect(
      table.getByRole("rowheader", { name: "Expired private participant" }),
    ).toBeVisible();
    await page.getByRole("link", { name: "Confirmed" }).click();
    await expect(page.getByRole("rowheader", { name: "First private participant" })).toBeVisible();
    await page.getByRole("link", { name: "Next page" }).click();
    await expect(page).toHaveURL(/status=confirmed.*cursor=participants-next/);
    await expect(page.getByRole("rowheader", { name: "Second private participant" })).toBeVisible();
    const denied = await request.post(`${fixtureOrigin}/_fixture/workspace-deny`, {
      params: { session, status: outcome },
    });
    expect(denied.ok()).toBe(true);
    const deniedNavigation = page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === participants &&
        response.request().headers()["rsc"] === "1",
    );
    await page.getByRole("link", { name: "First page" }).click();
    const message = outcome === 403 ? "Access denied." : "Temporarily unavailable.";
    await expect(page.getByRole("alert").filter({ hasText: message })).toBeVisible();
    await expect(page.getByRole("table")).toHaveCount(0);
    await expect(page.getByText("Capacity exceeded", { exact: true })).toHaveCount(0);
    await expect(page.getByRole("group", { name: "Participant CSV", exact: true })).toHaveCount(0);
    expect(await page.getByRole("main").textContent()).not.toMatch(
      /private participant|internal workspace detail|@example\.test/,
    );
    const rsc = await deniedNavigation;
    const rscBody = await rsc.text();
    expect(rscBody).not.toMatch(/private participant|internal workspace detail|@example\.test/);
    expect(rscBody).not.toContain("0123456789abcdef0123456789abcdef");
    const fresh = await request.get(participants, {
      headers: { Cookie: `eventhub_session=${session}` },
    });
    expect(fresh.headers()["cache-control"]).toContain("no-store");
    const html = await fresh.text();
    expect(html).toContain(outcome === 403 ? "Access denied." : "Temporarily unavailable.");
    expect(html).toContain('content="noindex, nofollow"');
    expect(html).not.toMatch(/private participant|internal workspace detail|@example\.test/);
    expect(html).not.toContain("0123456789abcdef0123456789abcdef");
  });
}

test("a direct request by another session contains no participant data", async ({ request }) => {
  const response = await request.get(participants, {
    headers: { Cookie: "eventhub_session=outsider" },
  });
  expect(response.headers()["cache-control"]).toContain("no-store");
  const html = await response.text();
  expect(html).toContain("Access denied.");
  expect(html).not.toMatch(/private participant|internal workspace detail|@example\.test/);
});
