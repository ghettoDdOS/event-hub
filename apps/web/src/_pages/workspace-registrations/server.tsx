import "server-only";
import { listOwnRegistrationsQuerySchema } from "@eventhub/api-client/schemas";
import { Badge } from "@eventhub/ui/badge";
import { hasLocale } from "next-intl";
import { getMessages, getTranslations } from "next-intl/server";
import { notFound } from "next/navigation";

import { readPrivate } from "@/shared/api/private-read";
import { routing } from "@/shared/i18n";
import {
  WorkspaceFrame,
  WorkspacePager,
  WorkspaceReadError,
  type WorkspaceSearch,
} from "@/shared/ui/workspace";

import { LocalTime } from "./ui/local-time";
import { RegistrationStatus } from "./ui/registration-status";

export async function WorkspaceRegistrationsPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<WorkspaceSearch>;
}) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const search = await searchParams;
  const path = `/${locale}/workspace/registrations`;
  const [t, workspace, { Cancellation: cancellation }] = await Promise.all([
    getTranslations({ locale, namespace: "WorkspaceRegistrations" }),
    getTranslations({ locale, namespace: "Workspace" }),
    getMessages({ locale }),
  ]);
  const query = listOwnRegistrationsQuerySchema.safeParse({
    cursor: search.cursor,
    includeVenueTimeZone: true,
  });
  const result = query.success
    ? await readPrivate((api) => api.listOwnRegistrations(query.data))
    : ({ kind: "invalidQuery" } as const);
  return (
    <WorkspaceFrame locale={locale} path={path} search={search} title={t("title")}>
      {result.kind !== "ready" ? (
        <WorkspaceReadError kind={result.kind} locale={locale} resetHref={path} />
      ) : (
        <>
          {result.data.items.length ? (
            <ul className="divide-y divide-border border-y border-border">
              {result.data.items.map((registration) => (
                <li
                  key={registration.registrationId}
                  className="grid gap-2 py-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:gap-x-5"
                >
                  <h2 className="font-semibold wrap-anywhere">
                    {t("registration", { id: registration.registrationId })}
                  </h2>
                  {registration.allowedActions.includes("cancelRegistration") ? (
                    <RegistrationStatus
                      orderId={registration.orderId}
                      registrationId={registration.registrationId}
                      statusLabel={workspace(`registrationStatus.${registration.status}`)}
                      cancelledLabel={workspace("registrationStatus.cancelled")}
                      refundLabel={
                        registration.refundStatus === "none"
                          ? undefined
                          : t(`refundStatus.${registration.refundStatus}`)
                      }
                      deniedLabel={workspace("denied")}
                      locale={locale}
                      messages={cancellation}
                    />
                  ) : (
                    <div className="flex flex-wrap gap-2 sm:justify-end">
                      <Badge variant="outline">
                        {workspace(`registrationStatus.${registration.status}`)}
                      </Badge>
                      {registration.refundStatus !== "none" && (
                        <Badge variant="outline">
                          {t(`refundStatus.${registration.refundStatus}`)}
                        </Badge>
                      )}
                    </div>
                  )}
                  <div className="text-sm text-muted-foreground">
                    <p>
                      <span>{t(registration.eventTimeZone ? "venueTime" : "startsAt")}</span>{" "}
                      <time dateTime={registration.eventStartsAt}>
                        {new Intl.DateTimeFormat(locale, {
                          timeZone: registration.eventTimeZone ?? "UTC",
                          year: "numeric",
                          month: "short",
                          day: "numeric",
                          hour: "numeric",
                          minute: "numeric",
                          timeZoneName: registration.eventTimeZone ? "shortOffset" : undefined,
                        }).format(new Date(registration.eventStartsAt))}
                        {!registration.eventTimeZone && " UTC"}
                      </time>
                    </p>
                    {registration.eventTimeZone && (
                      <LocalTime
                        instant={registration.eventStartsAt}
                        venueZone={registration.eventTimeZone}
                        locale={locale}
                        label={t("localTime")}
                      />
                    )}
                  </div>
                </li>
              ))}
            </ul>
          ) : (
            <p>{t("empty")}</p>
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
