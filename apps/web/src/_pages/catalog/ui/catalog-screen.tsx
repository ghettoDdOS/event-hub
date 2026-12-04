import { Button, ButtonLink } from "@eventhub/ui/button";
import { cn } from "@eventhub/ui/cn";
import { Empty, EmptyDescription, EmptyTitle } from "@eventhub/ui/empty";
import {
  ArrowDownRightIcon,
  ArrowLeftIcon,
  ArrowRightIcon,
  ArrowUpRightIcon,
  CalendarDaysIcon,
  CalendarSearchIcon,
  MapPinIcon,
  RotateCcwIcon,
} from "lucide-react";
import { useRef } from "react";

import type { Locale } from "../../../shared/i18n";
import {
  calendarDate,
  emptyFilters,
  eventPrice,
  groupByVenueDay,
  venueTime,
  type CatalogEntry,
  type CatalogFilters as Criteria,
  type CatalogMessages,
  type CatalogResults,
  type FilterOption,
} from "../model/catalog";
import { CatalogFilters } from "./catalog-filters";
import { RegistrationBadge } from "./registration-badge";
import { SignalShell } from "./signal-shell";

import styles from "./signal.module.css";

function EventRow({
  item,
  locale,
  messages,
}: {
  item: CatalogEntry;
  locale: Locale;
  messages: CatalogMessages;
}) {
  return (
    <li className={styles.row}>
      <time className={styles.rowTime} dateTime={item.startsAt}>
        {venueTime(item.startsAt, item.timeZone, locale)}
      </time>
      <div className={styles.eventName}>
        <h4>
          <a href={item.href} id={`event-${item.id}`}>
            {item.title}
          </a>
        </h4>
        <div className={styles.rowMeta}>
          <span>
            <MapPinIcon aria-hidden="true" />
            {item.city}
          </span>
          {item.topics.map((topic, index) => (
            <span key={`${topic}-${index}`}>{topic}</span>
          ))}
        </div>
      </div>
      <strong className={styles.rowPrice}>
        {eventPrice(item.priceMinor, locale, messages.free)}
      </strong>
      <RegistrationBadge state={item.availability} messages={messages} />
      <span className={styles.rowArrow} aria-hidden="true">
        <ArrowUpRightIcon />
      </span>
    </li>
  );
}

