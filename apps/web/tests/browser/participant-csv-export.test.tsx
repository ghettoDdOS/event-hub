import { createBrowserClient, type ClientOptions } from "@eventhub/api-client";
import type { ParticipantCsvExport as ExportState } from "@eventhub/api-client/types";
import { Button } from "@eventhub/ui/button";
import { StrictMode, useState } from "react";
import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it, vi } from "vitest";
import { page, userEvent } from "vitest/browser";

import "../../src/_app/styles/globals.css";
import { ParticipantCsvExport } from "../../src/features/participant-csv-export";
import en from "../../src/shared/i18n/messages/en.json";
import ru from "../../src/shared/i18n/messages/ru.json";

const eventId = "1f07e827-91bf-44e0-8dfc-3cb10a34fbcd";
const exportId = "8053e469-af29-48bf-9e92-9cd22e805a62";
const headers = { "X-Request-ID": "csv-browser", "Cache-Control": "no-store" };
const preparing: ExportState = {
  eventId,
  exportId,
  status: "preparing",
  filterStatus: null,
  createdAt: "2026-12-04T10:00:00Z",
  downloadAvailable: false,
};
const ready: ExportState = {
  ...preparing,
  status: "ready",
  downloadAvailable: true,
  readyAt: "2026-12-04T10:01:00Z",
  expiresAt: "2026-12-05T10:01:00Z",
};
let root: Root | undefined;
afterEach(async () => {
  flushSync(() => root?.unmount());
  root = undefined;
  document.body.replaceChildren();
  vi.restoreAllMocks();
  await page.viewport(1280, 720);
});
function json(body: unknown, status = 200) {
  return Response.json(body, { status, headers });
}
function problem(status: number) {
  return Response.json(
    {
      type: "about:blank",
      title: "private diagnostic",
      detail: "private participant",
      code: "REJECTED",
      status,
      requestId: "csv-browser",
    },
    { status, headers: { ...headers, "Content-Type": "application/problem+json" } },
  );
}
function mount(fetch: NonNullable<ClientOptions["fetch"]>, locale: "en" | "ru" = "en") {
  const client = createBrowserClient({ baseURL: "https://api.fixture.test", fetch });
  const messages = (locale === "ru" ? ru : en).ParticipantCsvExport;
  function Harness() {
    const [status, setStatus] = useState<ExportState["filterStatus"]>(null);
    const [row, setRow] = useState(1);
    const [currentEvent, setCurrentEvent] = useState(eventId);
    return (
      <main className="p-4">
        <ParticipantCsvExport
          eventId={currentEvent}
          status={status}
          messages={messages}
          client={client}
        />
        <Button onClick={() => setStatus("confirmed")}>Confirmed filter</Button>
        <Button onClick={() => setRow(row + 1)}>Next page</Button>
        <output aria-label="Page">{row}</output>
        <Button onClick={() => setCurrentEvent(exportId)}>Other event</Button>
      </main>
    );
  }
  const node = document.createElement("div");
  document.body.append(node);
  root = createRoot(node);
  flushSync(() =>
    root!.render(
      <StrictMode>
        <Harness />
      </StrictMode>,
    ),
  );
}

it("keeps the surrounding workspace usable, captures the filter and downloads using the keyboard", async () => {
  await page.viewport(1280, 720);
  const accepted = Promise.withResolvers<Response>();
  const state = Promise.withResolvers<Response>();
  const posts: Request[] = [];
  const reads: Request[] = [];
  const blobs: Blob[] = [];
  vi.spyOn(URL, "createObjectURL").mockImplementation((blob) => {
    if (!(blob instanceof Blob)) throw new Error("Expected Blob");
    blobs.push(blob);
    return "blob:csv-test";
  });
  const revoke = vi.spyOn(URL, "revokeObjectURL");
  const clicks: string[] = [];
  vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (
    this: HTMLAnchorElement,
  ) {
    clicks.push(this.download);
  });
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") {
      posts.push(request);
      return accepted.promise;
    }
    if (request.url.endsWith("/download")) {
      return new Response(new Uint8Array([0xef, 0xbb, 0xbf, 65, 13, 10]), {
        headers: { ...headers, "Content-Type": "text/csv", "Cache-Control": "no-store, private" },
      });
    }
    reads.push(request);
    return state.promise;
  });
  await userEvent.keyboard("{Tab}");
  const start = page.getByRole("button", { name: en.ParticipantCsvExport.create });
  await expect.element(start).toHaveFocus();
  expect(getComputedStyle(start.element()).boxShadow).not.toBe("none");
  await userEvent.keyboard("{Enter}{Enter}");
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.requesting }))
    .toBeDisabled();
  await page.getByRole("button", { name: "Confirmed filter" }).click();
  await page.getByRole("button", { name: "Next page" }).click();
  await expect.element(page.getByLabelText("Page")).toHaveTextContent("2");
  accepted.resolve(json(preparing, 202));
  await expect
    .element(page.getByRole("status", { name: en.ParticipantCsvExport.label }))
    .toHaveTextContent(en.ParticipantCsvExport.preparing);
  await expect.element(page.getByText(en.ParticipantCsvExport.all, { exact: true })).toBeVisible();
  expect(posts).toHaveLength(1);
  expect(await posts[0]!.json()).toEqual({ status: null });
  await expect.poll(() => reads.length).toBeGreaterThan(0);
  state.resolve(json(ready));
  const download = page.getByRole("button", {
    name: en.ParticipantCsvExport.download,
    exact: true,
  });
  await expect.element(download).toBeEnabled();
  await page.screenshot({ path: "../../.vitest/attachments/csv-control-desktop.png" });
  (download.element() as HTMLElement).focus();
  await userEvent.keyboard("{Enter}");
  await expect.poll(() => clicks).toEqual(["participants.csv"]);
  expect(new Uint8Array(await blobs[0]!.arrayBuffer())).toEqual(
    new Uint8Array([0xef, 0xbb, 0xbf, 65, 13, 10]),
  );
  await expect.poll(() => revoke.mock.calls.length).toBe(1);
  expect(document.querySelector('a[href^="blob:"]')).toBeNull();
  expect(document.body.textContent).not.toContain("fixture-csrf");
});

