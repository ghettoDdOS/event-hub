import { describe, expect, it } from "vitest";

import {
  loginHref,
  safeReturnPath,
  readReturnContext,
  saveReturnContext,
  takeReturnContext,
} from "../../src/shared/auth/return-context";

const id = "32eb36dc-8d15-4858-a23a-c2ce2ca5a320";
const order = `/en/orders/${id}`;

function storage() {
  const data = new Map<string, string>();
  return {
    getItem: (key: string) => data.get(key) ?? null,
    setItem: (key: string, value: string) => void data.set(key, value),
    removeItem: (key: string) => void data.delete(key),
  };
}

describe("booking return paths", () => {
  it.each([`/en/events/${id}`, `/en/events/${id}/booking`, order])(
    "keeps the canonical route %s",
    (path) => expect(safeReturnPath("en", path)).toBe(path),
  );

  it.each([
    `https://example.test${order}`,
    `//example.test${order}`,
    `/\\example.test${order}`,
    `/en/events/../orders/${id}`,
    `/en/%6frders/${id}`,
    `/en//orders/${id}`,
    `${order}/`,
    `${order}?next=https://example.test`,
    `${order}#token`,
    `${order}\n`,
    `/ru/orders/${id}`,
    "/en/login",
    [order, order],
  ])("rejects a noncanonical, foreign or ambiguous route: %j", (path) => {
    expect(safeReturnPath("en", path)).toBeNull();
  });

  it("encodes the protected route into the login link", () => {
    expect(loginHref("en", order)).toBe(`/en/login?returnTo=%2Fen%2Forders%2F${id}`);
    expect(loginHref("en", "//outside.test")).toBe("/en/login");
  });

  it("allows another tab to read an unexpired context until successful consumption", () => {
    const shared = storage();
    saveReturnContext("en", order, shared, 1000);
    expect(readReturnContext("en", shared, 2000)).toBe(order);
    expect(takeReturnContext("en", shared, 3000)).toBe(order);
    expect(takeReturnContext("en", shared, 3000)).toBeNull();
  });

  it("rejects expired state and state for another locale", () => {
    const shared = storage();
    saveReturnContext("en", order, shared, 1000);
    expect(readReturnContext("ru", shared, 2000)).toBeNull();
    expect(readReturnContext("en", shared, 1000 + 60 * 60 * 1000)).toBeNull();
  });

  it("validates the path again when using stored state", () => {
    const shared = storage();
    saveReturnContext("en", order, shared, 1000);
    const altered = {
      ...shared,
      getItem: (key: string) => shared.getItem(key)?.replace(order, "//outside.test") ?? null,
    };
    expect(takeReturnContext("en", altered, 2000)).toBeNull();
  });
});
