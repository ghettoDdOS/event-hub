import "server-only";
import { ButtonLink } from "@eventhub/ui/button";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound } from "next/navigation";

import { loginHref, safeReturnPath } from "../../shared/auth/return-context";
import { readAccount } from "../../shared/auth/session";
import { routing } from "../../shared/i18n";
import { AccountActions } from "./ui/account-actions";

type Props = {
  params: Promise<{ locale: string }>;
  searchParams: Promise<{ returnTo?: string | string[] }>;
};

async function getAccount() {
  try {
    const account = await readAccount();
    if (!account) return { kind: "guest" } as const;
    return { kind: "account", name: account.name, verified: account.emailVerified } as const;
  } catch {
    return { kind: "unavailable" } as const;
  }
}

export async function accountMetadata({ params }: Props) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const { Account } = await getMessages({ locale });
  return { title: `${Account.account} | EventHub`, robots: { index: false, follow: false } };
}

export async function AccountPage({ params, searchParams }: Props) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const [{ Account: messages }, { returnTo }, state] = await Promise.all([
    getMessages({ locale }),
    searchParams,
    getAccount(),
  ]);
  const path = safeReturnPath(locale, returnTo);
  const alternate = locale === "ru" ? "en" : "ru";
  const alternatePath = path ? `/${alternate}${path.slice(locale.length + 1)}` : null;
  return (
    <div className="mx-auto max-w-xl px-5 py-5 sm:px-8 sm:py-8">
      <header className="flex items-center justify-between gap-4 border-b pb-4">
        <a href={`/${locale}`} className="text-lg font-semibold no-underline">
          EventHub
        </a>
        <ButtonLink
          variant="ghost"
          href={loginHref(alternate, alternatePath)}
          lang={alternate}
          hrefLang={alternate}
        >
          {alternate === "ru" ? "Русский" : "English"}
        </ButtonLink>
      </header>
      <main className="pt-8">
        <h1 id="content" tabIndex={-1} className="text-2xl font-semibold">
          {state.kind === "guest" ? messages.signIn : messages.account}
        </h1>
        <AccountActions
          key={`${locale}:${path}:${state.kind}`}
          locale={locale}
          path={path}
          useStoredContext={returnTo === undefined}
          state={state}
          messages={messages}
        />
      </main>
    </div>
  );
}