it("retries an unknown create outcome with the original key and filter after the filter changes", async () => {
  const posts: Request[] = [];
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") {
      posts.push(request);
      if (posts.length === 1) throw new Error("private diagnostic");
      return json(preparing, 202);
    }
    return json(preparing);
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await expect
    .element(page.getByRole("alert"))
    .toHaveTextContent(en.ParticipantCsvExport.unavailable);
  await page.getByRole("button", { name: "Confirmed filter" }).click();
  await page.getByRole("button", { name: en.ParticipantCsvExport.retry }).click();
  await expect
    .element(page.getByRole("status", { name: en.ParticipantCsvExport.label }))
    .toHaveTextContent(en.ParticipantCsvExport.preparing);
  expect(posts).toHaveLength(2);
  expect(posts[0]!.headers.get("Idempotency-Key")).toBe(posts[1]!.headers.get("Idempotency-Key"));
  for (const post of posts) expect(await post.json()).toEqual({ status: null });
  expect(document.body.textContent).not.toContain("private");
});

it.each(["en", "ru"] as const)(
  "explains the limit in %s and regenerates with the newly selected filter",
  async (locale) => {
    const posts: Request[] = [];
    const m = (locale === "en" ? en : ru).ParticipantCsvExport;
    mount(async (request) => {
      if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
      if (request.method === "POST") {
        posts.push(request);
        return json(
          posts.length === 1
            ? { ...preparing, status: "failed", failureCode: "EXPORT_TOO_LARGE" }
            : { ...preparing, filterStatus: "confirmed" },
          202,
        );
      }
      return json({ ...preparing, filterStatus: "confirmed" });
    }, locale);
    await page.getByRole("button", { name: m.create }).click();
    await expect.element(page.getByRole("alert")).toHaveTextContent(m.tooLarge);
    await expect.element(page.getByRole("button", { name: m.download })).not.toBeInTheDocument();
    await page.getByRole("button", { name: "Confirmed filter" }).click();
    await page.getByRole("button", { name: m.again }).click();
    await expect
      .element(page.getByRole("status", { name: m.label }))
      .toHaveTextContent(m.preparing);
    expect(posts).toHaveLength(2);
    expect(posts[0]!.headers.get("Idempotency-Key")).not.toBe(
      posts[1]!.headers.get("Idempotency-Key"),
    );
    expect(await posts[1]!.json()).toEqual({ status: "confirmed" });
  },
);

it("turns an expired download into a new-generation action without opening a file", async () => {
  const posts: Request[] = [];
  const save = vi.spyOn(URL, "createObjectURL");
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") {
      posts.push(request);
      return json(ready, 202);
    }
    return problem(410);
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await page.getByRole("button", { name: en.ParticipantCsvExport.download, exact: true }).click();
  await expect
    .element(page.getByRole("status", { name: en.ParticipantCsvExport.label }))
    .toHaveTextContent(en.ParticipantCsvExport.expired);
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.download }))
    .not.toBeInTheDocument();
  expect(save).not.toHaveBeenCalled();
  await page.getByRole("button", { name: en.ParticipantCsvExport.again }).click();
  await expect.poll(() => posts.length).toBe(2);
  expect(posts[0]!.headers.get("Idempotency-Key")).not.toBe(
    posts[1]!.headers.get("Idempotency-Key"),
  );
});

