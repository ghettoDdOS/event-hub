import "server-only";
import {
  listEventParticipantsPathSchema,
  listEventParticipantsQuerySchema,
  registrationStatusSchema,
} from "@eventhub/api-client/schemas";
import { Alert } from "@eventhub/ui/alert";
import { Badge } from "@eventhub/ui/badge";
import { ButtonLink } from "@eventhub/ui/button";
import { Table, TableCell, TableHead, TableRowHead } from "@eventhub/ui/table";
import { ArrowLeft, TriangleAlert } from "lucide-react";
import { hasLocale } from "next-intl";
import { getMessages, getTranslations } from "next-intl/server";
import { notFound } from "next/navigation";

import { readPrivate } from "@/shared/api/private-read";
import { routing } from "@/shared/i18n";
import {
  WorkspaceFrame,
  WorkspacePager,
  WorkspaceReadError,
  workspaceHref,
  type WorkspaceSearch,
} from "@/shared/ui/workspace";
import { WorkspaceLink } from "@/shared/ui/workspace-link";

import { ParticipantList } from "./ui/participant-list";

export async function WorkspaceParticipantsPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string; eventId: string }>;
  searchParams: Promise<WorkspaceSearch>;
}) {
  const { locale, eventId } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const event = listEventParticipantsPathSchema.safeParse({ eventId });
  if (!event.success) notFound();
  const search = await searchParams;
  const eventsPath = `/${locale}/workspace/events`;
  const path = `${eventsPath}/${event.data.eventId}/participants`;
  const t = await getTranslations({ locale, namespace: "Workspace" });
  const query = listEventParticipantsQuerySchema.safeParse({
    status: search.status,
    cursor: search.cursor,
  });
  const result = query.success
    ? await readPrivate((api) => api.listEventParticipants(event.data.eventId, query.data))
    : ({ kind: "invalidQuery" } as const);
  const activeStatus = query.data?.status;
  const messages = await getMessages({ locale });
  return (
    <WorkspaceFrame locale={locale} path={path} search={search} title={t("participants")}>
      <ButtonLink className="self-start" variant="outline" href={eventsPath}>
        <ArrowLeft aria-hidden="true" data-icon="inline-start" />
        {t("events")}
      </ButtonLink>
      {result.kind !== "ready" ? (
        <WorkspaceReadError kind={result.kind} locale={locale} resetHref={path} />
      ) : (
        <ParticipantList
          key={event.data.eventId}
          eventId={event.data.eventId}
          status={activeStatus ?? null}
          messages={messages.ParticipantCsvExport}
          before={
            <>
              <p className="text-sm text-muted-foreground">
                {t("capacityCount", {
                  occupied: result.data.occupied,
                  capacity: result.data.capacity,
                })}
              </p>
              {result.data.overCapacity && (
                <Alert variant="warning">
                  <TriangleAlert aria-hidden="true" />
                  <p>{t("overCapacity")}</p>
                </Alert>
              )}
              <nav aria-label={t("filter")} className="flex flex-wrap gap-2">
                {[undefined, ...registrationStatusSchema.options].map((status) => (
                  <WorkspaceLink
                    key={status ?? "all"}
                    variant={status === activeStatus ? "secondary" : "outline"}
                    aria-current={status === activeStatus ? "true" : undefined}
                    href={workspaceHref(path, { ...search, status, cursor: undefined })}
                  >
                    {status ? t(`registrationStatus.${status}`) : t("allStatuses")}
                  </WorkspaceLink>
                ))}
              </nav>
            </>
          }
        >
          {result.data.items.length ? (
            <Table label={t("participants")}>
              <thead>
                <tr>
                  <TableHead>{t("name")}</TableHead>
                  <TableHead>{t("email")}</TableHead>
                  <TableHead>{t("status")}</TableHead>
                </tr>
              </thead>
              <tbody>
                {result.data.items.map((participant) => (
                  <tr key={participant.registrationId}>
                    <TableRowHead>{participant.name}</TableRowHead>
                    <TableCell>{participant.email}</TableCell>
                    <TableCell>
                      <Badge variant={participant.status === "confirmed" ? "secondary" : "outline"}>
                        {t(`registrationStatus.${participant.status}`)}
                      </Badge>
                    </TableCell>
                  </tr>
                ))}
              </tbody>
            </Table>
          ) : (
            <p>{t("noParticipants")}</p>
          )}
          <WorkspacePager
            locale={locale}
            path={path}
            search={search}
            nextCursor={result.data.nextCursor}
          />
        </ParticipantList>
      )}
    </WorkspaceFrame>
  );
}
