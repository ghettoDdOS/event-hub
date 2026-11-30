"use client";

import { ApiClientError } from "@eventhub/api-client";
import { useRouter } from "next/navigation";
import { useEffect, useState, type ComponentProps } from "react";

import { createWebBrowserApi } from "../../../shared/api/browser";
import { AvailabilityValue, type Registration } from "./availability-value";

export function LiveAvailability({
  eventId,
  value,
  messages,
  detailMessages,
  startsAt,
  timeZone,
}: ComponentProps<typeof AvailabilityValue> & {
  eventId: string;
  startsAt: string;
  timeZone: string;
}) {
  const router = useRouter();
  const [refresh, setRefresh] = useState<{
    source: Registration | null;
    value: Registration | null;
  }>();

  useEffect(() => {
    const api = createWebBrowserApi();
    let current: AbortController | undefined;
    let stopped = false;
    const visible = () => document.visibilityState === "visible";
    function reload() {
      stopped = true;
      setRefresh({ source: value, value: null });
      router.refresh();
    }
    async function read() {
      if (stopped || current || !visible()) return;
      const controller = new AbortController();
      current = controller;
      try {
        const result = await api.getCatalogEventAvailability(eventId, {
          signal: controller.signal,
        });
        if (controller.signal.aborted) return;
        if (
          result.visibility === "withdrawn" ||
          result.registrationState === "withdrawn" ||
          result.startsAt !== startsAt ||
          result.timeZone !== timeZone
        ) {
          reload();
          return;
        }
        setRefresh({
          source: value,
          value: {
            state: result.registrationState,
            remainingPlaces: result.remainingPlaces,
          },
        });
      } catch (error) {
        if (controller.signal.aborted) return;
        if (error instanceof ApiClientError && error.kind === "problem" && error.status === 404) {
          reload();
        } else {
          setRefresh({ source: value, value: null });
        }
      } finally {
        if (current === controller) current = undefined;
      }
    }
    let timer: ReturnType<typeof setInterval> | undefined;
    function sync(immediate: boolean) {
      clearInterval(timer);
      if (visible()) {
        if (immediate) void read();
        timer = setInterval(() => void read(), 5000);
      } else {
        current?.abort();
        current = undefined;
      }
    }
    const onVisibility = () => sync(true);
    document.addEventListener("visibilitychange", onVisibility);
    sync(false);
    return () => {
      stopped = true;
      clearInterval(timer);
      current?.abort();
      document.removeEventListener("visibilitychange", onVisibility);
    };
  }, [eventId, router, startsAt, timeZone, value]);

  return (
    <AvailabilityValue
      value={refresh?.source === value ? refresh.value : value}
      messages={messages}
      detailMessages={detailMessages}
    />
  );
}
