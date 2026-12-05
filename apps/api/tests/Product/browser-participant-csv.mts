import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { chmod, lstat, readFile, readdir, writeFile } from "node:fs/promises";
import { join } from "node:path";

import { chromium, type BrowserContext } from "playwright";
import { expect } from "playwright/test";

import { activate, enter } from "./keyboard.mts";
import {
  verifyCsvDatabase,
  verifyCsvBytes,
  verifyRevokedBody,
  type CsvAuditEvidence,
} from "./participant-csv-evidence.mts";

type Manifest = CsvAuditEvidence & {
  exportId: string;
  web: string;
  api: string;
  locale: "ru" | "en";
  sessionHash: string;
  bytes: number;
  sha256: string;
  createdAt: string;
};

let step = "configuration";
async function main() {
  process.umask(0o077);
  const directory = process.env.CSV_ACCEPTANCE_DIRECTORY;
  const phase = process.argv[2];
  assert.ok(directory && ["create", "after-revoke", "audit"].includes(phase ?? ""));
  const info = await lstat(directory);
  assert.ok(
    info.isDirectory() && (info.mode & 0o077) === 0,
    "A private artifact directory is required",
  );
  const manifestPath = join(directory, "csv-manifest.json");
  if (phase === "create") {
    assert.ok(
      (await readdir(directory)).every((name) =>
        ["expected.csv", "pii-markers.json"].includes(name),
      ),
      "Use a fresh private directory for each run",
    );
  }
  if (phase === "audit") {
    step = "audit evidence";
    const manifest: Manifest = JSON.parse(await readFile(manifestPath, "utf8"));
    const denied: string[] = JSON.parse(await readFile(join(directory, "csv-denied.json"), "utf8"));
    assert.ok(denied.length === 4 && denied.every((id) => typeof id === "string" && id.length > 0));
    verifyCsvDatabase(JSON.parse(await readFile(join(directory, "csv-audit.json"), "utf8")), {
      ...manifest,
      deniedRequestIds: denied,
    });
    console.log(
      "CSV audit: correlated creation/issuance present; revoked requests issued no file.",
    );
    return;
  }
  const origin = (value: string | undefined) => {
    assert.ok(value);
    const url = new URL(value);
    assert.ok(url.protocol === "https:" && url.origin === value, "An HTTPS origin is required");
    return value;
  };
  const web = origin(process.env.CSV_ACCEPTANCE_WEB_ORIGIN);
  const api = origin(process.env.CSV_ACCEPTANCE_API_ORIGIN);
  const eventId = process.env.CSV_ACCEPTANCE_EVENT_ID;
  assert.ok(eventId && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(eventId));
  const locale = process.env.CSV_ACCEPTANCE_LOCALE ?? "en";
  assert.ok(locale === "en" || locale === "ru");
  const status = process.env.CSV_ACCEPTANCE_STATUS || null;
  assert.ok(status === null || ["held", "confirmed", "cancelled", "expired"].includes(status));
  const markers: unknown = JSON.parse(await readFile(join(directory, "pii-markers.json"), "utf8"));
  assert.ok(
    Array.isArray(markers) &&
      markers.length > 0 &&
      markers.every((value: unknown) => typeof value === "string" && value.length >= 3),
    "Independent PII markers are required",
  );
  const statePath = join(directory, "csv-session.json");
  const base = `${api}/api/events/${eventId}/participants`;
  const participants = `${web}/${locale}/workspace/events/${eventId}/participants${status ? `?status=${status}` : ""}`;
  const sessionHash = async (context: BrowserContext) => {
    const cookies = (await context.cookies(api)).filter(
      (cookie) => cookie.name === "eventhub_session",
    );
    assert.ok(cookies.length === 1 && cookies[0]!.secure && cookies[0]!.httpOnly);
    return createHash("sha256").update(cookies[0]!.value).digest("hex");
  };
  const browser = await chromium.launch({ args: ["--no-proxy-server"] });
  try {
    const context = await browser.newContext({
      ignoreHTTPSErrors: true,
      viewport: { width: locale === "ru" ? 390 : 1280, height: 844 },
      ...(phase === "after-revoke" ? { storageState: statePath } : {}),
    });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.name));
    const identity = async () => {
      const current = await page.evaluate(async (url) => {
        const response = await fetch(url, { credentials: "include" });
        if (response.status !== 200) throw new Error("Identity unavailable");
        const data = await response.json();
        return { id: data.account.accountId, roles: data.account.roles as string[] };
      }, `${api}/api/identity/session`);
      assert.ok(
        typeof current.id === "string" &&
          current.roles.includes("organizer") &&
          !current.roles.includes("admin"),
        "The probe requires an organizer without admin bypass",
      );
      return current.id as string;
    };
    const group = page.getByRole("group", {
      name: locale === "ru" ? "CSV участников" : "Participant CSV",
      exact: true,
    });
    if (phase === "create") {
      step = "real UI sign-in";
      const email = process.env.CSV_ACCEPTANCE_ORGANIZER_EMAIL;
      const password = process.env.ACCEPTANCE_ACCOUNT_PASSWORD;
      assert.ok(email && password);
      await page.goto(
        `${web}/${locale}/sign-in?next=${encodeURIComponent(new URL(participants).pathname + new URL(participants).search)}`,
      );
      await enter(
        page,
        page.getByLabel(locale === "ru" ? "Электронная почта" : "Email address", { exact: true }),
        email,
      );
      await enter(
        page,
        page.getByLabel(locale === "ru" ? "Пароль" : "Password", { exact: true }),
        password,
      );
      await activate(
        page,
        page.getByRole("button", { name: locale === "ru" ? "Войти" : "Sign in", exact: true }),
      );
      await page.waitForURL(participants);
      const actorId = await identity();
      await expect(page.getByRole("table")).toBeVisible();
      step = "create through UI";
      const created = page.waitForResponse(
        (response) =>
          response.url() === `${base}/exports` && response.request().method() === "POST",
      );
      await activate(
        page,
        group.getByRole("button", {
          name: locale === "ru" ? "Выгрузить CSV" : "Export CSV",
          exact: true,
        }),
      );
      const response = await created;
      assert.ok(response.status() === 202);
      assert.ok(JSON.stringify(response.request().postDataJSON()) === JSON.stringify({ status }));
      const state = await response.json();
      assert.ok(
        typeof state.exportId === "string" &&
          state.eventId === eventId &&
          state.filterStatus === status,
      );
      const createRequestId = response.headers()["x-request-id"];
      assert.ok(createRequestId && response.headers()["cache-control"]?.includes("no-store"));
      const key = await response.request().headerValue("Idempotency-Key");
      const token = await response.request().headerValue("X-CSRF-Token");
      assert.ok(key && token);
      step = "real idempotent replay";
      const replay = await page.evaluate(
        async ({ url, key, token, status }) => {
          const response = await fetch(url, {
            method: "POST",
            credentials: "include",
            headers: {
              "Content-Type": "application/json",
              "Idempotency-Key": key,
              "X-CSRF-Token": token,
            },
            body: JSON.stringify({ status }),
          });
          const body = await response.json();
          return {
            status: response.status,
            id: body.exportId,
            requestId: response.headers.get("x-request-id"),
          };
        },
        { url: `${base}/exports`, key, token, status },
      );
      assert.ok(replay.status === 202 && replay.id === state.exportId && replay.requestId);
      step = "worker readiness and download";
      await expect(group.getByRole("status")).toHaveText(locale === "ru" ? "Готова" : "Ready", {
        timeout: 90_000,
      });
      const downloaded = page.waitForEvent("download");
      const issued = page.waitForResponse(
        (result) => result.url() === `${base}/exports/${state.exportId}/download`,
      );
      await activate(
        page,
        group.getByRole("button", {
          name: locale === "ru" ? "Скачать CSV" : "Download CSV",
          exact: true,
        }),
      );
      const download = await downloaded;
      const issuance = await issued;
      const headers = issuance.headers();
      assert.ok(
        issuance.status() === 200 &&
          headers["content-type"]?.startsWith("text/csv") &&
          headers["cache-control"]?.includes("no-store") &&
          headers["content-disposition"]?.includes("attachment"),
      );
      assert.ok(download.suggestedFilename() === "participants.csv" && headers["x-request-id"]);
      const file = join(directory, "participants.csv");
      await download.saveAs(file);
      await chmod(file, 0o600);
      const checked = verifyCsvBytes(
        await readFile(file),
        await readFile(join(directory, "expected.csv")),
      );
      const manifest: Manifest = {
        actorId,
        eventId,
        filterStatus: status,
        createRequestId,
        replayRequestId: replay.requestId,
        downloadRequestId: headers["x-request-id"],
        deniedRequestIds: [],
        exportId: state.exportId,
        web,
        api,
        locale,
        sessionHash: await sessionHash(context),
        createdAt: state.createdAt,
        ...checked,
      };
      await context.storageState({ path: statePath });
      await chmod(statePath, 0o600);
      await writeFile(manifestPath, JSON.stringify(manifest), { mode: 0o600, flag: "wx" });
      console.log(
        `CSV create/download: reference matched (${checked.bytes} bytes, SHA-256 ${checked.sha256}). Await real CMS revocation.`,
      );
    } else {
      step = "restored original session";
      const manifest: Manifest = JSON.parse(await readFile(manifestPath, "utf8"));
      assert.ok(
        manifest.web === web &&
          manifest.api === api &&
          manifest.eventId === eventId &&
          manifest.filterStatus === status &&
          manifest.locale === locale,
      );
      assert.ok((await sessionHash(context)) === manifest.sessionHash);
      const document = await page.goto(participants);
      assert.ok(document && document.headers()["cache-control"]?.includes("no-store"));
      assert.ok((await identity()) === manifest.actorId);
      step = "rejected download/status/list/create after CMS save";
      const denied = await page.evaluate(
        async ({ base, id, status }) => {
          const csrf = await fetch(`${new URL(base).origin}/api/csrf`, { credentials: "include" });
          if (!csrf.ok) throw new Error("CSRF unavailable");
          const token = (await csrf.json()).token;
          const results = [];
          for (const [url, method] of [
            [`${base}/exports/${id}/download`, "GET"],
            [`${base}/exports/${id}`, "GET"],
            [base, "GET"],
            [`${base}/exports`, "POST"],
          ]) {
            const response = await fetch(url!, {
              credentials: "include",
              method,
              ...(method === "POST"
                ? {
                    headers: {
                      "Content-Type": "application/json",
                      "X-CSRF-Token": token,
                      "Idempotency-Key": crypto.randomUUID(),
                    },
                    body: JSON.stringify({ status }),
                  }
                : {}),
            });
            const body = await response.text();
            results.push({
              status: response.status,
              body,
              requestId: response.headers.get("x-request-id"),
              noStore: response.headers.get("cache-control")?.includes("no-store"),
              problem: response.headers.get("content-type")?.startsWith("application/problem+json"),
            });
          }
          return results;
        },
        { base, id: manifest.exportId, status },
      );
      assert.ok(
        denied.every(
          (result) =>
            result.status === 403 &&
            result.noStore &&
            result.problem &&
            typeof result.requestId === "string" &&
            result.requestId.length > 0,
        ),
      );
      for (const result of denied) verifyRevokedBody(result.body, markers);
      await expect(page.getByRole("main").getByRole("alert")).toBeVisible();
      await expect(page.getByRole("table")).toHaveCount(0);
      await expect(group).toHaveCount(0);
      const html = await document.text();
      const main = await page.getByRole("main").innerText();
      assert.ok(
        markers.every((marker: string) => !html.includes(marker) && !main.includes(marker)),
        "Denied HTML exposes participant data",
      );
      assert.ok(
        (await sessionHash(context)) === manifest.sessionHash,
        "Revocation must not be a new login",
      );
      await writeFile(
        join(directory, "csv-denied.json"),
        JSON.stringify(denied.map((result) => result.requestId)),
        { mode: 0o600, flag: "wx" },
      );
      console.log(
        "CSV revoke: original session retained; download/status/list/create denied, no protected table/CSV or PII in fresh SSR.",
      );
    }
    assert.ok(errors.length === 0, "Uncaught browser errors");
    await context.close();
  } finally {
    await browser.close();
  }
}

await main().catch((error: unknown) => {
  // Browser diagnostics and assertions can otherwise disclose credentials or CSV cells.
  console.error(
    `HTTPS CSV failed at ${step} (${error instanceof Error ? error.name : "unknown"}).`,
  );
  process.exitCode = 1;
});
