import "server-only";
import { getOperationDiagnosticsPathSchema } from "@eventhub/api-client/schemas";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound } from "next/navigation";

import { readPrivate } from "@/shared/api/private-read";
import { routing } from "@/shared/i18n";
import { type WorkspaceSearch, WorkspaceFrame, WorkspaceReadError } from "@/shared/ui/workspace";

import { OperationScreen } from "./ui/operation-screen";

export async function WorkspaceOperationPage({
  params,
  searchParams,
}: {
  params: Promise<{ locale: string; operationId: string }>;
  searchParams: Promise<WorkspaceSearch>;
}) {
  const { locale, operationId } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const path = getOperationDiagnosticsPathSchema.safeParse({ operationId });
  if (!path.success) notFound();
  const [result, messages, search] = await Promise.all([
    readPrivate((api) => api.getOperationDiagnostics(path.data.operationId)),
    getMessages({ locale }),
    searchParams,
  ]);
  return (
    <WorkspaceFrame
      locale={locale}
      path={`/${locale}/workspace/operations/${path.data.operationId}`}
      search={search}
      title={messages.WorkspaceOperation.title}
    >
      {result.kind === "ready" ? (
        <OperationScreen
          key={result.data.operationId}
          locale={locale}
          initial={result.data}
          messages={messages.WorkspaceOperation}
        />
      ) : (
        <WorkspaceReadError kind={result.kind} locale={locale} />
      )}
    </WorkspaceFrame>
  );
}
