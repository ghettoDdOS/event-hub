import { Badge } from "@eventhub/ui/badge";
import { ButtonLink } from "@eventhub/ui/button";
import { cn } from "@eventhub/ui/cn";
import { Empty, EmptyDescription } from "@eventhub/ui/empty";
import {
  ArrowLeftIcon,
  CalendarDaysIcon,
  CalendarMinusIcon,
  MapPinIcon,
  TicketIcon,
} from "lucide-react";
import type { ReactNode } from "react";

import type { Locale } from "../../../shared/i18n";
import type en from "../../../shared/i18n/messages/en.json";
import { eventPrice, venueTime, type CatalogMessages } from "../model/catalog";
import { AvailabilityValue, type Registration } from "./availability-value";
import { SignalShell } from "./signal-shell";

import styles from "./signal.module.css";

type FullEvent = {
  kind: "full";
  title: string;
  startsAt: string;
  timeZone: string;
  city: string;
  venue: string;
  address: string;
  topics: readonly string[];
  priceMinor: number;
  availability: Registration | null;
  description: ReactNode;
  programme: ReactNode;
  speakers: readonly {
    id: string;
    name: string;
    position?: string | null;
    biography?: ReactNode;
  }[];
};

export type EventDetail = FullEvent | { kind: "withdrawn" | "missing" | "error" };

function Facts({
  detail,
  locale,
  messages,
  t,
  availability,
}: {
  detail: FullEvent;
  locale: Locale;
  messages: CatalogMessages;
  t: typeof en.EventDetail;
  availability?: ReactNode;
}) {
  const date = new Intl.DateTimeFormat(locale, {
    timeZone: detail.timeZone,
    dateStyle: "long",
  }).format(new Date(detail.startsAt));
  return (
    <dl className={styles.facts}>
      <div>
        <dt>
          <CalendarDaysIcon aria-hidden="true" />
          {t.when}
        </dt>
        <dd>
          <time dateTime={detail.startsAt}>
            {date}, {venueTime(detail.startsAt, detail.timeZone, locale)}
          </time>
          <small>
            {t.venueTime} ({detail.timeZone})
          </small>
        </dd>
      </div>
      <div>
        <dt>
          <MapPinIcon aria-hidden="true" />
          {t.where}
        </dt>
        <dd>
          {detail.city}, {detail.venue}
          <small>{detail.address}</small>
        </dd>
      </div>
      <div>
        <dt>
          <TicketIcon aria-hidden="true" />
          {t.price}
        </dt>
        <dd>{eventPrice(detail.priceMinor, locale, messages.free)}</dd>
      </div>
      <div>
        <dt>{t.registration}</dt>
        <dd role="status" aria-atomic="true">
          {availability ?? (
            <AvailabilityValue value={detail.availability} messages={messages} detailMessages={t} />
          )}
        </dd>
      </div>
    </dl>
  );
}

export function EventDetailScreen({
  locale,
  localeHref,
  backHref,
  messages,
  detailMessages: t,
  detail,
  availability,
  bookingHref,
}: {
  locale: Locale;
  localeHref: string;
  backHref: string;
  messages: CatalogMessages;
  detailMessages: typeof en.EventDetail;
  detail: EventDetail;
  availability?: ReactNode;
  bookingHref?: string;
}) {
  const back = (
    <ButtonLink href={backHref} variant="outline" className={styles.backLink}>
      <ArrowLeftIcon aria-hidden="true" data-icon="inline-start" />
      {t.back}
    </ButtonLink>
  );
  return (
    <SignalShell
      locale={locale}
      localeHref={localeHref}
      languageLabel={messages.language}
      accountLabel={messages.account}
    >
      <main id="content">
        {detail.kind === "full" ? (
          <>
            <div className={styles.detailPoster}>
              <div className={styles.wrap}>
                {back}
                <h1>{detail.title}</h1>
                {detail.topics.length > 0 && (
                  <ul className={styles.detailTopics} role="list">
                    {detail.topics.map((topic, index) => (
                      <li key={`${topic}-${index}`}>
                        <Badge variant="outline">{topic}</Badge>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            </div>
            <div className={cn(styles.wrap, styles.detailGrid)}>
              <Facts
                detail={detail}
                locale={locale}
                messages={messages}
                t={t}
                availability={availability}
              />
              <div className={styles.detailText}>
                {bookingHref && (
                  <ButtonLink href={bookingHref} className="min-h-12">
                    <TicketIcon aria-hidden="true" data-icon="inline-start" />
                    {t.book}
                  </ButtonLink>
                )}
                <section>
                  <h2>{t.about}</h2>
                  <div>{detail.description}</div>
                </section>
                <section>
                  <h2>{t.programme}</h2>
                  <div>{detail.programme}</div>
                </section>
                {detail.speakers.length > 0 && (
                  <section>
                    <h2>{t.speakers}</h2>
                    <ul className={styles.speakers} role="list">
                      {detail.speakers.map((speaker) => (
                        <li key={speaker.id}>
                          <h3>{speaker.name}</h3>
                          {speaker.position && <p>{speaker.position}</p>}
                          {speaker.biography}
                        </li>
                      ))}
                    </ul>
                  </section>
                )}
              </div>
            </div>
          </>
        ) : (
          <Empty className={cn(styles.wrap, styles.neutral)}>
            <CalendarMinusIcon aria-hidden="true" />
            <h1>{t[detail.kind]}</h1>
            <EmptyDescription>{t[`${detail.kind}Hint`]}</EmptyDescription>
            {back}
          </Empty>
        )}
      </main>
    </SignalShell>
  );
}
