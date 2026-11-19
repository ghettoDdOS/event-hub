import { expect, test } from "@playwright/test";

const fixtureOrigin = `http://127.0.0.1:${process.env.WEB_E2E_API_PORT ?? 3227}`;

test("isolates two request-scoped sessions and a guest without sharing cached context", async ({
  browser,
  request,
  baseURL,
}, testInfo) => {
  const sessions = [`alice-${testInfo.project.name}`, `bob-${testInfo.project.name}`];
  const contexts = await Promise.all(
    sessions.map(async (value) => {
      const context = await browser.newContext({
        baseURL,
        extraHTTPHeaders: {
          Authorization: "Bearer must-not-forward",
          "X-Forwarded-For": "192.0.2.4",
        },
      });
      await context.addCookies([
        { name: "eventhub_session", value, url: baseURL! },
        { name: "cms_session", value: "must-not-forward", url: baseURL! },
      ]);
      return context;
    }),
  );
  try {
    const pages = await Promise.all(contexts.map((context) => context.newPage()));
    const responses = await Promise.all(pages.map((page) => page.goto("/en/technical")));
    for (const [index, page] of pages.entries()) {
      await expect(page.getByText("CSRF context is available.", { exact: true })).toBeVisible();
      const response = responses[index]!;
      expect(response.status()).toBe(200);
      expect(response.headers()["cache-control"]).toContain("no-store");
      expect(response.headers()["set-cookie"] ?? "").not.toContain("eventhub_session");
      const html = await response.text();
      for (const secret of [
        "private-token-",
        sessions[index]!,
        "must-not-forward",
        fixtureOrigin,
      ]) {
        expect(html).not.toContain(secret);
      }
    }
    const records = async (session: string) => {
      const response = await request.get(
        `${fixtureOrigin}/_fixture/requests?cookie=${encodeURIComponent(`eventhub_session=${session}`)}`,
      );
      return response.json() as Promise<{ cookie: string; authorization: null; forwarded: null }[]>;
    };
    for (const session of sessions) {
      expect(await records(session)).toEqual([
        expect.objectContaining({
          cookie: `eventhub_session=${session}`,
          authorization: null,
          forwarded: null,
        }),
      ]);
    }
    await request.post(
      `${fixtureOrigin}/_fixture/unavailable?cookie=${encodeURIComponent(`eventhub_session=${sessions[1]}`)}`,
    );
    await Promise.all(pages.map((page) => page.reload()));
    await expect(pages[0]!.getByText("CSRF context is available.", { exact: true })).toBeVisible();
    await expect(
      pages[1]!.getByText("Session context is unavailable.", { exact: true }),
    ).toBeVisible();
    for (const session of sessions) expect(await records(session)).toHaveLength(2);

    const guest = await request.get("/en/technical", {
      headers: { Cookie: "cms_session=guest-only", Authorization: "Bearer guest-private" },
    });
    expect(guest.status()).toBe(200);
    expect(await guest.text()).toContain("No existing session.");
    expect(guest.headers()["cache-control"]).toContain("no-store");
    expect(guest.headers()["set-cookie"] ?? "").not.toContain("eventhub_session");
    const guestCalls = await request.get(`${fixtureOrigin}/_fixture/requests`);
    expect(await guestCalls.json()).toEqual([]);
  } finally {
    await Promise.all(contexts.map((context) => context.close()));
  }
});
