import assert from "node:assert/strict";
import { readdir, readFile, writeFile } from "node:fs/promises";

import { chromium } from "playwright";
import { expect } from "playwright/test";

import { activate } from "./keyboard.mts";

const port = process.env.HTTPS_PORT;
const phase = process.argv[2];
assert.ok(port && ["request", "return", "confirm"].includes(phase ?? ""));
const web = `https://eventhub.example.test:${port}`;
const api = `https://api.eventhub.example.test:${port}`;
const gateway = `https://payments.example.test:${port}`;
const eventId = "00000000-0000-4000-8000-000000000003";
const browser = await chromium.launch({ args: ["--no-proxy-server"] });
let step = "initialization";
try {
  for (const locale of ["ru", "en"] as const) {
    step = `${locale}: context`;
    const ru = locale === "ru";
    const context = await browser.newContext({
      ignoreHTTPSErrors: true,
      viewport: { width: ru ? 390 : 1280, height: 844 },
      storageState: `/artifacts/registration-${locale}.json`,
    });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.name));
    const artifact = `/artifacts/payment-${locale}.json`;
    if (phase === "request") {
      step = `${locale}: paid self request and replay`;
      await page.goto(`${web}/${locale}/events/${eventId}/book/self`);
      await page.getByText(`https-register-${locale}@example.test`, { exact: true }).waitFor();
      assert.equal(await page.getByRole("textbox").count(), 0);
      const command = page.waitForRequest(
        (request) => request.url() === `${api}/api/orders` && request.method() === "POST",
      );
      await activate(
        page,
        page.getByRole("button", { name: ru ? "Создать заказ" : "Place order", exact: true }),
      );
      const request = await command;
      await page.waitForURL(`${web}/${locale}/orders/*`);
      const orderId = new URL(page.url()).pathname.split("/").at(-1)!;
      await page
        .getByRole("status")
        .filter({ hasText: ru ? "Места забронированы." : "Places reserved." })
        .waitFor();
      const key = await request.headerValue("Idempotency-Key");
      const token = await request.headerValue("X-CSRF-Token");
      const body = request.postData();
      assert.ok(key && token && body);
      const replay = await page.evaluate(
        async ({ url, key, token, body }) => {
          const response = await fetch(url, {
            method: "POST",
            credentials: "include",
            headers: {
              "Content-Type": "application/json",
              "Idempotency-Key": key,
              "X-CSRF-Token": token,
            },
            body,
          });
          return { status: response.status, order: await response.json() };
        },
        { url: `${api}/api/orders`, key, token, body },
      );
      assert.equal(replay.status, 201);
      assert.equal(replay.order.orderId, orderId, "same command returns the original order");
      assert.equal(replay.order.state.status, "held");
      await writeFile(artifact, JSON.stringify({ orderId }), { mode: 0o600 });
      console.log(`Payment UI: ${locale} paid self request and real idempotent replay passed.`);
    } else {
      const { orderId } = JSON.parse(await readFile(artifact, "utf8"));
      assert.match(orderId, /^[0-9a-f-]{36}$/);
      const orderUrl = `${web}/${locale}/orders/${orderId}`;
      await page.goto(orderUrl);
      if (phase === "return") {
        step = `${locale}: gateway checkout`;
        const pay = page.getByRole("link", { name: ru ? /^Оплатить / : /^Pay / });
        await pay.waitFor();
        const href = (await pay.getAttribute("href"))!;
        assert.equal(new URL(href).origin, gateway);
        const providerId = new URL(href).pathname.split("/").at(-1)!;
        const checkout = page.waitForRequest(
          (request) => request.isNavigationRequest() && request.url() === href,
        );
        await activate(page, pay);
        const navigation = await checkout;
        assert.ok(!(await navigation.headerValue("cookie"))?.includes("eventhub_session"));
        await page.getByRole("heading", { name: "Тестовая оплата", exact: true }).waitFor();
        await activate(page, page.getByRole("button", { name: "Оплатить", exact: true }));
        await page.waitForURL(orderUrl);
        step = `${locale}: return before webhook`;
        await page
          .getByRole("status")
          .filter({ hasText: ru ? "Места забронированы." : "Places reserved." })
          .waitFor();
        assert.equal(
          await page
            .getByText(ru ? "Запись подтверждена" : "Registration confirmed", { exact: true })
            .count(),
          0,
        );
        const before = await page.request.get(`${api}/api/orders/${orderId}`);
        assert.equal(before.status(), 200);
        assert.equal((await before.json()).state.status, "held");

        let captured: { id: string; signature: string; body: string } | undefined;
        await expect
          .poll(
            async () => {
              for (const file of await readdir("/artifacts/webhooks")) {
                const event = JSON.parse(await readFile(`/artifacts/webhooks/${file}`, "utf8"));
                const payload = JSON.parse(event.body);
                if (payload.event === "payment.succeeded" && payload.object.id === providerId) {
                  captured = event;
                  return true;
                }
              }
              return false;
            },
            { timeout: 10000 },
          )
          .toBe(true);
        assert.ok(captured);
        step = `${locale}: deliver signed webhook through HTTPS`;
        const delivered = await page.request.post(`${api}/webhooks/gateway`, {
          headers: {
            "Content-Type": "application/json",
            "X-Gateway-Event-Id": captured.id,
            "X-Gateway-Signature": captured.signature,
          },
          data: captured.body,
        });
        assert.equal(delivered.status(), 204);
        // Ingress acceptance alone is not reconciliation by the payment worker.
        const pending = await page.request.get(`${api}/api/orders/${orderId}`);
        assert.equal((await pending.json()).state.status, "held");
        console.log(
          `Payment UI: ${locale} HTTPS checkout returned to its held order before webhook processing.`,
        );
      } else {
        step = `${locale}: confirmed payment`;
        await page
          .getByRole("status")
          .filter({ hasText: ru ? "Запись подтверждена" : "Registration confirmed" })
          .waitFor();
        const response = await page.request.get(`${api}/api/orders/${orderId}`);
        assert.equal(response.status(), 200);
        const order = await response.json();
        assert.equal(order.state.status, "confirmed");
        assert.equal(order.price.totalMinor, 19900);
        assert.equal(order.participants.length, 1);
        assert.equal(order.participants[0].email, `https-register-${locale}@example.test`);
        const payment = await page.request.get(`${api}/api/orders/${orderId}/payment`);
        assert.equal(payment.status(), 200);
        assert.equal((await payment.json()).state.status, "succeeded");
        assert.equal(
          await page.getByRole("link", { name: ru ? /^Оплатить / : /^Pay / }).count(),
          0,
        );
        await page.reload();
        await page
          .getByRole("status")
          .filter({ hasText: ru ? "Запись подтверждена" : "Registration confirmed" })
          .waitFor();
        console.log(
          `Payment UI: ${locale} server-confirmed paid order and reload passed after signed webhook reconciliation.`,
        );
      }
    }
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    assert.deepEqual(errors, []);
    await context.close();
  }
} catch (error) {
  const location =
    error instanceof Error
      ? (error.stack?.match(/browser-payment\.mts:\d+:\d+/)?.[0] ?? "unknown")
      : "unknown";
  console.error(
    `HTTPS payment failed at ${step} (${error instanceof Error ? error.name : "unknown"}; ${location}).`,
  );
  process.exitCode = 1;
} finally {
  await browser.close();
}
