import { ButtonLink } from "@eventhub/ui/button";
import { ArrowLeftIcon } from "lucide-react";
import type { ReactNode } from "react";

import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";

import styles from "./journey.module.css";

export function JourneyShell({
  locale,
  path,
  title,
  messages: t,
  order = false,
  children,
}: {
  locale: Locale;
  path: string;
  title: string;
  messages: typeof en.Booking;
  order?: boolean;
  children: ReactNode;
}) {
  const alternate = locale === "ru" ? "en" : "ru";
  return (
    <div className={styles.journey}>
      <header className={styles.header}>
        <a href={`/${locale}`} className={styles.brand}>
          EventHub
        </a>
        <ButtonLink
          variant="ghost"
          href={`/${alternate}${path}`}
          hrefLang={alternate}
          lang={alternate}
        >
          {alternate === "ru" ? "Русский" : "English"}
        </ButtonLink>
      </header>
      <main id="content" className={styles.main}>
        <nav className={styles.steps} aria-label={t.steps}>
          <span>{t.accountStep}</span>
          <span aria-current={order ? undefined : "step"}>{t.bookingStep}</span>
          <span aria-current={order ? "step" : undefined}>{t.orderStep}</span>
        </nav>
        <h1 className={styles.title}>{title}</h1>
        {children}
      </main>
      <footer className={styles.footer}>
        <a href={`/${locale}`}>EventHub</a>
      </footer>
    </div>
  );
}

export function EventBack({ href, children }: { href: string; children: ReactNode }) {
  return (
    <ButtonLink variant="outline" href={href} className="min-h-12 whitespace-normal">
      <ArrowLeftIcon aria-hidden="true" />
      {children}
    </ButtonLink>
  );
}