export function CatalogScreen({
  locale,
  messages,
  localeHref,
  filters,
  cities,
  topics,
  results,
  onFiltersChange,
  onRetry,
  onNext,
  onPrevious,
  notice,
  filterOptionsAction,
}: {
  locale: Locale;
  messages: CatalogMessages;
  localeHref: string;
  filters: Criteria;
  cities: readonly FilterOption[];
  topics: readonly FilterOption[];
  results: CatalogResults;
  onFiltersChange: (filters: Criteria) => void;
  onRetry: () => void;
  onNext: () => void;
  onPrevious?: () => void;
  notice?: string;
  filterOptionsAction?: { run: () => void; pending: boolean; label: string };
}) {
  const search = useRef<HTMLInputElement>(null);
  const groups = groupByVenueDay(results.kind === "ready" ? results.items : []);
  const status =
    results.kind === "pending"
      ? messages.loading
      : results.kind === "error" || results.kind === "invalid"
        ? results.kind === "invalid"
          ? messages.invalidFilters
          : messages.error
        : results.items.length
          ? `${messages.shown} ${results.items.length}`
          : messages.empty;
  const hasFilters = Object.values(filters).some(Boolean);
  const firstDay = groups[0]?.[0];
  const lastDay = groups.at(-1)?.[0];
  const month = (day: string) => calendarDate(day, locale, { month: "long", year: "numeric" });
  function reset() {
    onFiltersChange(emptyFilters);
    search.current?.focus();
  }
  return (
    <SignalShell
      locale={locale}
      localeHref={localeHref}
      languageLabel={messages.language}
      accountLabel={messages.account}
    >
      <main id="content">
        <div className={styles.poster}>
          <div className={styles.wrap}>
            <h1>{messages.title}</h1>
            <p>{messages.subtitle}</p>
            {firstDay && lastDay && (
              <div className={styles.period}>
                <CalendarDaysIcon aria-hidden="true" />
                {firstDay.slice(0, 7) === lastDay.slice(0, 7) ? (
                  <time dateTime={firstDay.slice(0, 7)}>{month(firstDay)}</time>
                ) : (
                  <span>
                    {month(firstDay)} &ndash; {month(lastDay)}
                  </span>
                )}
              </div>
            )}
          </div>
        </div>
        <div className={cn(styles.wrap, styles.workspace)}>
          <CatalogFilters
            locale={locale}
            messages={messages}
            filters={filters}
            cities={cities}
            topics={topics}
            apply={onFiltersChange}
            searchRef={search}
          />
          {filterOptionsAction && (
            <Button
              variant="ghost"
              disabled={filterOptionsAction.pending}
              onClick={filterOptionsAction.run}
            >
              {filterOptionsAction.label}
            </Button>
          )}
          <section aria-labelledby="schedule-title">
            <div className={styles.scheduleHeader}>
              <h2 id="schedule-title">{messages.schedule}</h2>
              <p role="status" aria-atomic="true">
                {notice ? `${notice} ${status}` : status}
              </p>
              {groups.length > 0 && (
                <nav aria-label={messages.dayNavigation} className={styles.dayNav}>
                  {groups.map(([day]) => (
                    <ButtonLink key={day} variant="ghost" href={`#day-${day}`}>
                      {calendarDate(day, locale, { day: "numeric", month: "short" })}
                      <ArrowDownRightIcon data-icon="inline-end" aria-hidden="true" />
                    </ButtonLink>
                  ))}
                </nav>
              )}
              {hasFilters && groups.length > 0 && (
                <Button variant="outline" className={styles.control} onClick={reset}>
                  {messages.clear}
                </Button>
              )}
            </div>
            {results.kind === "error" ? (
              <Empty>
                <Button className={styles.control} onClick={onRetry}>
                  <RotateCcwIcon data-icon="inline-start" aria-hidden="true" />
                  {messages.retry}
                </Button>
              </Empty>
            ) : results.kind === "invalid" || (results.kind === "ready" && groups.length === 0) ? (
              <Empty>
                <CalendarSearchIcon aria-hidden="true" />
                <EmptyTitle>
                  {results.kind === "invalid" ? messages.invalidFilters : messages.empty}
                </EmptyTitle>
                {(hasFilters || results.kind === "invalid") && (
                  <>
                    <EmptyDescription>{messages.emptyHint}</EmptyDescription>
                    <Button variant="outline" className={styles.control} onClick={reset}>
                      {messages.clear}
                    </Button>
                  </>
                )}
              </Empty>
            ) : (
              <div aria-busy={results.kind === "pending"}>
                {groups.map(([day, items]) => (
                  <div key={day} className={styles.day}>
                    <h3
                      id={`day-${day}`}
                      className={styles.date}
                      tabIndex={-1}
                      aria-label={calendarDate(day, locale, {
                        day: "numeric",
                        month: "long",
                        year: "numeric",
                      })}
                    >
                      <time dateTime={day}>
                        <strong>{Number(day.slice(-2))}</strong>{" "}
                        {calendarDate(day, locale, { month: "short" })}
                      </time>
                      <small>{calendarDate(day, locale, { weekday: "long" })}</small>
                    </h3>
                    <ul className={styles.eventList} role="list">
                      {items.map((item) => (
                        <EventRow key={item.id} item={item} locale={locale} messages={messages} />
                      ))}
                    </ul>
                  </div>
                ))}
              </div>
            )}
            {results.kind === "ready" && (onPrevious || results.hasNext) && (
              <nav aria-label={messages.pagination} className={styles.pagination}>
                {onPrevious && (
                  <Button variant="outline" className={styles.control} onClick={onPrevious}>
                    <ArrowLeftIcon data-icon="inline-start" aria-hidden="true" />
                    {messages.previous}
                  </Button>
                )}
                {results.hasNext && (
                  <Button variant="outline" className={styles.control} onClick={onNext}>
                    {messages.next}
                    <ArrowRightIcon data-icon="inline-end" aria-hidden="true" />
                  </Button>
                )}
              </nav>
            )}
          </section>
        </div>
      </main>
    </SignalShell>
  );
}
