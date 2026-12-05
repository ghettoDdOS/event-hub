"use client";

import { useSyncExternalStore } from "react";

const subscribe = () => () => {};
const localZone = () => Intl.DateTimeFormat().resolvedOptions().timeZone;
const serverZone = () => null;

export function LocalTime({
  instant,
  venueZone,
  locale,
  label,
}: {
  instant: string;
  venueZone: string;
  locale: string;
  label: string;
}) {
  const zone = useSyncExternalStore(subscribe, localZone, serverZone);
  if (!zone || zone === venueZone) return null;
  const date = new Date(instant);
  const format = (timeZone: string) =>
    new Intl.DateTimeFormat(locale, {
      dateStyle: "medium",
      timeStyle: "short",
      timeZone,
    }).format(date);
  const local = format(zone);
  if (local === format(venueZone)) return null;

  return (
    <p>
      <span>{label}</span> <time dateTime={instant}>{local}</time>
    </p>
  );
}
