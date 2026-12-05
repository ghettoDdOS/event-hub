"use client";

import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import { Alert } from "@eventhub/ui/alert";
import { Badge } from "@eventhub/ui/badge";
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
import { Table, TableCell, TableHead, TableRowHead } from "@eventhub/ui/table";
import { RefreshCw, RotateCcw } from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { createWebBrowserApi } from "@/shared/api/browser";
import type { Locale } from "@/shared/i18n";
import type en from "@/shared/i18n/messages/en.json";

type Operation = Awaited<ReturnType<EventHubClient["getOperationDiagnostics"]>>;
type Messages = typeof en.WorkspaceOperation;
type ReadFailure = "denied" | "signIn" | "unavailable";
type Result = "accepted" | "notRetryable" | "retryUncertain" | "retryUnavailable";

function accessFailure(error: unknown) {
  if (!(error instanceof ApiClientError)) return null;
  if (error.status === 401) return "signIn";
  if (error.status === 403 || error.status === 404) return "denied";
  return null;
}

export function OperationScreen({
  initial,
  locale,
  messages: t,
}: {
  initial: Operation;
  locale: Locale;
  messages: Messages;
}) {
  const [view, setView] = useState<Operation | ReadFailure>(initial);
  const [result, setResult] = useState<Result | null>(null);
  const [accepted, setAccepted] = useState(false);
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const cancel = useRef<HTMLButtonElement>(null);
  const refresh = useRef<HTMLButtonElement>(null);
  const inFlight = useRef<AbortController | null>(null);
  const retryKey = useRef<string | null>(null);
  const operationId = initial.operationId;
  useEffect(() => () => inFlight.current?.abort(), []);

  async function update(retry: boolean) {
    if (inFlight.current) return;
    const request = new AbortController();
    const { signal } = request;
    inFlight.current = request;
    setBusy(true);
    if (retry) setResult(null);
    try {
      const api = createWebBrowserApi();
      if (retry) {
        let submitted = false;
        try {
          const { token } = await api.getCsrfContext({ signal });
          if (signal.aborted) return;
          retryKey.current ??= crypto.randomUUID();
          submitted = true;
          await api.retryOriginalOperation(operationId, {
            csrfToken: token,
            idempotencyKey: retryKey.current,
            signal,
          });
          if (signal.aborted) return;
          retryKey.current = null;
          setAccepted(true);
          setResult("accepted");
        } catch (error) {
          if (signal.aborted) return;
          if (accessFailure(error)) throw error;
          if (error instanceof ApiClientError && error.status === 409) {
            retryKey.current = null;
            setResult("notRetryable");
          } else {
            // If the POST outcome is unknown, repeat only with the same key.
            setResult(submitted ? "retryUncertain" : "retryUnavailable");
          }
        }
        setOpen(false);
      }
      const current = await api.getOperationDiagnostics(operationId, { signal });
      if (!signal.aborted) setView(current);
    } catch (error) {
      if (signal.aborted) return;
      const failure = accessFailure(error);
      if (failure) {
        setResult(null);
        retryKey.current = null;
      }
      setOpen(false);
      setView(failure ?? "unavailable");
    } finally {
      if (!signal.aborted) {
        inFlight.current = null;
        setBusy(false);
      }
    }
  }

  const refreshButton = (
    <Button ref={refresh} variant="outline" aria-disabled={busy} onClick={() => void update(false)}>
      <RefreshCw aria-hidden="true" data-icon="inline-start" />
      {t.refresh}
    </Button>
  );
  const notice =
    result &&
    (result === "accepted" ? <p role="status">{t.accepted}</p> : <Alert>{t[result]}</Alert>);
  if (typeof view === "string") {
    return (
      <>
        <Alert>{t[view]}</Alert>
        {view === "unavailable" && (
          <>
            <div>{refreshButton}</div>
            {notice}
          </>
        )}
      </>
    );
  }

  const date = new Intl.DateTimeFormat(locale, {
    timeZone: "UTC",
    dateStyle: "medium",
    timeStyle: "short",
  });
  const latest = view.history[0];
  const canRequest =
    (view.stage === "planned" || view.stage === "started") &&
    (latest?.stage === "failed" || latest?.stage === "failure_reported");
  return (
    <>
      <dl className="grid gap-3 border-y border-border py-4 sm:grid-cols-3">
        <div>
          <dt className="text-sm text-muted-foreground">{t.operationId}</dt>
          <dd className="font-mono text-sm wrap-anywhere">{view.operationId}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t.kind}</dt>
          <dd>{t.kinds[view.kind]}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t.stage}</dt>
          <dd>
            <Badge variant="outline">{t.stages[view.stage]}</Badge>
          </dd>
        </div>
        {view.code && (
          <div className="sm:col-span-3">
            <dt className="text-sm text-muted-foreground">{t.reason}</dt>
            <dd>{t.reasons[view.code]}</dd>
          </div>
        )}
      </dl>
      <div className="flex flex-wrap gap-2">
        {refreshButton}
        {(canRequest || accepted) && (
          <Dialog
            open={open}
            onOpenChange={(value) => {
              if (!inFlight.current) setOpen(value);
            }}
          >
            <DialogTrigger render={<Button disabled={busy || accepted} />}>
              <RotateCcw aria-hidden="true" data-icon="inline-start" />
              {t.requestRetry}
            </DialogTrigger>
            <DialogContent
              showCloseButton={false}
              initialFocus={cancel}
              finalFocus={() => (busy || accepted ? refresh.current : true)}
            >
              <DialogHeader>
                <DialogTitle>{t.confirmTitle}</DialogTitle>
                <DialogDescription>{t.confirmDescription}</DialogDescription>
              </DialogHeader>
              <DialogFooter>
                <DialogClose
                  render={<Button ref={cancel} variant="outline" aria-disabled={busy} />}
                >
                  {t.cancel}
                </DialogClose>
                <Button aria-disabled={busy} onClick={() => void update(true)}>
                  <RotateCcw aria-hidden="true" data-icon="inline-start" />
                  {busy ? t.submitting : t.confirmRetry}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}
      </div>
      {notice}
      <section className="flex flex-col gap-3">
        <h2 className="text-lg font-semibold">{t.history}</h2>
        {view.history.length ? (
          <Table label={t.history}>
            <thead>
              <tr>
                <TableHead>{t.delivery}</TableHead>
                <TableHead>{t.stage}</TableHead>
                <TableHead>{t.reason}</TableHead>
                <TableHead>{t.updated}</TableHead>
              </tr>
            </thead>
            <tbody>
              {view.history.map((item, index) => (
                <tr key={`${item.mode}:${item.queuedAt}:${index}`}>
                  <TableRowHead>{t.modes[item.mode]}</TableRowHead>
                  <TableCell>{t.deliveryStages[item.stage]}</TableCell>
                  <TableCell>{item.code ? t.reasons[item.code] : t.noReason}</TableCell>
                  <TableCell>
                    <time dateTime={item.updatedAt}>
                      {date.format(new Date(item.updatedAt))} UTC
                    </time>
                  </TableCell>
                </tr>
              ))}
            </tbody>
          </Table>
        ) : (
          <p>{t.emptyHistory}</p>
        )}
        {view.historyTruncated && <p className="text-sm text-muted-foreground">{t.truncated}</p>}
      </section>
    </>
  );
}
