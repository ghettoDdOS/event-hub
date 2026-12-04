import { bookingIdSchema } from "@eventhub/api-client/schemas";

import type { Locale } from "../i18n";

const storageKey = "eventhub.booking.return";
const lifetimeMs = 30 * 60 * 1000;
type ReturnStorage = Pick<Storage, "getItem" | "setItem" | "removeItem">;

export function safeReturnPath(locale: Locale, input: unknown): string | null {
  if (typeof input !== "string" || input.length > 64) return null;
  const [, language, resource, id, action] = input.split("/");
  if (language !== locale || !bookingIdSchema.safeParse(id).success) return null;
  if (resource === "events") {
    const event = `/${locale}/events/${id}`;
    if (input === event || (action === "booking" && input === `${event}/booking`)) return input;
  }
  return resource === "orders" && input === `/${locale}/orders/${id}` ? input : null;
}

export function loginHref(locale: Locale, input?: unknown): string {
  const path = safeReturnPath(locale, input);
  return `/${locale}/login${path ? `?${new URLSearchParams({ returnTo: path })}` : ""}`;
}

export function saveReturnContext(
  locale: Locale,
  input: unknown,
  storage?: ReturnStorage,
  now = Date.now(),
) {
  const path = safeReturnPath(locale, input);
  try {
    const target = storage ?? window.localStorage;
    if (path) target.setItem(storageKey, JSON.stringify({ path, expiresAt: now + lifetimeMs }));
    else target.removeItem(storageKey);
  } catch {
    // Storage can be disabled. An explicit return path still works in this tab.
  }
}

export function readReturnContext(
  locale: Locale,
  storage?: ReturnStorage,
  now = Date.now(),
): string | null {
  try {
    const target = storage ?? window.localStorage;
    const raw = target.getItem(storageKey);
    if (!raw) return null;
    const value: unknown = JSON.parse(raw);
    if (
      typeof value === "object" &&
      value !== null &&
      "expiresAt" in value &&
      typeof value.expiresAt === "number" &&
      value.expiresAt > now &&
      value.expiresAt <= now + lifetimeMs &&
      "path" in value
    ) {
      return safeReturnPath(locale, value.path);
    }
    target.removeItem(storageKey);
  } catch {
    return null;
  }
  return null;
}

export function takeReturnContext(locale: Locale, storage?: ReturnStorage, now = Date.now()) {
  const path = readReturnContext(locale, storage, now);
  saveReturnContext(locale, null, storage, now);
  return path;
}
