import { createBrowserClient, type ClientOptions } from "@eventhub/api-client";
import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it } from "vitest";
import { page } from "vitest/browser";

import { ApiCheckForm } from "../../src/_pages/technical/ui/api-check-form";
import en from "../../src/shared/i18n/messages/en.json";
import ru from "../../src/shared/i18n/messages/ru.json";

let root: Root | undefined;
afterEach(async () => {
  flushSync(() => root?.unmount());
  root = undefined;
  document.body.replaceChildren();
});

async function render(fetch: NonNullable<ClientOptions["fetch"]>, messages = en.Check) {
  const container = document.createElement("div");
  document.body.append(container);
  root = createRoot(container);
  flushSync(() =>
    root!.render(
      <ApiCheckForm
        messages={messages}
        client={createBrowserClient({ baseURL: "https://api.fixture.test", fetch })}
      />,
    ),
  );
}

function ready() {
  return Response.json({ status: "ready" }, { headers: { "X-Request-ID": "fixture" } });
}

function problem(status: number) {
  return Response.json(
    {
      type: "about:blank",
      title: "private upstream diagnostic",
      status,
      code: "FIXTURE",
      requestId: "fixture",
      errors: { requestId: ["private field detail"], unknown: ["hidden"] },
    },
    { status, headers: { "Content-Type": "application/problem+json", "X-Request-ID": "fixture" } },
  );
}

it("focuses invalid input without sending a request or showing initial errors", async () => {
  let calls = 0;
  await render(async () => {
    calls++;
    return ready();
  });
  const input = page.getByRole("textbox", { name: en.Check.requestId });
  await expect.element(input).toHaveAttribute("aria-invalid", "false");
  await expect.element(page.getByRole("alert")).not.toBeInTheDocument();
  await page.getByRole("button", { name: en.Check.submit }).click();
  await expect.element(input).toHaveFocus();
  await expect.element(input).toHaveAttribute("aria-invalid", "true");
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.Check.invalidId);
  const describedBy = input.element().getAttribute("aria-describedby")!.split(" ");
  expect(describedBy.every((id) => document.getElementById(id))).toBe(true);
  expect(calls).toBe(0);
});

it("submits parsed input once and locks the value while pending", async () => {
  const response = Promise.withResolvers<Response>();
  const requests: Request[] = [];
  await render(async (request) => {
    requests.push(request);
    return response.promise;
  });
  const input = page.getByRole("textbox", { name: en.Check.requestId });
  await input.fill("  check-42  ");
  await page.getByRole("button", { name: en.Check.submit }).click();
  await expect.element(page.getByRole("button", { name: en.Check.pending })).toBeDisabled();
  await expect.element(input).toHaveAttribute("readonly");
  document.querySelector("form")!.requestSubmit();
  expect(requests).toHaveLength(1);
  expect(requests[0]!.headers.get("X-Request-ID")).toBe("check-42");
  expect(requests[0]!.credentials).toBe("include");
  response.resolve(ready());
  await expect.element(page.getByRole("status")).toHaveTextContent(en.Check.success);
  await expect.element(input).toHaveValue("  check-42  ");
  await expect.element(page.getByRole("button", { name: en.Check.submit })).toBeEnabled();
  expect(requests).toHaveLength(1);
});

it("maps real Problem Details to local errors, preserves the value and permits retry", async () => {
  let calls = 0;
  await render(async () => (++calls === 1 ? problem(422) : ready()));
  const input = page.getByRole("textbox", { name: en.Check.requestId });
  await input.fill("check-422");
  await page.getByRole("button", { name: en.Check.submit }).click();
  await expect.element(input).toHaveValue("check-422");
  await expect.element(input).toHaveFocus();
  await expect.element(input).toHaveAttribute("aria-invalid", "true");
  await expect.element(page.getByText(en.Check.rejected, { exact: true })).toBeVisible();
  expect(document.body.textContent).not.toContain("private");
  expect(document.body.textContent).not.toContain("hidden");
  await page.getByRole("button", { name: en.Check.submit }).click();
  await expect.element(page.getByRole("status")).toHaveTextContent(en.Check.success);
  await expect.element(input).toHaveAttribute("aria-invalid", "false");
  expect(calls).toBe(2);
});

it.each(["unavailable", "network", "schema"] as const)(
  "shows safe %s feedback in Russian and recovers",
  async (kind) => {
    let calls = 0;
    await render(async () => {
      if (++calls > 1) return ready();
      if (kind === "network") throw new TypeError("private transport failure");
      return kind === "schema"
        ? Response.json({ wrong: true }, { headers: { "X-Request-ID": "fixture" } })
        : problem(503);
    }, ru.Check);
    const input = page.getByRole("textbox", { name: ru.Check.requestId });
    await input.fill("retry");
    await page.getByRole("button", { name: ru.Check.submit }).click();
    await expect
      .element(page.getByRole("alert"))
      .toHaveTextContent(kind === "schema" ? ru.Check.invalidResponse : ru.Check.unavailable);
    await expect.element(input).toHaveValue("retry");
    await expect.element(input).toHaveAttribute("aria-invalid", "false");
    expect(document.body.textContent).not.toContain("private");
    await page.getByRole("button", { name: ru.Check.submit }).click();
    await expect.element(page.getByRole("status")).toHaveTextContent(ru.Check.success);
  },
);

it("aborts an in-flight request on unmount", async () => {
  let signal: AbortSignal | undefined;
  await render(
    (request) =>
      new Promise((_resolve, reject) => {
        signal = request.signal;
        signal.addEventListener("abort", () => reject(signal!.reason), { once: true });
      }),
  );
  await page.getByRole("textbox", { name: en.Check.requestId }).fill("abort");
  await page.getByRole("button", { name: en.Check.submit }).click();
  await expect.poll(() => signal?.aborted).toBe(false);
  flushSync(() => root!.unmount());
  root = undefined;
  expect(signal!.aborted).toBe(true);
});