it("hides download after access is revoked and never renders upstream diagnostics", async () => {
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") return json(ready, 202);
    return problem(403);
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await page.getByRole("button", { name: en.ParticipantCsvExport.download, exact: true }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(en.ParticipantCsvExport.access);
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.download }))
    .not.toBeInTheDocument();
  expect(document.body.textContent).not.toContain("private");
});

it("aborts pending work on unmount and ignores a late successful response", async () => {
  const pending = Promise.withResolvers<Response>();
  let signal: AbortSignal | undefined;
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    signal = request.signal;
    return pending.promise;
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await expect.poll(() => signal?.aborted).toBe(false);
  flushSync(() => root!.unmount());
  root = undefined;
  expect(signal!.aborted).toBe(true);
  pending.resolve(json(ready, 202));
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.download }))
    .not.toBeInTheDocument();
});

it("fits long Russian actions and errors into a 320px workspace", async () => {
  await page.viewport(320, 800);
  mount(
    async (request) =>
      request.url.endsWith("/csrf")
        ? json({ token: "fixture-csrf" })
        : json({ ...preparing, status: "failed", failureCode: "EXPORT_TOO_LARGE" }, 202),
    "ru",
  );
  await page.getByRole("button", { name: ru.ParticipantCsvExport.create }).click();
  await expect.element(page.getByRole("alert")).toHaveTextContent(ru.ParticipantCsvExport.tooLarge);
  expect(document.documentElement.scrollWidth).toBe(document.documentElement.clientWidth);
  const button = page.getByRole("button", { name: ru.ParticipantCsvExport.again });
  (button.element() as HTMLElement).focus();
  await expect.element(button).toHaveFocus();
  const box = button.element().getBoundingClientRect();
  expect(box.width).toBeLessThanOrEqual(288);
  expect(box.height).toBeGreaterThanOrEqual(44);
  const error = page.getByRole("alert").element().getBoundingClientRect();
  expect(box.bottom).toBeLessThanOrEqual(error.top);
  await page.screenshot({ path: "../../.vitest/attachments/csv-control-mobile.png" });
});

it("pauses failed status polling and retries the read without creating another export", async () => {
  let posts = 0;
  let reads = 0;
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") {
      posts++;
      return json(preparing, 202);
    }
    return ++reads === 1 ? problem(503) : json(ready);
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await expect
    .element(page.getByRole("alert"))
    .toHaveTextContent(en.ParticipantCsvExport.unavailable);
  await page.getByRole("button", { name: en.ParticipantCsvExport.refresh }).click();
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.download, exact: true }))
    .toBeEnabled();
  expect(posts).toBe(1);
  expect(reads).toBe(2);
});

it("aborts an old event request and ignores its late ready response after an event change", async () => {
  const pending = Promise.withResolvers<Response>();
  let signal: AbortSignal | undefined;
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    signal = request.signal;
    return pending.promise;
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await expect.poll(() => signal?.aborted).toBe(false);
  await page.getByRole("button", { name: "Other event" }).click();
  expect(signal!.aborted).toBe(true);
  pending.resolve(json(ready, 202));
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.create }))
    .toBeEnabled();
  await expect
    .element(page.getByRole("button", { name: en.ParticipantCsvExport.download }))
    .not.toBeInTheDocument();
});

it("aborts status polling when unmounted", async () => {
  const pending = Promise.withResolvers<Response>();
  let signal: AbortSignal | undefined;
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") return json(preparing, 202);
    signal = request.signal;
    return pending.promise;
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await expect.poll(() => signal?.aborted).toBe(false);
  flushSync(() => root!.unmount());
  root = undefined;
  expect(signal!.aborted).toBe(true);
  pending.resolve(json(ready));
});

it("does not save a late download after unmount", async () => {
  const pending = Promise.withResolvers<Response>();
  let signal: AbortSignal | undefined;
  const save = vi.spyOn(URL, "createObjectURL");
  mount(async (request) => {
    if (request.url.endsWith("/csrf")) return json({ token: "fixture-csrf" });
    if (request.method === "POST") return json(ready, 202);
    signal = request.signal;
    return pending.promise;
  });
  await page.getByRole("button", { name: en.ParticipantCsvExport.create }).click();
  await page.getByRole("button", { name: en.ParticipantCsvExport.download, exact: true }).click();
  await expect.poll(() => signal?.aborted).toBe(false);
  flushSync(() => root!.unmount());
  root = undefined;
  expect(signal!.aborted).toBe(true);
  pending.resolve(
    new Response("private participant", { headers: { ...headers, "Content-Type": "text/csv" } }),
  );
  await vi.waitFor(() => expect(save).not.toHaveBeenCalled());
});
