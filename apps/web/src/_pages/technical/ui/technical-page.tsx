import { hasLocale } from "next-intl";
import { getLocale, getTranslations } from "next-intl/server";
import { notFound } from "next/navigation";
import { Suspense } from "react";

import { routing } from "../../../shared/i18n";
import { readServerContext } from "../api/server-context";
import { ApiCheckForm } from "./api-check-form";
import { LanguageSwitcher } from "./language-switcher";

export async function generateMetadata() {
  const t = await getTranslations("Shell");
  return { title: t("title") };
}

export async function TechnicalPage() {
  const locale = await getLocale();
  if (!hasLocale(routing.locales, locale)) notFound();
  const t = await getTranslations("Shell");
  const check = await getTranslations("Check");
  const context = await getTranslations("Context");
  const state = await readServerContext();
  const messages = {
    title: check("title"),
    requestId: check("requestId"),
    format: check("format"),
    submit: check("submit"),
    pending: check("pending"),
    success: check("success"),
    invalidId: check("invalidId"),
    rejected: check("rejected"),
    unavailable: check("unavailable"),
    invalidResponse: check("invalidResponse"),
    cancelled: check("cancelled"),
  };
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
        <section aria-label={context("title")} className="mt-6 border-b pb-6">
          <h2 className="text-lg font-semibold">{context("title")}</h2>
          <p className="mt-2">{context(state)}</p>
        </section>
        <ApiCheckForm messages={messages} />
      </main>
    </div>
  );
}
