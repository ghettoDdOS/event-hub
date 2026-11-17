import { hasLocale } from "next-intl";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { notFound } from "next/navigation";
import type { ReactNode } from "react";

import { publicEnv } from "@/shared/config/env/public";
import { serverEnv } from "@/shared/config/env/server";
import { routing } from "@/shared/i18n";

export async function LocaleLayout({
  children,
  params,
}: {
  children: ReactNode;
  params: Promise<{ locale: string }>;
}) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  setRequestLocale(locale);
  // Validate both environments without serializing server configuration.
  void serverEnv.API_INTERNAL_URL;
  void publicEnv.NEXT_PUBLIC_API_URL;
  const t = await getTranslations("Shell");
  return (
    <html lang={locale}>
      <body>
        <a className="skip-link" href="#content">
          {t("skip")}
        </a>
        {children}
      </body>
    </html>
  );
}
