import assert from "node:assert/strict";
import { createServer } from "node:http";
import { setTimeout as sleep } from "node:timers/promises";

import { chromium, devices, type Page } from "playwright";

const port = process.env.HTTPS_PORT;
const password = process.env.ACCEPTANCE_ACCOUNT_PASSWORD;
const expiredOrder = process.env.ACCEPTANCE_EXPIRED_ORDER;
assert.ok(port && password && expiredOrder);
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const event = "00000000-0000-4000-8000-000000000003";
const freeEvent = "00000000-0000-4000-8000-000000000005";
const smallEvent = "00000000-0000-4000-8000-000000000007";
const gateway = `https://payments.example.test:${port}`;
const mailpit = "http://mailpit:8025";

const locales = {
  en: {
    name: "Full name",
    email: "Email",
    password: "Password",
    nextPassword: "New password",
    register: "Create an account",
    resend: "Resend confirmation email",
    recover: "Send password reset link",
    verify: "Confirm email",
    reset: "Reset password",
    signIn: "Sign in",
    book: "Book places",
    add: "Add participant",
    sent: /receive an email/,
    verified: /Email confirmed/,
    changed: /Password changed/,
    invalid: /invalid or has expired/,
    confirmed: "Your booking is confirmed.",
    expired: "The reservation has expired.",
    pay: "Pay for booking",
    waiting: "Waiting for payment confirmation.",
    capacity: /No places were booked/,
  },
  ru: {
    name: "Имя и фамилия",
    email: "Электронная почта",
    password: "Пароль",
    nextPassword: "Новый пароль",
    register: "Создать аккаунт",
    resend: "Отправить письмо подтверждения повторно",
    recover: "Отправить ссылку для сброса пароля",
    verify: "Подтвердить почту",
    reset: "Сменить пароль",
    signIn: "Войти",
    book: "Записаться",
    add: "Добавить участника",
    sent: /мы отправим письмо/,
    verified: /Почта подтверждена/,
    changed: /Пароль изменён/,
    invalid: /Ссылка недействительна/,
    confirmed: "Запись подтверждена.",
    expired: "Срок брони истёк.",
    pay: "Оплатить заказ",
    waiting: "Ждём подтверждения оплаты.",
    capacity: /Ни одно место не забронировано/,
  },
} as const;
type Locale = keyof typeof locales;
type Mail = { ID: string; To: { Address: string }[] };

async function eventually<T>(read: () => Promise<T | undefined>): Promise<T> {
  for (let i = 0; i < 80; i++) {
    const result = await read();
    if (result !== undefined) return result;
    await sleep(250);
  }
  throw new Error("Timed out waiting for isolated worker");
}

