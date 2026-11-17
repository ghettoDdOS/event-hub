import { languageHref, type Locale } from "../../../shared/i18n";

export function LanguageLinks({
  locale,
  pathname,
  query,
  label,
}: {
  locale: Locale;
  pathname: string;
  query: string;
  label: string;
}) {
  return (
    <nav aria-label={label}>
      <a
        href={languageHref(pathname, "ru", query)}
        hrefLang="ru"
        lang="ru"
        aria-current={locale === "ru" ? "page" : undefined}
      >
        Русский
      </a>
      <a
        href={languageHref(pathname, "en", query)}
        hrefLang="en"
        lang="en"
        aria-current={locale === "en" ? "page" : undefined}
      >
        English
      </a>
    </nav>
  );
}
