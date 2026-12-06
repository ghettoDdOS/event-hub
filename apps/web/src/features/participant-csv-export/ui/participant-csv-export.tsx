"use client";

import { ApiClientError, type EventHubClient } from "@eventhub/api-client";
import type { ParticipantCsvExport as ExportState } from "@eventhub/api-client/types";
import { Button } from "@eventhub/ui/button";
import { Download, FileDown, RefreshCw } from "lucide-react";
import { useEffect, useId, useMemo, useRef, useState } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import type en from "../../../shared/i18n/messages/en.json";

type Props = {
  eventId: ExportState["eventId"];
  status: ExportState["filterStatus"];
  messages: typeof en.ParticipantCsvExport;
  client?: EventHubClient;
  onAccessDenied?: () => void;
};

function accessDenied(error: unknown) {
  return error instanceof ApiClientError && [401, 403, 404].includes(error.status ?? 0);
}

function saveCsv(blob: Blob) {
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  try {
    link.href = url;
    link.download = "participants.csv";
    document.body.append(link);
    link.click();
  } finally {
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 0);
  }
}

export function ParticipantCsvExport(props: Props) {
  return <ExportControl key={props.eventId} {...props} />;
}

function ExportControl({ eventId, status, messages, client, onAccessDenied }: Props) {
  const api = useMemo(() => client ?? createWebBrowserApi(), [client]);
  const id = useId();
  const active = useRef<AbortController | null>(null);
  const [intent, setIntent] = useState<{ status: Props["status"]; key: string } | null>(null);
  const [job, setJob] = useState<ExportState | null>(null);
  const [pending, setPending] = useState<"create" | "download" | null>(null);
  const [error, setError] = useState<"access" | "unavailable" | null>(null);
  const [saved, setSaved] = useState(false);

  useEffect(() => () => active.current?.abort(), []);

  const jobId = job?.exportId;
  const jobStatus = job?.status;
  useEffect(() => {
    if (!jobId || jobStatus !== "preparing" || error) return;
    const controller = new AbortController();
    let stopped = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    async function poll() {
      try {
        const result = await api.getParticipantCsvExport(eventId, jobId!, {
          signal: controller.signal,
        });
        if (stopped) return;
        setJob(result);
        if (result.status === "preparing") timer = setTimeout(() => void poll(), 2000);
      } catch (failure) {
        if (!stopped) setError(accessDenied(failure) ? "access" : "unavailable");
      }
    }
    void poll();
    return () => {
      stopped = true;
      controller.abort();
      clearTimeout(timer);
    };
  }, [api, eventId, jobId, jobStatus, error]);

  async function create(retry: boolean) {
    if (active.current) return;
    const controller = new AbortController();
    active.current = controller;
    const command = retry && intent ? intent : { status, key: crypto.randomUUID() };
    setIntent(command);
    setPending("create");
    setJob(null);
    setError(null);
    setSaved(false);
    try {
      const csrf = await api.getCsrfContext({ signal: controller.signal });
      if (controller.signal.aborted) return;
      const result = await api.createParticipantCsvExport(
        eventId,
        { status: command.status },
        {
          csrfToken: csrf.token,
          idempotencyKey: command.key,
          signal: controller.signal,
        },
      );
      if (!controller.signal.aborted) {
        setIntent(null);
        setJob(result);
      }
    } catch (failure) {
      if (!controller.signal.aborted) setError(accessDenied(failure) ? "access" : "unavailable");
    } finally {
      if (active.current === controller) active.current = null;
      if (!controller.signal.aborted) setPending(null);
    }
  }

  async function download() {
    if (active.current || job?.status !== "ready" || !job.downloadAvailable) return;
    const controller = new AbortController();
    active.current = controller;
    setPending("download");
    setError(null);
    setSaved(false);
    try {
      const blob = await api.downloadParticipantCsvExport(eventId, job.exportId, {
        signal: controller.signal,
      });
      if (!controller.signal.aborted) {
        saveCsv(blob);
        setSaved(true);
      }
    } catch (failure) {
      if (controller.signal.aborted) return;
      if (failure instanceof ApiClientError && failure.status === 410) {
        setJob({ ...job, status: "expired", downloadAvailable: false });
      } else if (failure instanceof ApiClientError && failure.status === 409) {
        setJob({ ...job, status: "preparing", downloadAvailable: false });
      } else {
        if (accessDenied(failure)) setJob({ ...job, status: "failed", downloadAvailable: false });
        setError(accessDenied(failure) ? "access" : "unavailable");
      }
    } finally {
      if (active.current === controller) active.current = null;
      if (!controller.signal.aborted) setPending(null);
    }
  }

  const failure =
    error ??
    (job?.status === "failed"
      ? job.failureCode === "EXPORT_TOO_LARGE"
        ? "tooLarge"
        : job.failureCode === "EXPORT_ACCESS_REVOKED"
          ? "access"
          : "unavailable"
      : null);
  useEffect(() => {
    if (failure === "access") onAccessDenied?.();
  }, [failure, onAccessDenied]);
  const captured = job?.filterStatus ?? intent?.status;
  const scope =
    job || intent
      ? captured === "expired"
        ? messages.expiredFilter
        : captured
          ? messages[captured]
          : messages.all
      : null;
  const working = pending !== null || job?.status === "preparing";
  const action =
    pending === "create"
      ? messages.requesting
      : job?.status === "preparing"
        ? messages.preparing
        : intent
          ? messages.retry
          : job
            ? messages.again
            : messages.create;
  const buttonClass = "min-h-11 max-w-full shrink whitespace-normal h-auto py-2";

  return (
    <div role="group" aria-label={messages.label} className="min-w-0 max-w-full space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Button
          type="button"
          className={buttonClass}
          variant="outline"
          disabled={working || failure === "access"}
          aria-describedby={`${id}-status`}
          onClick={() => void create(Boolean(intent))}
        >
          <FileDown aria-hidden="true" data-icon="inline-start" />
          {action}
        </Button>
        {job?.status === "ready" && job.downloadAvailable && failure !== "access" && (
          <Button
            type="button"
            className={buttonClass}
            disabled={pending !== null}
            aria-describedby={`${id}-status`}
            onClick={() => void download()}
          >
            <Download aria-hidden="true" data-icon="inline-start" />
            {pending === "download" ? messages.downloading : messages.download}
          </Button>
        )}
        {job?.status === "preparing" && error === "unavailable" && (
          <Button
            type="button"
            className={buttonClass}
            variant="outline"
            onClick={() => setError(null)}
          >
            <RefreshCw aria-hidden="true" data-icon="inline-start" />
            {messages.refresh}
          </Button>
        )}
      </div>
      <p id={`${id}-status`} role="status" aria-label={messages.label} className="min-h-5">
        {saved ? messages.saved : job ? messages[job.status] : ""}
      </p>
      {scope && (
        <p className="text-muted-foreground">
          {messages.scope} <span>{scope}</span>
        </p>
      )}
      {failure && (
        <p role="alert" className="text-destructive">
          {messages[failure]}
        </p>
      )}
    </div>
  );
}
