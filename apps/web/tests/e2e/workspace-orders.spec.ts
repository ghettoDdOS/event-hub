import { expect, test } from "@playwright/test";

test("paginates privately owned orders and links to the Booking order page", async ({
  page,
  context,
  baseURL,
  request,
}, { project }) => {
  const first = "8bb589ff-680e-4323-8d55-89d81b62e86a";
  const second = "7bb589ff-680e-4323-8d55-89d81b62e86a";
  const denied = await request.get("/en/workspace/orders", {
    headers: { Cookie: "eventhub_session=outsider" },
  });
  expect(await denied.text()).not.toContain(first);
  expect(denied.headers()["cache-control"]).toContain("no-store");
  await context.addCookies([
    {
      name: "eventhub_session",
      value: `workspace-payer-${project.name}`,
      url: baseURL!,
    },
  ]);
  await page.goto("/ru/workspace/orders");
  await expect(page.getByRole("heading", { name: "Оформленные заказы" })).toBeVisible();
  await expect(page.getByRole("link", { name: `Заказ ${first}` })).toHaveAttribute(
    "href",
    `/ru/orders/${first}`,
  );
  await page.getByRole("link", { name: "Следующая страница" }).click();
  await expect(page.getByText("Возврат обрабатывается")).toBeVisible();
  await page.getByRole("link", { name: "English" }).click();
  await expect(page).toHaveURL(/\/en\/workspace\/orders\?cursor=personal-orders-next$/);
  await expect(page.getByRole("link", { name: `Order ${second}` })).toHaveAttribute(
    "href",
    `/en/orders/${second}`,
  );
  await expect(page.getByRole("link", { name: `Order ${first}` })).toHaveCount(0);
});
