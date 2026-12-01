import "server-only";
import { ApiClientError } from "@eventhub/api-client";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import Link from "next/link";
import { notFound } from "next/navigation";
import type { ReactNode } from "react";

import { createWebServerApi } from "../../shared/api/server";
import { routing } from "../../shared/i18n";
import { bookingReturnHref } from "../../shared/i18n/booking-return";
import { EmailForm } from "./ui/email-form";
import { ProofForm } from "./ui/proof-form";
import { SignInForm } from "./ui/sign-in-form";
import { SignOutButton } from "./ui/sign-out-button";

export const accountMetadata = {
  robots: { index: false, follow: false },
};

async function currentAccount() {
  try {
    const api = await createWebServerApi();
    if (!api) return { kind: "guest" } as const;
    const { account } = await api.getIdentitySession();
    return { kind: "authenticated", name: account.name } as const;
  } catch (error) {
    if (error instanceof ApiClientError && error.status === 401) return { kind: "guest" } as const;
    return { kind: "unavailable" } as const;
  }
}

export async function SignInPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<{ next?: string | string[] }>;
}) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const { next } = await searchParams;
  const destination = bookingReturnHref(typeof next === "string" ? next : undefined, locale);
  const [{ SignIn: messages, SignOut: signOut }, account] = await Promise.all([
    getMessages({ locale }),
    currentAccount(),
  ]);
  const alternate = locale === "en" ? "ru" : "en";
  const alternateHref = `/${alternate}/sign-in?${new URLSearchParams({ next: bookingReturnHref(destination, alternate) })}`;
  return (
    <main id="content" className="mx-auto min-h-svh w-full max-w-5xl px-4 py-8 sm:px-8">
      <div className="flex items-center justify-between">
        <Link href={`/${locale}`} className="inline-flex min-h-11 items-center font-semibold">
          EventHub
        </Link>
        <Link
          href={alternateHref}
          hrefLang={alternate}
          lang={alternate}
          className="inline-flex min-h-11 items-center"
        >
          {alternate === "en" ? "English" : "Русский"}
        </Link>
      </div>
      <header className="mb-8 border-t-4 border-primary py-6">
        <h1 className="mb-2 text-3xl font-bold">
          {account.kind === "authenticated" ? messages.account : messages.title}
        </h1>
        {account.kind === "guest" && (
          <p className="text-muted-foreground">{messages.description}</p>
        )}
      </header>
      {account.kind === "guest" && (
        <>
          <SignInForm messages={messages} destination={destination} />
          <div className="mt-5 flex flex-wrap gap-5">
            <Link href={`/${locale}/register?${new URLSearchParams({ next: destination })}`}>
              {messages.register}
            </Link>
            <Link href={`/${locale}/forgot-password?${new URLSearchParams({ next: destination })}`}>
              {messages.recover}
            </Link>
          </div>
        </>
      )}
      {account.kind === "unavailable" && <p role="alert">{messages.sessionUnavailable}</p>}
      {account.kind === "authenticated" && (
        <div className="flex flex-col items-start gap-5">
          <p className="font-medium">{account.name}</p>
          <Link href={destination}>{messages.continue}</Link>
          <SignOutButton messages={signOut} destination={`/${locale}`} />
        </div>
      )}
    </main>
  );
}

type AccountProps = {
  params: Promise<{ locale: string }>;
  searchParams: Promise<{ next?: string | string[] }>;
};

function AccountPanel({ title, children }: { title: string; children: ReactNode }) {
  return (
    <main id="content" className="mx-auto min-h-svh w-full max-w-5xl px-4 py-8 sm:px-8">
      <header className="mb-8 border-t-4 border-primary py-6">
        <h1 className="text-3xl font-bold">{title}</h1>
      </header>
      {children}
    </main>
  );
}

function emailPage(mode: "register" | "recover" | "resend") {
  return async ({ params, searchParams }: AccountProps) => {
    const { locale } = await params;
    if (!hasLocale(routing.locales, locale)) notFound();
    const { next } = await searchParams;
    const destination = bookingReturnHref(typeof next === "string" ? next : undefined, locale);
    const { AccountMail: messages, SignIn } = await getMessages({ locale });
    const title =
      mode === "register"
        ? messages.register
        : mode === "recover"
          ? messages.recovery
          : messages.verification;
    return (
      <AccountPanel title={title}>
        <EmailForm mode={mode} locale={locale} destination={destination} messages={messages} />
        <Link
          className="mt-5 inline-block"
          href={`/${locale}/sign-in?${new URLSearchParams({ next: destination })}`}
        >
          {SignIn.title}
        </Link>
      </AccountPanel>
    );
  };
}

function proofPage(mode: "verify" | "reset") {
  return async ({ params }: AccountProps) => {
    const { locale } = await params;
    if (!hasLocale(routing.locales, locale)) notFound();
    const { AccountProof: messages } = await getMessages({ locale });
    return (
      <AccountPanel title={mode === "verify" ? messages.confirm : messages.reset}>
        <ProofForm
          mode={mode}
          locale={locale}
          messages={messages}
          retry={`/${locale}/${mode === "verify" ? "resend-verification" : "forgot-password"}`}
        />
      </AccountPanel>
    );
  };
}

export const RegisterPage = emailPage("register");
export const ResendVerificationPage = emailPage("resend");
export const ForgotPasswordPage = emailPage("recover");
export const VerifyEmailPage = proofPage("verify");
export const ResetPasswordPage = proofPage("reset");
