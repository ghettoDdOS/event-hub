"use client";

import type { OwnRegistrationPage } from "@eventhub/api-client/types";
import { Badge } from "@eventhub/ui/badge";
import { useState } from "react";

import type { Locale } from "@/shared/i18n";
import { CancellationAction, type CancellationMessages } from "@/shared/ui/cancellation-action";

type Registration = OwnRegistrationPage["items"][number];

export function RegistrationStatus({
  orderId,
  registrationId,
  statusLabel,
  cancelledLabel,
  refundLabel,
  deniedLabel,
  locale,
  messages,
}: Pick<Registration, "orderId" | "registrationId"> & {
  statusLabel: string;
  cancelledLabel: string;
  refundLabel?: string;
  deniedLabel: string;
  locale: Locale;
  messages: CancellationMessages;
}) {
  const [status, setStatus] = useState<"initial" | "cancelled" | "denied">("initial");
  if (status === "denied") return <p role="alert">{deniedLabel}</p>;
  return (
    <div className="flex flex-wrap items-start gap-2 sm:justify-end">
      <Badge variant="outline">{status === "cancelled" ? cancelledLabel : statusLabel}</Badge>
      {status === "initial" && refundLabel && <Badge variant="outline">{refundLabel}</Badge>}
      <CancellationAction
        orderId={orderId}
        input={{ scope: "selected", registrationIds: [registrationId] }}
        locale={locale}
        messages={messages}
        onAccepted={() => setStatus("cancelled")}
        onDenied={() => setStatus("denied")}
      />
    </div>
  );
}
