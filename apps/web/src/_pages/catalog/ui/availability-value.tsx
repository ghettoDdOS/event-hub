import type en from "../../../shared/i18n/messages/en.json";
import type { CatalogMessages, RegistrationState } from "../model/catalog";
import { RegistrationBadge } from "./registration-badge";

export type Registration = { state: RegistrationState; remainingPlaces: number };

export function AvailabilityValue({
  value,
  messages,
  detailMessages: t,
}: {
  value: Registration | null;
  messages: CatalogMessages;
  detailMessages: typeof en.EventDetail;
}) {
  return (
    <>
      {value ? (
        <>
          <RegistrationBadge state={value.state} messages={messages} />
          {value.state === "open" && (
            <small>
              {t.remaining} {value.remainingPlaces}
            </small>
          )}
        </>
      ) : (
        t.availabilityUnavailable
      )}
    </>
  );
}