async function mailLink(locale: Locale, email: string, route: string, after?: string) {
  const result = await eventually(async () => {
    const { messages } = (await (await fetch(`${mailpit}/api/v1/messages`)).json()) as {
      messages: Mail[];
    };
    for (const mail of messages) {
      if (mail.ID === after || !mail.To.some(({ Address }) => Address === email)) continue;
      const { Text } = (await (await fetch(`${mailpit}/api/v1/message/${mail.ID}`)).json()) as {
        Text: string;
      };
      const url = Text.match(/https:\/\/\S+?#proof=[A-Za-z0-9_-]{43}/)?.[0];
      if (url?.startsWith(`${web}/${locale}/${route}#proof=`)) return { url, id: mail.ID };
    }
  });
  return result;
}

async function login(page: Page, locale: Locale, email: string, secret: string) {
  const t = locales[locale];
  await page.getByLabel(t.email, { exact: true }).fill(email);
  await page.getByLabel(t.password, { exact: true }).fill(secret);
  await page.getByRole("button", { name: t.signIn, exact: true }).click();
}

async function submitMail(
  page: Page,
  locale: Locale,
  email: string,
  path: string,
  command: string,
) {
  const t = locales[locale];
  await page.goto(`${web}/${locale}/${path}`);
  await page.getByLabel(t.email, { exact: true }).fill(email);
  if (path === "register") {
    await page.getByLabel(t.name).fill("HTTPS acceptance");
    await page.getByLabel(t.nextPassword).fill(password!);
  }
  await page.getByRole("button", { name: command, exact: true }).click();
  await page.getByRole("status").filter({ hasText: t.sent }).waitFor();
}

async function proof(
  page: Page,
  locale: Locale,
  url: string,
  kind: "verify" | "reset",
  secret: string,
) {
  const t = locales[locale];
  const fragment = new URL(url).hash.slice(7);
  const endpoint = kind === "verify" ? "/email-verifications" : "/password-resets";
  let submissions = 0;
  let leaked = false;
  const inspect = (request: import("playwright").Request) => {
    if (request.url().split("#")[0].includes(fragment)) leaked = true;
    if (request.method() === "POST" && request.url().endsWith(endpoint)) submissions++;
  };
  page.on("request", inspect);
  try {
    for (const used of [false, true]) {
      await page.goto(`${web}/${locale}`);
      await page.goto(url);
      await page.waitForURL(url.split("#")[0]);
      assert.equal(submissions, used ? 1 : 0);
      await page.getByLabel(t.nextPassword).fill(secret);
      await page.getByRole("button", { name: t[kind], exact: true }).click();
      await (
        used
          ? page.getByRole("main").getByRole("alert").filter({ hasText: t.invalid })
          : page.getByRole("status").filter({ hasText: kind === "verify" ? t.verified : t.changed })
      ).waitFor();
    }
    assert.equal(submissions, 2);
    assert.ok(!leaked, "the mail proof was sent in an HTTP URL");
  } finally {
    page.off("request", inspect);
  }
}

const queued: { body: Buffer; headers: Record<string, string> }[] = [];
const receiver = createServer(async (req, res) => {
  if (req.method !== "POST" || req.url !== "/webhooks/gateway") return res.writeHead(404).end();
  const headers: Record<string, string> = {};
  for (const name of ["content-type", "x-gateway-event-id", "x-gateway-signature"]) {
    const value = req.headers[name];
    if (typeof value !== "string") return res.writeHead(400).end();
    headers[name] = value;
  }
  const chunks: Buffer[] = [];
  for await (const chunk of req) chunks.push(chunk as Buffer);
  queued.push({ body: Buffer.concat(chunks), headers });
  res.writeHead(202).end();
});
await new Promise<void>((resolve) => receiver.listen(8090, "0.0.0.0", resolve));
const browser = await chromium.launch({ args: ["--no-proxy-server"] });
let step = "startup";
try {
  for (const locale of ["en", "ru"] as const) {
    const t = locales[locale];
    const email = `https-journey-${locale}@example.test`;
    const context = await browser.newContext({
      ...(locale === "ru" ? devices["iPhone 13"] : {}),
      ignoreHTTPSErrors: true,
    });
    const page = await context.newPage();
    const second = await browser.newContext({ ignoreHTTPSErrors: true });
    const other = await second.newPage();
    try {
      step = `${locale}: guest and registration`;
      const detail = `${web}/${locale}/events/${freeEvent}`;
      await page.goto(detail);
      await page.getByRole("link", { name: t.book, exact: true }).click();
      await page.waitForURL(`**/${locale}/login?**`);
      await page.waitForFunction(
        (expected) =>
          JSON.parse(localStorage.getItem("eventhub.booking.return") ?? "null")?.path === expected,
        new URL(detail).pathname,
      );
      await submitMail(page, locale, email, "register", t.register);
      step = `${locale}: first verification mail`;
      const firstMail = await mailLink(locale, email, "verify-email");
      step = `${locale}: resend verification mail`;
      await submitMail(page, locale, email, "resend-verification", t.resend);
      const verification = await mailLink(locale, email, "verify-email", firstMail.id);
      step = `${locale}: verify and sign in without return context`;
      await proof(other, locale, verification.url, "verify", password);
      await other.getByRole("link", { name: t.signIn, exact: true }).click();
      await login(other, locale, email, password);
      await other.waitForURL(`${web}/${locale}`);
      step = `${locale}: recovery mail`;
      await submitMail(page, locale, email, "forgot-password", t.recover);
      const reset = await mailLink(locale, email, "reset-password");
      step = `${locale}: reset and resume booking`;
      const nextPassword = `${password}-changed`;
      await proof(page, locale, reset.url, "reset", nextPassword);
      await page.getByRole("link", { name: t.signIn, exact: true }).click();
      await login(page, locale, email, nextPassword);
      await page.waitForURL(detail);
      console.log(
        `${locale}: PASS registration, verification/resend and reset via Mailpit over HTTPS`,
      );

      step = `${locale}: free booking`;
      await page.getByRole("link", { name: t.book, exact: true }).click();
      await page.getByLabel(t.name, { exact: true }).fill("HTTPS colleague");
      await page.getByLabel(t.email, { exact: true }).fill(`free-${locale}@example.test`);
      const accepted = page.waitForResponse(
        (response) =>
          response.url() === `${api}/api/orders` && response.request().method() === "POST",
      );
      await page.getByRole("button", { name: t.book, exact: true }).click();
      const original = await accepted;
      assert.equal(original.status(), 201);
      const orderPath = `${web}/${locale}/orders/`;
      await page.waitForURL(`${orderPath}*`);
      const orderId = new URL(page.url()).pathname.split("/").at(-1);
      assert.match(orderId ?? "", /^[0-9a-f-]{36}$/);
      await page.getByText(t.confirmed, { exact: true }).waitFor();
      assert.equal(await page.getByRole("link", { name: t.pay, exact: true }).count(), 0);
      step = `${locale}: replay of accepted order`;
      const request = original.request();
      const repeated = await page.evaluate(
        async ({ url, body, key, csrf }) => {
          const response = await fetch(url, {
            method: "POST",
            credentials: "include",
            headers: {
              "Content-Type": "application/json",
              "Idempotency-Key": key,
              "X-CSRF-Token": csrf,
            },
            body,
          });
          return { status: response.status, orderId: (await response.json()).orderId };
        },
        {
          url: request.url(),
          body: request.postData(),
          key: request.headers()["idempotency-key"],
          csrf: request.headers()["x-csrf-token"],
        },
      );
      assert.deepEqual(repeated, { status: 201, orderId });
      step = `${locale}: owner sign-in and return`;
      await loginAfterExpiry(page, locale, orderPath + orderId, email, nextPassword);
      step = `${locale}: order isolation and expired hold`;
      await other.context().clearCookies();
      await other.goto(`${web}/${locale}/login`);
      await login(other, locale, "https-booking@example.test", password);
      await other.waitForURL(`${web}/${locale}`);
      const foreign = await other.goto(orderPath + orderId);
      assert.equal(foreign?.status(), 404);
      assert.ok(!(await foreign.text()).includes("HTTPS colleague"));
      await other.goto(orderPath + expiredOrder);
      await other.getByText(t.expired, { exact: true }).waitFor();
      console.log(
        `${locale}: PASS free booking, repeat command, private ownership and expired order`,
      );

      step = `${locale}: paid booking, return before callback and settlement`;
      await page.goto(`${web}/${locale}/events/${event}`);
      await page.getByRole("link", { name: t.book, exact: true }).click();
      await page.getByLabel(t.name, { exact: true }).fill("HTTPS paid colleague");
      await page.getByLabel(t.email, { exact: true }).fill(`paid-${locale}@example.test`);
      await page.getByRole("button", { name: t.book, exact: true }).click();
      await page.waitForURL(`${orderPath}*`);
      const order = page.url();
      await page.getByRole("link", { name: t.pay, exact: true }).click({ timeout: 25000 });
      await page.waitForURL(`${gateway}/pay/*`);
      await page.getByRole("button", { name: "Оплатить", exact: true }).click();
      await page.waitForURL(order);
      await page.getByText(t.waiting, { exact: true }).waitFor();
      assert.equal(await page.getByText(t.confirmed, { exact: true }).count(), 0);
      const delivery = await eventually(async () => queued.shift());
      const callback = await fetch("http://api-http:8080/webhooks/gateway", {
        method: "POST",
        body: new Uint8Array(delivery.body),
        headers: delivery.headers,
      });
      assert.ok(callback.ok, "the real webhook was rejected");
      await page.getByText(t.confirmed, { exact: true }).waitFor({ timeout: 25000 });
      console.log(`${locale}: PASS real gateway return and server settlement after signed webhook`);

      step = `${locale}: whole group refused without consuming capacity`;
      const small = `${web}/${locale}/events/${smallEvent}`;
      await page.goto(small + "/booking");
      const availablePlaces = () =>
        page.evaluate(async (url) => {
          const response = await fetch(url);
          if (!response.ok) throw new Error("Availability request failed");
          return (await response.json()).remainingPlaces as number;
        }, `${api}/api/events/${smallEvent}/availability`);
      assert.equal(await availablePlaces(), 2);
      await page.getByRole("button", { name: t.add }).click();
      await page.getByRole("button", { name: t.add }).click();
      for (let index = 0; index < 3; index++) {
        await page.getByLabel(t.name, { exact: true }).nth(index).fill("HTTPS capacity colleague");
        await page
          .getByLabel(t.email, { exact: true })
          .nth(index)
          .fill(`capacity-${locale}-${index}@example.test`);
      }
      const conflict = page.waitForResponse(
        (response) =>
          response.url() === `${api}/api/orders` && response.request().method() === "POST",
      );
      await page.getByRole("button", { name: t.book, exact: true }).click();
      const rejected = await conflict;
      assert.equal(rejected.status(), 409);
      assert.equal((await rejected.json()).code, "INSUFFICIENT_CAPACITY");
      await page.getByRole("form").getByRole("alert").filter({ hasText: t.capacity }).waitFor();
      assert.equal(page.url(), small + "/booking");
      assert.equal(await availablePlaces(), 2);
      console.log(`${locale}: PASS capacity rejection`);
    } finally {
      await context.close();
      await second.close();
    }
  }
} catch (error) {
  // Browser errors can contain the mail URL or credential values.
  console.error(
    `HTTPS booking failed (${step}; ${error instanceof Error ? error.name : "UnknownError"}).`,
  );
  process.exitCode = 1;
} finally {
  await browser.close();
  receiver.close();
}

async function loginAfterExpiry(
  page: Page,
  locale: Locale,
  order: string,
  email: string,
  secret: string,
) {
  await page.context().clearCookies({ name: "eventhub_session" });
  await page.goto(order);
  await page.waitForURL(`**/${locale}/login?**`);
  assert.equal(new URL(page.url()).searchParams.get("returnTo"), new URL(order).pathname);
  await login(page, locale, email, secret);
  await page.waitForURL(order);
}
