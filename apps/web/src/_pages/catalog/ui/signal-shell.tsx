import { ButtonLink } from "@eventhub/ui/button";
import { cn } from "@eventhub/ui/cn";
import type { ReactNode } from "react";

import type { Locale } from "../../../shared/i18n";

import styles from "./signal.module.css";

export function SignalShell({
  locale,
  localeHref,
  languageLabel,
  accountLabel,
  children,
}: {
  locale: Locale;
  localeHref: string;
  languageLabel: string;
  accountLabel: string;
  children: ReactNode;
}) {
  const alternate = locale === "ru" ? "en" : "ru";
  return (
    <div className={styles.signal}>
      <header className={styles.header}>
        <div className={cn(styles.wrap, styles.headerRow)}>
          <a className={styles.wordmark} href={`/${locale}`}>
            <svg width="32" height="32" viewBox="0 0 32 32" aria-hidden="true">
              <rect width="32" height="32" rx="7" fill="currentColor" />
              <path d="M7 9h11v4H7zm0 6h7v4H7zm0 6h11v4H7zm13-6h5v10h-5z" fill="white" />
            </svg>
            EventHub
          </a>
          <nav className={styles.languages} aria-label={languageLabel}>
            {(["ru", "en"] as const).map((language) => {
              const current = language === locale;
              return (
                <ButtonLink
                  key={language}
                  variant={current ? "secondary" : "ghost"}
                  href={language === alternate ? localeHref : ""}
                  aria-current={current ? "page" : undefined}
                  aria-label={language === "ru" ? "Русский" : "English"}
                  lang={language}
                  hrefLang={language}
                >
                  {language.toUpperCase()}
                </ButtonLink>
              );
            })}
          </nav>
          <ButtonLink href={`/${locale}/login`} variant="ghost">
            {accountLabel}
          </ButtonLink>
        </div>
      </header>
      {children}
      <footer className={styles.footer}>
        <div className={styles.wrap}>EventHub</div>
      </footer>
    </div>
  );
}
