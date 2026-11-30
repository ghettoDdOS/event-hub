"use client";

import type { ListCatalogEventsQuery } from "@eventhub/api-client/types";
import { useRouter } from "next/navigation";
import { useRef, useState, useTransition } from "react";

import type { Locale } from "../../../shared/i18n";
import { readCatalogPage } from "../api/list-action";
import type { CatalogFilters, CatalogMessages } from "../model/catalog";
import { mergeOptions, type CatalogOptions, type CatalogRead } from "../model/page";
import { catalogHref } from "../model/query";
import { CatalogScreen } from "./catalog-screen";

const emptyOptions = { cities: [], topics: [], cursor: null };

export function CatalogClient({
  locale,
  messages,
  filters,
  query,
  localeHref,
  initial,
  directory,
}: {
  locale: Locale;
  messages: CatalogMessages;
  filters: CatalogFilters;
  query: ListCatalogEventsQuery | null;
  localeHref: string;
  initial: CatalogRead;
  directory: CatalogOptions | null;
}) {
  const router = useRouter();
  const [navigating, startNavigation] = useTransition();
  const [pending, startRead] = useTransition();
  const [read, setRead] = useState(initial);
  const [positions, setPositions] = useState<(string | undefined)[]>([undefined]);
  const [options, setOptions] = useState(
    directory
      ? { cities: directory.cities, topics: directory.topics, cursor: directory.nextCursor }
      : emptyOptions,
  );
  const [loadingOptions, startOptions] = useTransition();
  const [optionError, setOptionError] = useState(false);
  const lastAttempt = useRef(positions);
  const page = read.kind === "ready" ? read.page : null;
  const cities = mergeOptions(options.cities, page?.cities ?? [], locale);
  const topics = mergeOptions(options.topics, page?.topics ?? [], locale);

  function changePage(path: (string | undefined)[]) {
    if (!query || pending) return;
    lastAttempt.current = path;
    startRead(async () => {
      try {
        const next = await readCatalogPage({ ...query, cursor: path.at(-1) });
        startRead(() => {
          setRead(next);
          setPositions(next.kind === "ready" && next.restarted ? [undefined] : path);
        });
      } catch {
        setRead({ kind: "error" });
      }
    });
  }

  function loadOptions() {
    const cursor = options.cursor;
    if (cursor === null || loadingOptions) return;
    startOptions(async () => {
      try {
        const result = await readCatalogPage({ locale, pageSize: 100, cursor });
        if (result.kind !== "ready") {
          setOptionError(true);
          return;
        }
        setOptions({
          cities: mergeOptions(result.restarted ? [] : options.cities, result.page.cities, locale),
          topics: mergeOptions(result.restarted ? [] : options.topics, result.page.topics, locale),
          cursor: result.page.nextCursor,
        });
        setOptionError(false);
      } catch {
        setOptionError(true);
      }
    });
  }

  return (
    <CatalogScreen
      locale={locale}
      localeHref={localeHref}
      messages={messages}
      filters={filters}
      cities={cities}
      topics={topics}
      results={
        pending || navigating
          ? { kind: "pending" }
          : page
            ? { kind: "ready", items: page.items, hasNext: page.nextCursor !== null }
            : { kind: read.kind === "invalid" ? "invalid" : "error" }
      }
      notice={
        optionError
          ? messages.filterOptionsError
          : read.kind === "ready" && read.restarted
            ? messages.restarted
            : undefined
      }
      onFiltersChange={(next) =>
        startNavigation(() => router.push(catalogHref(locale, next, query?.pageSize)))
      }
      onRetry={() => changePage(lastAttempt.current)}
      onNext={() => {
        if (page?.nextCursor) changePage([...positions, page.nextCursor]);
      }}
      onPrevious={positions.length > 1 ? () => changePage(positions.slice(0, -1)) : undefined}
      filterOptionsAction={
        options.cursor === null
          ? undefined
          : {
              run: loadOptions,
              pending: loadingOptions,
              label: messages.moreFilters,
            }
      }
    />
  );
}
