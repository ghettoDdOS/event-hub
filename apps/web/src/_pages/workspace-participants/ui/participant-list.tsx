"use client";

import type { ParticipantCsvExport as ExportState } from "@eventhub/api-client/types";
import { Alert } from "@eventhub/ui/alert";
import { useCallback, useState, type ReactNode } from "react";

import { ParticipantCsvExport } from "@/features/participant-csv-export";
import type en from "@/shared/i18n/messages/en.json";

export function ParticipantList({
  eventId,
  status,
  messages,
  before,
  children,
}: {
  eventId: ExportState["eventId"];
  status: ExportState["filterStatus"];
  messages: typeof en.ParticipantCsvExport;
  before: ReactNode;
  children: ReactNode;
}) {
  const [denied, setDenied] = useState(false);
  const denyAccess = useCallback(() => setDenied(true), []);

  if (denied) return <Alert>{messages.access}</Alert>;

  return (
    <>
      {before}
      <ParticipantCsvExport
        eventId={eventId}
        status={status}
        messages={messages}
        onAccessDenied={denyAccess}
      />
      {children}
    </>
  );
}
