"use client";

import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import type { BookingOrder, OrderPaymentStatus } from "@eventhub/api-client/types";
import { Button, ButtonLink } from "@eventhub/ui/button";
import { RefreshCwIcon } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import {
  CancellationAction,
  type CancellationMessages,
} from "../../../shared/ui/cancellation-action";

export function OrderStatus({
  initial,
  locale,
  messages: t,
  cancellation,
  client,
}: {
  initial: BookingOrder;
  locale: Locale;
  messages: typeof en.Order;
  cancellation?: CancellationMessages;
  client?: Pick<EventHubClient, "getBookingOrder" | "getOrderPayment">;
}) {
  const [order, setOrder] = useState(initial);
  const [payment, setPayment] = useState<OrderPaymentStatus | null>(null);
  const [failure, setFailure] = useState<"error" | "sessionExpired" | "notFound" | null>(null);
  const [pending, setPending] = useState(false);
  const [wholeReleased, setWholeReleased] = useState(false);
  const request = useRef<AbortController | null>(null);
  const read = useCallback(async () => {
    if (request.current || document.visibilityState !== "visible") return;
    const controller = new AbortController();
    request.current = controller;
    setPending(true);
    try {
      const api = client ?? createWebBrowserApi();
      const fresh = await api.getBookingOrder(initial.orderId, { signal: controller.signal });
      if (controller.signal.aborted) return;
      setOrder(fresh);
      setFailure(null);
      if (fresh.state.status === "held" && fresh.price.totalMinor > 0) {
        const current = await api.getOrderPayment(initial.orderId, { signal: controller.signal });
        if (!controller.signal.aborted) setPayment(current);
      } else setPayment(null);
    } catch (error) {
      if (!controller.signal.aborted) {
        setPayment(null);
        setFailure(
          error instanceof ApiClientError && error.status === 401
            ? "sessionExpired"
            : error instanceof ApiClientError && error.status === 404
              ? "notFound"
              : "error",
        );
      }
    } finally {
      if (request.current === controller) request.current = null;
      if (!controller.signal.aborted) setPending(false);
    }
  }, [client, initial.orderId]);
  const held = order.state.status === "held";
  const blocked = failure === "sessionExpired" || failure === "notFound";
  const denyCancellation = () => {
    request.current?.abort();
    request.current = null;
    setFailure("notFound");
  };
  useEffect(() => {
    if (!held || blocked) return;
    const startup = setTimeout(() => void read(), 0);
    const timer = setInterval(() => void read(), 5000);
    function visibility() {
      if (document.visibilityState === "visible") void read();
      else {
        request.current?.abort();
        request.current = null;
      }
    }
    document.addEventListener("visibilitychange", visibility);
    return () => {
      clearInterval(timer);
      clearTimeout(startup);
      request.current?.abort();
      request.current = null;
      document.removeEventListener("visibilitychange", visibility);
    };
  }, [held, blocked, read]);
  useEffect(() => () => request.current?.abort(), []);

  const price = new Intl.NumberFormat(locale, { style: "currency", currency: "RUB" }).format(
    order.price.totalMinor / 100,
  );
  const paymentHref =
    !pending &&
    !failure &&
    order.state.status === "held" &&
    payment?.state.status === "awaitingPayment" &&
    payment.holdExpiresAt === order.state.holdExpiresAt &&
    Date.parse(payment.serverNow) < Date.parse(payment.holdExpiresAt) &&
    Date.parse(order.serverNow) < Date.parse(order.state.holdExpiresAt)
      ? payment.state.redirectUrl
      : null;
  if (failure === "sessionExpired" || failure === "notFound")
    return (
      <div className="space-y-5">
        <p role="alert">{t[failure]}</p>
        {failure === "sessionExpired" && (
          <ButtonLink
            className="min-h-12"
            href={`/${locale}/sign-in?${new URLSearchParams({ next: `/${locale}/orders/${initial.orderId}` })}`}
          >
            {t.signIn}
          </ButtonLink>
        )}
      </div>
    );
  return (
    <div className="max-w-2xl space-y-6">
      <div role="status" aria-atomic="true" className="space-y-2 border-y py-5">
        <p className="text-xl font-semibold">{t[order.state.status]}</p>
        {held && payment && <p>{t[payment.state.status]}</p>}
      </div>
      <p className="text-sm break-all">{order.orderId}</p>
      <ul className="divide-y">
        {order.participants.map((participant) => (
          <li key={participant.registrationId} className="py-3">
            <strong>{participant.name}</strong>
            <p className="break-all text-muted-foreground">{participant.email}</p>
            {cancellation &&
              order.state.status === "confirmed" &&
              participant.allowedActions.includes("cancelRegistration") && (
                <CancellationAction
                  orderId={order.orderId}
                  input={{ scope: "selected", registrationIds: [participant.registrationId] }}
                  locale={locale}
                  messages={cancellation}
                  showAmount
                  onAccepted={() => void read()}
                  onDenied={denyCancellation}
                />
              )}
          </li>
        ))}
      </ul>
      <p className="flex flex-wrap justify-between gap-3">
        <span>{t.total}</span>
        <strong>{price}</strong>
      </p>
      {"holdExpiresAt" in order.state && (
        <p>
          {t.deadline}:{" "}
          <time dateTime={order.state.holdExpiresAt}>
            {new Intl.DateTimeFormat(locale, {
              year: "numeric",
              month: "long",
              day: "numeric",
              hour: "numeric",
              minute: "2-digit",
              timeZone: "UTC",
              timeZoneName: "short",
            }).format(new Date(order.state.holdExpiresAt))}
          </time>
        </p>
      )}
      {failure && <p role="alert">{t.error}</p>}
      {paymentHref && (
        <ButtonLink href={paymentHref} rel="noreferrer" className="min-h-12">
          {t.pay} {price}
        </ButtonLink>
      )}
      <div className="flex flex-wrap gap-3">
        {cancellation &&
          (wholeReleased || (held && order.allowedActions.includes("cancelOrder"))) && (
            <CancellationAction
              orderId={order.orderId}
              input={{ scope: "whole" }}
              locale={locale}
              messages={cancellation}
              showAmount
              onAccepted={() => {
                request.current?.abort();
                request.current = null;
                setPending(false);
                setPayment(null);
                setWholeReleased(true);
                setOrder((current) => ({
                  ...current,
                  state: { status: "cancelled" },
                  allowedActions: [],
                }));
              }}
              onDenied={denyCancellation}
            />
          )}
        <Button
          type="button"
          variant="outline"
          className="min-h-12 min-w-12"
          title={t.refresh}
          aria-label={t.refresh}
          disabled={pending}
          onClick={() => void read()}
        >
          <RefreshCwIcon aria-hidden="true" />
        </Button>
        <ButtonLink
          variant="outline"
          className="min-h-12"
          href={`/${locale}/events/${order.eventId}`}
        >
          {t.back}
        </ButtonLink>
      </div>
    </div>
  );
}
