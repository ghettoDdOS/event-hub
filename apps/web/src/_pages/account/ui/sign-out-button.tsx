"use client";

import type { EventHubClient } from "@eventhub/api-client";
import { Button } from "@eventhub/ui/button";
import { LogOut } from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type en from "../../../shared/i18n/messages/en.json";

function continueTo(destination: string) {
  window.location.replace(destination);
}

export function SignOutButton({
  messages,
  destination,
  client,
  onSuccess = continueTo,
}: {
  messages: typeof en.SignOut;
  destination: string;
  client?: Pick<EventHubClient, "getCsrfContext" | "logoutAccount">;
  onSuccess?: (destination: string) => void;
}) {
  const active = useRef<AbortController | null>(null);
  const [pending, setPending] = useState(false);
  const [failed, setFailed] = useState(false);
  useEffect(() => () => active.current?.abort(), []);

  async function signOut() {
    if (active.current) return;
    const controller = new AbortController();
    const { signal } = controller;
    active.current = controller;
    setPending(true);
    setFailed(false);
    try {
      const api = client ?? createWebBrowserApi();
      const { token } = await api.getCsrfContext({ signal });
      await api.logoutAccount({ csrfToken: token, signal });
      if (!signal.aborted) onSuccess(destination);
    } catch {
      if (!signal.aborted) setFailed(true);
    } finally {
      active.current = null;
      if (!signal.aborted) setPending(false);
    }
  }

  return (
    <div className="flex flex-col items-start gap-2">
      <Button
        type="button"
        variant="outline"
        disabled={pending}
        className="min-h-12"
        onClick={() => void signOut()}
      >
        <LogOut aria-hidden="true" data-icon="inline-start" />
        {pending ? messages.pending : messages.submit}
      </Button>
      {failed && <p role="alert">{messages.error}</p>}
    </div>
  );
}
