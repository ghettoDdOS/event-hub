import { expect, test } from "@playwright/test";

test.use({ timezoneId: "America/New_York" });

test("separates colleague participation from order ownership and localizes the next page", async ({
  page,
  context,
  request,
  baseURL,
}, { project }) => {
  const first = "6bb589ff-680e-4323-8d55-89d81b62e86a";
  const second = "7bb589ff-680e-4323-8d55-89d81b62e86a";
  const payerOrder = "8bb589ff-680e-4323-8d55-89d81b62e86a";
  const path = "/ru/workspace/registrations";
  const as = (role: string) => `eventhub_session=workspace-${role}-${project.name}`;
  const payer = await request.get(path, { headers: { Cookie: as("payer") } });
  expect(await payer.text()).toContain("У вас нет записей.");
  const orders = await request.get("/ru/workspace/orders", { headers: { Cookie: as("payer") } });
  expect(await orders.text()).toContain(`/ru/orders/${payerOrder}`);
  const colleagueOrders = await request.get("/ru/workspace/orders", {
    headers: { Cookie: as("colleague") },
  });
  expect(await colleagueOrders.text()).toContain("У вас нет оформленных заказов.");
  const outsider = await request.get(`${path}?cursor=registrations-next`, {
    headers: { Cookie: "eventhub_session=outsider" },
  });
  const outsiderHtml = await outsider.text();
  expect(outsiderHtml).not.toContain(first);
  expect(outsiderHtml).not.toContain(second);

  await context.addCookies([
    { name: "eventhub_session", value: `workspace-colleague-${project.name}`, url: baseURL! },
  ]);
  const response = await page.goto(path);
  expect(response?.headers()["cache-control"]).toContain("no-store");
  expect(await response?.text()).not.toContain(`/orders/${payerOrder}`);
  await expect(page.getByRole("heading", { name: "Мои записи" })).toBeVisible();
  await expect(page.getByText(`Запись ${first}`)).toBeVisible();
  await expect(page.getByText("Время площадки:", { exact: true })).toBeVisible();
  await expect(page.getByText("Ваше местное время:", { exact: true })).toBeVisible();
  await expect(page.locator("time")).toHaveCount(2);
  for (const time of await page.locator("time").all()) {
    await expect(time).toHaveAttribute("datetime", "2028-04-04T12:00:00Z");
  }
  await expect(page.locator("time").first()).toContainText("15:00");
  await expect(page.locator("time").last()).toContainText("08:00");
  await page.getByRole("link", { name: "Следующая страница" }).click();
  await page.getByRole("link", { name: "English" }).click();
  await expect(page).toHaveURL(/\/en\/workspace\/registrations\?cursor=registrations-next$/);
  await expect(page.getByText(`Registration ${second}`)).toBeVisible();
  await expect(page.getByText("Refund processing")).toBeVisible();
  await expect(page.getByText("Venue time:", { exact: true })).toHaveCount(0);
  await expect(page.getByText("Event starts:", { exact: true })).toBeVisible();
  await expect(page.locator("time")).toContainText("UTC");
  await expect(page.getByText(`Registration ${first}`)).toHaveCount(0);
});
