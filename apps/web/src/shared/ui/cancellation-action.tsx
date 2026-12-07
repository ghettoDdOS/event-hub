"use client";

import { ApiClientError } from "@eventhub/api-client";
import type {
  BookingCancellation,
  BookingCancellationInput,
  BookingCancellationPreview,
} from "@eventhub/api-client/types";
import { Button } from "@eventhub/ui/button";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from "@eventhub/ui/dialog";
import { useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "../api/browser";
import type { Locale } from "../i18n";
import type en from "../i18n/messages/en.json";

export type CancellationMessages = typeof en.Cancellation;
type Notice = "changed" | "unavailable" | "uncertain";

export function CancellationAction({
  orderId,
  input,
  locale,
  messages: t,
  showAmount = false,
  onAccepted,
  onDenied,
}: {
  orderId: string;
  input: BookingCancellationInput;
  locale: Locale;
  messages: CancellationMessages;
  showAmount?: boolean;
  onAccepted: (result: BookingCancellation) => void;
  onDenied: () => void;
}) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<BookingCancellationPreview | null>(null);
  const [notice, setNotice] = useState<Notice | null>(null);
  const [accepted, setAccepted] = useState<BookingCancellation | null>(null);
  const request = useRef<AbortController | null>(null);
  const attemptKey = useRef<string | null>(null);
  const keep = useRef<HTMLButtonElement>(null);
  const receipt = useRef<HTMLDivElement>(null);
  useEffect(() => () => request.current?.abort(), []);
  useEffect(() => {
    if (accepted) receipt.current?.focus();
  }, [accepted]);

  async function run(confirm = false) {
    if (request.current || (confirm && !preview)) return;
    const controller = new AbortController();
    const { signal } = controller;
    request.current = controller;
    setBusy(true);
    setNotice(null);
    let submitted = false;
    const api = createWebBrowserApi();
    try {
      const { token } = await api.getCsrfContext({ signal });
      if (signal.aborted) return;
      if (confirm && preview) {
        attemptKey.current ??= crypto.randomUUID();
        submitted = true;
        try {
          const result = await api.confirmBookingCancellation(orderId, input, {
            csrfToken: token,
            previewToken: preview.previewToken,
            idempotencyKey: attemptKey.current,
            signal,
          });
          if (signal.aborted) return;
          setAccepted(result);
          setOpen(false);
          onAccepted(result);
          return;
        } catch (error) {
          if (
            !(error instanceof ApiClientError) ||
            error.problem?.code !== "CANCELLATION_PREVIEW_STALE"
          )
            throw error;
          attemptKey.current = null;
          setPreview(null);
          submitted = false;
          setNotice("changed");
        }
      }
      const current = await api.previewBookingCancellation(orderId, input, {
        csrfToken: token,
        signal,
      });
      if (!signal.aborted) setPreview(current);
    } catch (error) {
      if (signal.aborted) return;
      if (error instanceof ApiClientError && [401, 403, 404].includes(error.status ?? 0)) {
        setOpen(false);
        onDenied();
      } else if (
        confirm &&
        attemptKey.current &&
        !(submitted && error instanceof ApiClientError && error.status === 409)
      ) {
        setNotice("uncertain");
      } else {
        attemptKey.current = null;
        setPreview(null);
        setNotice("unavailable");
      }
    } finally {
      request.current = null;
      if (!signal.aborted) setBusy(false);
    }
  }

  if (accepted)
    return (
      <div role="status" tabIndex={-1} ref={receipt}>
        <p>{input.scope === "whole" ? t.orderReleased : t.placeReleased}</p>
        {(accepted.refund.status === "processing" ||
          accepted.refund.status === "awaitingPaymentResolution") && (
          <p>{t.refund[accepted.refund.status]}</p>
        )}
      </div>
    );

  return (
    <Dialog
      open={open}
      onOpenChange={(value) => {
        if (request.current) return;
        setOpen(value);
        if (value && !attemptKey.current) {
          setPreview(null);
          void run();
        }
      }}
    >
      <DialogTrigger render={<Button type="button" variant="outline" />}>
        {input.scope === "whole" ? t.cancelOrder : t.cancelRegistration}
      </DialogTrigger>
      <DialogContent showCloseButton={false} initialFocus={keep}>
        <DialogHeader>
          <DialogTitle>{t.title}</DialogTitle>
          <DialogDescription>{t.description}</DialogDescription>
        </DialogHeader>
        <div role="status" aria-atomic="true" className="space-y-2">
          {busy ? (
            <p>{t.pending}</p>
          ) : preview ? (
            <>
              <p>{t.places.replace("{count}", String(preview.registrationIds.length))}</p>
              <p>{t.refund[preview.refund.status]}</p>
              {showAmount && preview.refund.amountMinor !== undefined && (
                <p>
                  {t.amount}{" "}
                  {new Intl.NumberFormat(locale, { style: "currency", currency: "RUB" }).format(
                    preview.refund.amountMinor / 100,
                  )}
                </p>
              )}
            </>
          ) : null}
        </div>
        {notice && <p role="alert">{t[notice]}</p>}
        <DialogFooter>
          <DialogClose render={<Button ref={keep} variant="outline" aria-disabled={busy} />}>
            {t.keep}
          </DialogClose>
          {preview ? (
            <Button
              type="button"
              variant="destructive"
              aria-disabled={busy}
              onClick={() => void run(true)}
            >
              {t.confirm}
            </Button>
          ) : !busy ? (
            <Button type="button" variant="outline" onClick={() => void run()}>
              {t.reload}
            </Button>
          ) : null}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
