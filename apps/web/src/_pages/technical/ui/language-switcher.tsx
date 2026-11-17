"use client";

import { usePathname, useSearchParams } from "next/navigation";

import type { Locale } from "../../../shared/i18n";
import { LanguageLinks } from "./language-links";

export function LanguageSwitcher({ locale, label }: { locale: Locale; label: string }) {
  return (
    <LanguageLinks
      locale={locale}
      label={label}
      pathname={usePathname()}
      query={useSearchParams().toString()}
    />
  );
}
