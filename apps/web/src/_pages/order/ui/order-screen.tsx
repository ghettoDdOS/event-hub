"use client";

import { Button, ButtonLink } from "@eventhub/ui/button";
import { CreditCard, RefreshCw } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import { loginHref } from "../../../shared/auth/return-context";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { readOrder } from "../model/snapshot";

type Snapshot = Awaited<ReturnType<typeof readOrder>>;

export function OrderScreen({
  locale,
  orderId,
  initial,
  messages,
}: {
  locale: Locale;
  orderId: string;
  initial: Snapshot;
  messages: typeof en.Order;
}) {
  const [snapshot, setSnapshot] = useState(initial);
  const [poll, setPoll] = useState(
    initial.kind === "owned" && initial.order.state.status === "held",
  );
  const [busy, setBusy] = useState(false);
  const [returned, setReturned] = useState(false);
  const request = useRef<AbortController | null>(null);
  const visible = useRef<HTMLDivElement>(null);
  const orderPath = `/${locale}/orders/${orderId}`;
  const visitKey = `eventhub.payment.visit.${orderId}`;
  const update = useCallback(async () => {
    if (request.current || document.visibilityState !== "visible") return;
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    try {
      const result = await readOrder(createWebBrowserApi(), orderId, controller.signal);
      if (controller.signal.aborted) return;
      setSnapshot(result);
      if (result.kind !== "unavailable")
        setPoll(result.kind === "owned" && result.order.state.status === "held");
      if (result.kind === "guest") window.location.replace(loginHref(locale, orderPath));
    } finally {
      if (request.current === controller) {
        request.current = null;
        if (!controller.signal.aborted) setBusy(false);
      }
    }
  }, [locale, orderId, orderPath]);

  const order = snapshot.kind === "owned" ? snapshot.order : null;
  const payment = snapshot.kind === "owned" ? snapshot.payment : null;
  const abort = useCallback(() => {
    request.current?.abort();
    request.current = null;
  }, []);
  useEffect(() => {
    const timer = poll ? window.setInterval(() => void update(), 5000) : undefined;
    const resume = () => {
      if (document.visibilityState === "visible") {
        if (poll) void update();
      } else {
        abort();
        setBusy(false);
      }
    };
    document.addEventListener("visibilitychange", resume);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", resume);
    };
  }, [abort, poll, update]);
  useEffect(() => {
    let active = true;
    queueMicrotask(() => {
      if (!active) return;
      try {
        setReturned(window.sessionStorage.getItem(visitKey) === "1");
      } catch {
        // The API is always the source of the displayed order state.
      }
    });
    const content = visible.current;
    const hide = () => {
      abort();
      if (content) content.hidden = true;
    };
    const recheck = (event: PageTransitionEvent) => {
      if (event.persisted) window.location.reload();
    };
    window.addEventListener("pagehide", hide);
    window.addEventListener("pageshow", recheck);
    return () => {
      active = false;
      abort();
      window.removeEventListener("pagehide", hide);
      window.removeEventListener("pageshow", recheck);
    };
  }, [abort, visitKey]);

  function rememberGatewayVisit() {
    try {
      window.sessionStorage.setItem(visitKey, "1");
    } catch {
      // Payment is still available when browser storage is disabled.
    }
  }

  const status =
    order?.state.status === "held"
      ? payment?.status === "awaitingPayment" && returned
        ? "reconciling"
        : (payment?.status ?? "unavailable")
      : (order?.state.status ?? (snapshot.kind === "missing" ? "missing" : "unavailable"));
  return (
    <main className="mx-auto max-w-xl px-5 py-8 sm:px-8">
      <a href={`/${locale}`}>{messages.catalog}</a>
      <h1 id="content" tabIndex={-1} className="mt-6 text-2xl font-semibold">
        {messages.title}
      </h1>
      <div ref={visible} className="mt-5 grid gap-5">
        <div role="status" aria-atomic="true">
          <p>{messages[status]}</p>
        </div>
        {order && (
          <>
            <p>
              {messages.total}:{" "}
              <strong>
                {new Intl.NumberFormat(locale, {
                  style: "currency",
                  currency: order.price.currency,
                }).format(order.price.totalMinor / 100)}
              </strong>
            </p>
            <section className="border-t pt-4">
              <h2 className="font-semibold">{messages.participants}</h2>
              <ul className="mt-2 grid gap-2">
                {order.participants.map((person) => (
                  <li key={person.registrationId} className="break-words">
                    {person.name} <span className="block text-sm">{person.email}</span>
                  </li>
                ))}
              </ul>
            </section>
          </>
        )}
        <div className="flex flex-wrap gap-3">
          {payment?.status === "awaitingPayment" && (
            <ButtonLink
              href={payment.redirectUrl}
              onClick={rememberGatewayVisit}
              className="min-h-12"
            >
              <CreditCard aria-hidden="true" />
              {returned ? messages.returnToGateway : messages.pay}
            </ButtonLink>
          )}
          {snapshot.kind !== "missing" && snapshot.kind !== "guest" && (
            <Button
              type="button"
              variant="outline"
              className="min-h-12"
              disabled={busy}
              onClick={() => void update()}
            >
              <RefreshCw aria-hidden="true" />
              {messages.refresh}
            </Button>
          )}
        </div>
      </div>
    </main>
  );
}
