import assert from "node:assert/strict";

import { chromium } from "playwright";
import { expect } from "playwright/test";

import { activate, enter } from "./keyboard.mts";

const { HTTPS_PORT: port, ACCEPTANCE_ACCOUNT_PASSWORD: password } = process.env;
assert.ok(port && password && ["request", "confirm"].includes(process.argv[2] ?? ""));
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const eventId = "00000000-0000-4000-8000-000000000005";
const labels = {
  ru: {
    self: "Записаться самому",
    register: "Создать аккаунт",
    name: "Имя",
    email: "Электронная почта",
    password: "Пароль",
    sent: "Проверьте почту",
    newPassword: "Новый пароль",
    confirm: "Подтвердить почту",
    confirmed: "Почта подтверждена",
    signIn: "Войти",
    book: "Подтвердить запись",
    registered: "Запись подтверждена",
    invalid: "уже использована",
  },
  en: {
    self: "Book for myself",
    register: "Create an account",
    name: "Name",
    email: "Email address",
    password: "Password",
    sent: "Check your inbox",
    newPassword: "New password",
    confirm: "Confirm your email",
    confirmed: "Email confirmed",
    signIn: "Sign in",
    book: "Confirm registration",
    registered: "Registration confirmed",
    invalid: "already used",
  },
};
const browser = await chromium.launch({ args: ["--no-proxy-server"] });
let step = "initialization";
try {
  for (const locale of ["ru", "en"] as const) {
    step = `${locale}: context`;
    const t = labels[locale];
    const email = `https-register-${locale}@example.test`;
    const state = `/artifacts/registration-${locale}.json`;
    const context = await browser.newContext({
      ignoreHTTPSErrors: true,
      viewport: { width: locale === "ru" ? 390 : 1280, height: 844 },
      ...(process.argv[2] === "confirm" ? { storageState: state } : {}),
    });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));
    if (process.argv[2] === "request") {
      step = `${locale}: registration request`;
      await page.goto(`${web}/${locale}/events/${eventId}`);
      await activate(page, page.getByRole("link", { name: t.self, exact: true }));
      await activate(page, page.getByRole("link", { name: t.register, exact: true }));
      await activate(page, page.getByRole("button", { name: t.register, exact: true }));
      const name = page.getByLabel(t.name, { exact: true });
      await expect(name).toBeFocused();
      await expect(name).toHaveAttribute("aria-invalid", "true");
      const description = await name.getAttribute("aria-describedby");
      assert.ok(description);
      await expect(page.locator(`[id="${description}"]`)).toHaveRole("alert");
      await enter(page, name, `SMTP ${locale}`);
      await enter(page, page.getByLabel(t.email, { exact: true }), email);
      await enter(page, page.getByLabel(t.password, { exact: true }), password);
      await activate(page, page.getByRole("button", { name: t.register, exact: true }));
      await page.getByRole("status").filter({ hasText: t.sent }).waitFor();
      const remaining = await page.evaluate(
        async (url) =>
          (await (await fetch(url, { credentials: "include" })).json()).remainingPlaces,
        `${api}/api/events/${eventId}/availability`,
      );
      assert.equal(remaining, 3, "registration does not reserve a place");
      await context.storageState({ path: state });
      console.log(`Registration UI: ${locale} request accepted, no place reserved.`);
    } else {
      step = `${locale}: SMTP proof`;
      const listing = await fetch("http://mailpit:8025/api/v1/messages");
      assert.ok(listing.ok);
      const { messages } = await listing.json();
      const matches = messages.filter((message: { To: { Address: string }[] }) =>
        message.To.some((recipient) => recipient.Address === email),
      );
      console.log(`Registration SMTP: ${locale}, ${matches.length} matching messages.`);
      assert.equal(matches.length, 1, "one SMTP proof per registration");
      const mail = await fetch(`http://mailpit:8025/api/v1/message/${matches[0].ID}`);
      assert.ok(mail.ok);
      const { Text: text, Subject: subject } = await mail.json();
      assert.equal(
        subject,
        locale === "ru"
          ? "Подтвердите адрес электронной почты EventHub"
          : "Confirm your EventHub email address",
      );
      const match = String(text).match(/https:\/\/[^\s<>"]+\/verify-email#proof=[A-Za-z0-9_-]{43}/);
      assert.ok(match, "the SMTP message contains a proof fragment");
      const link = new URL(match[0]);
      assert.equal(link.origin, web);
      assert.equal(link.pathname, `/${locale}/verify-email`);
      const proof = new URLSearchParams(link.hash.slice(1)).get("proof")!;
      const urls: string[] = [];
      let uses = 0;
      page.on("request", (request) => {
        urls.push(request.url());
        if (
          request.method() === "POST" &&
          request.url() === `${api}/api/identity/email-verifications`
        )
          uses++;
      });
      await page.goto(link.href);
      await enter(page, page.getByLabel(t.newPassword, { exact: true }), password);
      assert.ok(new URL(page.url()).hash === "", "proof fragment was removed");
      assert.equal(uses, 0, "opening a real mail link does not consume it");
      await activate(page, page.getByRole("button", { name: t.confirm, exact: true }));
      await page.getByRole("status").filter({ hasText: t.confirmed }).waitFor();
      const signIn = page.getByRole("link", { name: t.signIn, exact: true });
      assert.equal(
        new URL((await signIn.getAttribute("href"))!, web).searchParams.get("next"),
        `/${locale}/events/${eventId}/book/self`,
      );
      await activate(page, signIn);
      step = `${locale}: confirmed login`;
      await enter(page, page.getByLabel(t.email, { exact: true }), email);
      await enter(page, page.getByLabel(t.password, { exact: true }), password);
      await activate(page, page.getByRole("button", { name: t.signIn, exact: true }));
      await page.waitForURL(`${web}/${locale}/events/${eventId}/book/self`);
      await page.getByText(email, { exact: true }).waitFor();
      step = `${locale}: free self booking`;
      assert.equal(await page.getByRole("textbox").count(), 0);
      await activate(page, page.getByRole("button", { name: t.book, exact: true }));
      await page.waitForURL(`${web}/${locale}/orders/*`);
      await page.getByRole("status").filter({ hasText: t.registered }).waitFor();
      const orderId = new URL(page.url()).pathname.split("/").at(-1);
      const order = await page.evaluate(async (url) => {
        const response = await fetch(url, { credentials: "include" });
        if (!response.ok) throw new Error("Cannot read the free order");
        return response.json();
      }, `${api}/api/orders/${orderId}`);
      assert.equal(order.state.status, "confirmed");
      assert.equal(order.price.totalMinor, 0);
      assert.equal(order.participants.length, 1);
      assert.equal(order.participants[0].email, email);
      assert.equal(await page.getByRole("link", { name: /^(Pay|Оплатить)/ }).count(), 0);
      await page.reload();
      await page.getByRole("status").filter({ hasText: t.registered }).waitFor();
      await page.goto(link.href);
      step = `${locale}: reused proof`;
      await enter(page, page.getByLabel(t.newPassword, { exact: true }), password);
      await activate(page, page.getByRole("button", { name: t.confirm, exact: true }));
      await page.getByRole("main").getByRole("alert").filter({ hasText: t.invalid }).waitFor();
      assert.equal(uses, 2);
      assert.ok(
        urls.every((url) => !url.includes(proof)),
        "proof is absent from every HTTP URL",
      );
      console.log(
        `Registration UI: ${locale} SMTP proof, reuse rejection, login and free confirmation passed.`,
      );

      if (locale === "en") {
        step = `${locale}: capacity refusal`;
        await page.goto(`${web}/en/events/${eventId}/book/group`);
        await enter(page, page.getByLabel("Name 1", { exact: true }), "Capacity one");
        await enter(
          page,
          page.getByLabel("Email address 1", { exact: true }),
          "https-capacity-one@example.test",
        );
        await activate(page, page.getByRole("button", { name: "Add participant", exact: true }));
        await enter(page, page.getByLabel("Name 2", { exact: true }), "Capacity two");
        await enter(
          page,
          page.getByLabel("Email address 2", { exact: true }),
          "https-capacity-two@example.test",
        );
        const rejected = page.waitForResponse(
          (response) =>
            response.url() === `${api}/api/orders` && response.request().method() === "POST",
        );
        await activate(
          page,
          page.getByRole("button", { name: "Confirm registration", exact: true }),
        );
        const response = await rejected;
        assert.equal(response.status(), 409);
        assert.equal((await response.json()).code, "INSUFFICIENT_CAPACITY");
        await page.getByRole("alert").filter({ hasText: "No one has been registered" }).waitFor();
        assert.equal(
          await page.getByLabel("Email address 1", { exact: true }).inputValue(),
          "https-capacity-one@example.test",
        );
        const remaining = await page.evaluate(
          async (url) =>
            (await (await fetch(url, { credentials: "include" })).json()).remainingPlaces,
          `${api}/api/events/${eventId}/availability`,
        );
        assert.equal(remaining, 1, "rejected group reserves no places");
        console.log("Registration UI: real capacity refusal preserves input and the last place.");
      }
    }
    assert.deepEqual(errors, [], "no uncaught browser errors");
    await context.storageState({ path: state });
    await context.close();
  }
} catch (error) {
  // Playwright diagnostics may contain mail fragments or passwords.
  const location =
    error instanceof Error
      ? (error.stack?.match(/browser-registration\.mts:\d+:\d+/)?.[0] ?? "unknown")
      : "unknown";
  console.error(
    `HTTPS registration failed at ${step} (${error instanceof Error ? error.name : "unknown"}; ${location}).`,
  );
  process.exitCode = 1;
} finally {
  await browser.close();
}
