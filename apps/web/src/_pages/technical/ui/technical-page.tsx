import { hasLocale } from "next-intl";
import { getLocale, getTranslations } from "next-intl/server";
import { notFound } from "next/navigation";
import { Suspense } from "react";

import { routing } from "../../../shared/i18n";
import { LanguageSwitcher } from "./language-switcher";

export async function generateMetadata() {
  const t = await getTranslations("Shell");
  return { title: t("title") };
}

export async function TechnicalPage() {
  const locale = await getLocale();
  if (!hasLocale(routing.locales, locale)) notFound();
  const t = await getTranslations("Shell");
  return (
    <div className="mx-auto max-w-3xl px-6 py-10">
      <Suspense>
        <LanguageSwitcher locale={locale} label={t("language")} />
      </Suspense>
      <main className="mt-8">
        <h1 id="content" tabIndex={-1} className="text-3xl font-semibold">
          {t("heading")}
        </h1>
        <p className="mt-4 leading-relaxed">{t("description")}</p>
      </main>
    </div>
  );
}
