import "server-only";
import { listWorkspaceEventsQuerySchema } from "@eventhub/api-client/schemas";
import { Badge } from "@eventhub/ui/badge";
import { hasLocale } from "next-intl";
import { getTranslations } from "next-intl/server";
import { notFound } from "next/navigation";

import { readPrivate } from "@/shared/api/private-read";
import { routing } from "@/shared/i18n";
import {
  WorkspaceFrame,
  WorkspacePager,
  WorkspaceReadError,
  type WorkspaceSearch,
} from "@/shared/ui/workspace";

export async function WorkspaceEventsPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<WorkspaceSearch>;
}) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const search = await searchParams;
  const path = `/${locale}/workspace/events`;
  const t = await getTranslations({ locale, namespace: "Workspace" });
  const query = listWorkspaceEventsQuerySchema.safeParse({ locale, cursor: search.cursor });
  const result = query.success
    ? await readPrivate((api) => api.listWorkspaceEvents(query.data))
    : ({ kind: "invalidQuery" } as const);
  const date = new Intl.DateTimeFormat(locale, {
    timeZone: "UTC",
    dateStyle: "medium",
    timeStyle: "short",
  });
  // The API binds its cursor to the content locale.
  const languageSearch = { ...search, cursor: undefined };
  return (
    <WorkspaceFrame locale={locale} path={path} search={languageSearch} title={t("events")}>
      {result.kind !== "ready" ? (
        <WorkspaceReadError kind={result.kind} locale={locale} resetHref={path} />
      ) : (
        <>
          {result.data.items.length ? (
            <ul className="divide-y divide-border border-y border-border">
              {result.data.items.map((event) => (
                <li
                  key={event.eventId}
                  className="grid items-baseline gap-2 py-4 sm:grid-cols-[minmax(0,1fr)_auto_7rem] sm:gap-4"
                >
                  <a
                    className="font-semibold underline wrap-anywhere"
                    href={`${path}/${event.eventId}/participants`}
                  >
                    {event.title}
                  </a>
                  <time className="text-sm text-muted-foreground" dateTime={event.startsAt}>
                    {t("utc", { time: date.format(new Date(event.startsAt)) })}
                  </time>
                  <Badge className="justify-self-start" variant="outline">
                    {t(`eventStatus.${event.status}`)}
                  </Badge>
                </li>
              ))}
            </ul>
          ) : (
            <p>{t("noEvents")}</p>
          )}
          <WorkspacePager
            locale={locale}
            path={path}
            search={search}
            nextCursor={result.data.nextCursor}
          />
        </>
      )}
    </WorkspaceFrame>
  );
}
