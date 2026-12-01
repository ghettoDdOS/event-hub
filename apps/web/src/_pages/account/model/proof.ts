import { proofSecretSchema } from "@eventhub/api-client/schemas";

import type { Locale } from "../../../shared/i18n";
import { bookingReturnHref } from "../../../shared/i18n/booking-return";

const returnLifetime = 30 * 60 * 1000;
type Purpose = "verify" | "reset";

export function rememberReturn(purpose: Purpose, destination: string, locale: Locale) {
  const path = bookingReturnHref(destination, locale);
  try {
    const key = `eventhub.account-return.${purpose}`;
    if (path === `/${locale}`) localStorage.removeItem(key);
    else localStorage.setItem(key, JSON.stringify({ path, expires: Date.now() + returnLifetime }));
  } catch {
    // Storage can be disabled; the localized catalog remains available.
  }
}

export function takeReturn(purpose: Purpose, locale: Locale): string {
  try {
    const key = `eventhub.account-return.${purpose}`;
    const raw = localStorage.getItem(key);
    localStorage.removeItem(key);
    if (raw) {
      const value: unknown = JSON.parse(raw);
      if (
        value &&
        typeof value === "object" &&
        "path" in value &&
        "expires" in value &&
        typeof value.path === "string" &&
        typeof value.expires === "number" &&
        value.expires > Date.now() &&
        value.expires <= Date.now() + returnLifetime
      ) {
        return bookingReturnHref(value.path, locale);
      }
    }
  } catch {
    // Invalid or unavailable storage cannot block account recovery.
  }
  return `/${locale}`;
}

export function readProof(fragment: string): string | null {
  if (!fragment.startsWith("#")) return null;
  const proofs = new URLSearchParams(fragment.slice(1)).getAll("proof");
  if (proofs.length !== 1) return null;
  const result = proofSecretSchema.safeParse(proofs[0]);
  return result.success ? result.data : null;
}
