import type { Locale } from "./routing";

const id = "[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}";
const destination = new RegExp(
  `^/(?:ru|en)(/(?:events/${id}(?:/book/(?:self|group))?|orders/${id}))(?![\\s\\S])`,
);

export function bookingReturnHref(value: string | undefined, locale: Locale): string {
  const path = value && destination.exec(value)?.[1];
  return path ? `/${locale}${path}` : `/${locale}`;
}
