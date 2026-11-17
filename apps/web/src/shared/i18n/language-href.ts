import type { Locale } from "./routing";

export function languageHref(pathname: string, locale: Locale, query: string) {
  const path = pathname.replace(/^\/(ru|en)(?=\/|$)/, `/${locale}`);
  return query ? `${path}?${query}` : path;
}
