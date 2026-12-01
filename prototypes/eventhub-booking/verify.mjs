import assert from "node:assert/strict";
import { mkdir } from "node:fs/promises";

import { chromium } from "playwright";

const base = process.env.PREVIEW_URL ?? "http://127.0.0.1:4331/";
const shots = new URL("./shots/", import.meta.url);
await mkdir(shots, { recursive: true });
const browser = await chromium.launch({
  executablePath: process.env.CHROME_PATH ?? "/usr/bin/chromium",
  args: ["--no-sandbox"],
});
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const errors = [];
page.on("pageerror", (error) => errors.push(error.message));
page.on("console", (message) => {
  if (message.type() === "error") errors.push(message.text());
});
const open = async (query, title) => {
  await page.goto(`${base}?${query}`);
  await heading(title);
  await page.evaluate(() => document.fonts.ready);
};
const heading = (name) => page.getByRole("heading", { level: 1, name, exact: true }).waitFor();
const click = (name) => page.getByRole("button", { name, exact: true }).click();
const fill = (name, text) => page.getByLabel(name, { exact: true }).fill(text);
const shot = (name) =>
  page.screenshot({ path: new URL(`${name}.png`, shots).pathname, fullPage: true });
try {
  await open("screen=login", "Вход");
  await page.keyboard.press("Tab");
  assert.equal(await page.evaluate(() => document.activeElement.textContent), "К содержанию");
  await shot("login-ru-desktop");
  await click("Создать аккаунт");
  await heading("Регистрация");
  await shot("registration-ru-desktop");
  await fill("Имя", "Anna");
  await fill("Электронная почта", "anna@example.com");
  await fill("Пароль", "sample-password");
  await click("Зарегистрироваться");
  await heading("Проверьте почту");
  await click("Открыть демо-письмо");
  await heading("Подтвердите почту");
  await shot("confirm-ru-desktop");
  await click("Подтвердить адрес");
  await heading("Почта подтверждена");
  await click("Войти");
  await fill("Пароль", "sample-password");
  await click("Войти");
  await heading("LLM в продакшене");
  await click("Записаться самому");
  await heading("Запись на событие");
  assert.equal(await page.locator("input").count(), 0);
  await page.getByText("anna@example.com", { exact: true }).waitFor();
  await shot("self-ru-desktop");
  await click("Подтвердить запись");
  await heading("Заказ EH-0412");
  await page.getByText(/2\s?800/).waitFor();
  await open("screen=login&lang=en", "Sign in");
  await click("Forgot password?");
  await fill("Email address", "anna@example.com");
  await click("Send reset link");
  await heading("Check your inbox");
  await click("Open demo email");
  await heading("New password");
  await shot("reset-en-desktop");
  await fill("New password", "another-password");
  await click("Save password");
  await heading("Sign in");
  await open("screen=booking&sample=1&scenario=price", "Запись группы");
  await shot("booking-ru-desktop");
  await click("Создать заказ");
  await page.getByRole("alert").getByText("Цена изменилась").waitFor();
  assert.equal(await page.locator("#name-2").inputValue(), "Max Kim");
  await shot("price-ru-desktop");
  await page.getByRole("button", { name: /^Подтвердить/ }).click();
  await heading("Заказ EH-0412");
  await click("Проверить статус");
  await click("Перейти к оплате");
  await heading("Тестовая оплата");
  await click("Вернуться к заказу");
  await page.getByText("Ждём подтверждения оплаты", { exact: true }).waitFor();
  await shot("payment-waiting-ru-desktop");
  await click("Проверить статус");
  await page.getByText("Запись подтверждена", { exact: true }).waitFor();
  await shot("order-success-ru-desktop");
  await open("screen=booking&sample=1&layout=compact", "Запись группы");
  await shot("booking-compact-ru-desktop");
  await page.locator("#email-2").fill("anna@example.com");
  await click("Создать заказ");
  await page.getByRole("alert").getByText("Укажите другой адрес участника.").waitFor();
  assert.equal(await page.evaluate(() => document.activeElement.id), "email-2");
  await open("screen=booking&sample=1&scenario=network", "Запись группы");
  await click("Создать заказ");
  await page.getByRole("alert").getByText("Не получили ответ").waitFor();
  await click("Повторить запрос");
  await heading("Заказ EH-0412");
  for (const width of [390, 320]) {
    await page.setViewportSize({ width, height: 844 });
    await open(
      "screen=booking&sample=1&scenario=capacity&lang=en&layout=compact",
      "Book your group",
    );
    await click("Place order");
    await page.getByRole("alert").getByText("Not enough places for this group").waitFor();
    assert.equal(await page.locator("#name-2").inputValue(), "Max Kim");
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    if (width === 390) await shot("capacity-en-mobile");
    await click("Remove attendee 2");
    await click("Place order");
    await heading("Order EH-0412");
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await open("screen=self&lang=en", "Book your place");
  assert.equal(await page.locator("input").count(), 0);
  await shot("self-en-mobile");
  await open("screen=login&lang=en&scenario=auth", "Sign in");
  await fill("Email address", "anna@example.com");
  await fill("Password", "another-password");
  await click("Sign in");
  await page.getByRole("alert").getByText("Could not sign in").waitFor();
  await shot("login-error-en-mobile");
  await open("screen=order&scenario=free&lang=en", "Order EH-0412");
  assert.equal(await page.getByRole("button", { name: "Go to payment" }).count(), 0);
  await shot("order-free-en-mobile");
  await open("screen=order&scenario=private&lang=en", "Order");
  await page.getByText("Order unavailable", { exact: true }).waitFor();
  assert.equal(await page.getByRole("complementary").count(), 0);
  await open("screen=order&scenario=expired&lang=en", "Order EH-0412");
  await page.getByText("Reservation expired", { exact: true }).waitFor();
  assert.deepEqual(errors, []);
  console.log(
    "Chromium: registration, recovery, sign-in error, price, capacity, payment, free order, keyboard and 320/390px checked.",
  );
} finally {
  await browser.close();
}
