import { ButtonLink } from "@eventhub/ui/button";
import { ArrowLeft, ArrowRight } from "lucide-react";
import { getTranslations } from "next-intl/server";
import type { ReactNode } from "react";

import { languageHref, type Locale } from "../i18n";
import { WorkspaceLink } from "./workspace-link";

export type WorkspaceSearch = Record<string, string | string[] | undefined>;

export function workspaceHref(path: string, search: WorkspaceSearch) {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(search)) {
    for (const item of Array.isArray(value) ? value : value === undefined ? [] : [value]) {
      query.append(key, item);
    }
  }
  return query.size ? `${path}?${query}` : path;
}

export async function WorkspaceFrame({
  locale,
  path,
  search,
  title,
  children,
}: {
  locale: Locale;
  path: string;
  search: WorkspaceSearch;
  title: string;
  children: ReactNode;
}) {
  const t = await getTranslations({ locale, namespace: "Workspace" });
  const alternate = locale === "ru" ? "en" : "ru";
  return (
    <div className="min-h-dvh bg-background text-foreground">
      <header className="border-b border-border">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-2 sm:px-8">
          <a className="font-semibold" href={`/${locale}`}>
            EventHub
          </a>
          <nav aria-label={t("language")}>
            <ButtonLink
              variant="ghost"
              href={languageHref(workspaceHref(path, search), alternate, "")}
              lang={alternate}
              hrefLang={alternate}
            >
              {alternate === "ru" ? "Русский" : "English"}
            </ButtonLink>
          </nav>
        </div>
      </header>
      <main id="content" className="mx-auto flex max-w-6xl flex-col gap-5 px-4 py-6 sm:px-8">
        <h1 className="text-2xl font-semibold">{title}</h1>
        {children}
      </main>
    </div>
  );
}

export async function WorkspacePager({
  locale,
  path,
  search,
  nextCursor,
}: {
  locale: Locale;
  path: string;
  search: WorkspaceSearch;
  nextCursor: string | null;
}) {
  if (!search.cursor && !nextCursor) return null;
  const t = await getTranslations({ locale, namespace: "Workspace" });
  return (
    <nav aria-label={t("pagination")} className="flex flex-wrap gap-2">
      {search.cursor && (
        <WorkspaceLink
          variant="outline"
          href={workspaceHref(path, { ...search, cursor: undefined })}
        >
          <ArrowLeft aria-hidden="true" data-icon="inline-start" />
          {t("firstPage")}
        </WorkspaceLink>
      )}
      {nextCursor && (
        <WorkspaceLink
          variant="outline"
          href={workspaceHref(path, { ...search, cursor: nextCursor })}
        >
          {t("nextPage")}
          <ArrowRight aria-hidden="true" data-icon="inline-end" />
        </WorkspaceLink>
      )}
    </nav>
  );
}

export async function WorkspaceReadError({
  locale,
  kind,
  resetHref,
}: {
  locale: Locale;
  kind: "signIn" | "invalidQuery" | "denied" | "unavailable";
  resetHref?: string;
}) {
  const t = await getTranslations({ locale, namespace: "Workspace" });
  return (
    <div className="flex flex-col items-start gap-3 border-y border-border py-5">
      <p role="alert">{t(kind)}</p>
      {kind === "invalidQuery" && resetHref && (
        <ButtonLink variant="outline" href={resetHref}>
          {t("firstPage")}
        </ButtonLink>
      )}
    </div>
  );
}
