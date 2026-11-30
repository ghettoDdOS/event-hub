import { Badge } from "@eventhub/ui/badge";
import { CircleCheckIcon, CircleMinusIcon, Clock3Icon } from "lucide-react";

import type { CatalogMessages, RegistrationState } from "../model/catalog";

export function RegistrationBadge({
  state,
  messages,
}: {
  state: RegistrationState;
  messages: CatalogMessages;
}) {
  const Icon =
    state === "open" ? CircleCheckIcon : state === "notOpen" ? Clock3Icon : CircleMinusIcon;
  return (
    <Badge variant={state === "open" ? "secondary" : "outline"}>
      <Icon aria-hidden="true" />
      {messages[state]}
    </Badge>
  );
}
