import "server-only";
import { listOwnOrdersQuerySchema } from "@eventhub/api-client/schemas";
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

export async function WorkspaceOrdersPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string }>;
  searchParams: Promise<WorkspaceSearch>;
}) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const search = await searchParams;
  const path = `/${locale}/workspace/orders`;
  const [t, workspace] = await Promise.all([
    getTranslations({ locale, namespace: "WorkspaceOrders" }),
    getTranslations({ locale, namespace: "Workspace" }),
  ]);
  const query = listOwnOrdersQuerySchema.safeParse({ cursor: search.cursor });
  const result = query.success
    ? await readPrivate((api) => api.listOwnOrders(query.data))
    : ({ kind: "invalidQuery" } as const);
  const date = new Intl.DateTimeFormat(locale, {
    timeZone: "UTC",
    dateStyle: "medium",
    timeStyle: "short",
  });
  return (
    <WorkspaceFrame locale={locale} path={path} search={search} title={t("title")}>
      {result.kind !== "ready" ? (
        <WorkspaceReadError kind={result.kind} locale={locale} resetHref={path} />
      ) : (
        <>
          {result.data.items.length ? (
            <ul className="divide-y divide-border border-y border-border">
              {result.data.items.map((order) => {
                const formattedPrice = new Intl.NumberFormat(locale, {
                  style: "currency",
                  currency: order.price.currency,
                }).format(order.price.totalMinor / 100);
                return (
                  <li
                    key={order.orderId}
                    className="grid gap-2 py-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:gap-x-5"
                  >
                    <a
                      className="font-semibold underline wrap-anywhere"
                      href={`/${locale}/orders/${order.orderId}`}
                    >
                      {t("order", { id: order.orderId })}
                    </a>
                    <p className="font-medium tabular-nums sm:justify-self-end">{formattedPrice}</p>
                    <time className="text-sm text-muted-foreground" dateTime={order.createdAt}>
                      {workspace("utc", { time: date.format(new Date(order.createdAt)) })}
                    </time>
                    <div className="flex flex-wrap gap-2 sm:justify-end">
                      <Badge variant="outline">
                        {workspace(`registrationStatus.${order.status}`)}
                      </Badge>
                      <Badge variant="secondary">{t(`payment.${order.paymentStatus}`)}</Badge>
                      {order.refundProcessing && (
                        <Badge variant="outline">{t("refundProcessing")}</Badge>
                      )}
                    </div>
                  </li>
                );
              })}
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
