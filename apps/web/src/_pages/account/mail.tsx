import "server-only";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound } from "next/navigation";

import { routing } from "../../shared/i18n";
import { MailForm, type MailMode } from "./ui/mail-form";

export function mailPage(mode: MailMode) {
  type Props = { params: Promise<{ locale: string }> };
  return {
    async Page({ params }: Props) {
      const { locale } = await params;
      if (!hasLocale(routing.locales, locale)) notFound();
      const { Account, AccountMail } = await getMessages({ locale });
      return (
        <main className="mx-auto max-w-xl px-5 py-8 sm:px-8">
          <a href={`/${locale}`}>EventHub</a>
          <h1 id="content" tabIndex={-1} className="mt-7 text-2xl font-semibold">
            {AccountMail[mode]}
          </h1>
          <MailForm mode={mode} locale={locale} messages={AccountMail} account={Account} />
        </main>
      );
    },
    async metadata({ params }: Props) {
      const { locale } = await params;
      if (!hasLocale(routing.locales, locale)) notFound();
      const { AccountMail } = await getMessages({ locale });
      return { title: `${AccountMail[mode]} | EventHub`, robots: { index: false, follow: false } };
    },
  };
}
