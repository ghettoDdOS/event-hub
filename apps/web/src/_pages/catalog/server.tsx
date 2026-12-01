import "server-only";
import { ButtonLink } from "@eventhub/ui/button";
import { hasLocale } from "next-intl";
import { getLocale, getMessages } from "next-intl/server";
import { notFound, redirect } from "next/navigation";
import { cache } from "react";

import { languageHref, routing, type Locale } from "../../shared/i18n";
import { loadDetail } from "./api/detail";
import { loadCatalog } from "./api/list";
import { privateMetadata, publicMetadata } from "./model/metadata";
import { catalogHref, parseCatalogQuery, rawSearch, type SearchParams } from "./model/query";
import { CatalogClient } from "./ui/catalog-client";
import { EventDetailScreen, type EventDetail } from "./ui/event-detail-screen";
import { LiveAvailability } from "./ui/live-availability";

type CatalogProps = { params: Promise<{ locale: string }>; searchParams: Promise<SearchParams> };
type DetailProps = CatalogProps & { params: Promise<{ locale: string; eventId: string }> };

function checkedLocale(locale: string): Locale {
  if (!hasLocale(routing.locales, locale)) notFound();
  return locale;
}

async function loadDirectory(locale: Locale) {
  const result = await loadCatalog({ locale, pageSize: 100 });
  if (result.kind !== "ready") return null;
  const { cities, topics, nextCursor } = result.page;
  return { cities, topics, nextCursor };
}

const loadSelection = cache(async (locale: Locale, search: string) => {
  const params: SearchParams = Object.create(null);
  for (const [name, value] of new URLSearchParams(search)) {
    const previous = params[name];
    params[name] =
      previous === undefined
        ? value
        : Array.isArray(previous)
          ? [...previous, value]
          : [previous, value];
  }
  const { filters, query } = parseCatalogQuery(locale, params);
  return { filters, query, initial: await loadCatalog(query) };
});

export async function CatalogPage({ params, searchParams }: CatalogProps) {
  const locale = checkedLocale((await params).locale);
  const search = await searchParams;
  const portable = rawSearch(search);
  if (search.cursor !== undefined) {
    const { cursor: _cursor, ...rest } = search;
    const nextSearch = rawSearch(rest);
    redirect(nextSearch ? `/${locale}?${nextSearch}` : `/${locale}`);
  }
  const alternate = locale === "ru" ? "en" : "ru";
  const [messages, { filters, query, initial }, choices] = await Promise.all([
    getMessages({ locale }),
    loadSelection(locale, portable),
    loadDirectory(locale),
  ]);
  return (
    <CatalogClient
      key={`${locale}?${portable}`}
      locale={locale}
      localeHref={languageHref(`/${locale}`, alternate, portable)}
      filters={filters}
      query={query}
      messages={messages.Catalog}
      initial={initial}
      directory={choices}
    />
  );
}

export async function catalogMetadata({ params, searchParams }: CatalogProps) {
  const locale = checkedLocale((await params).locale);
  const search = rawSearch(await searchParams);
  const { filters, query, initial } = await loadSelection(locale, search);
  const { Catalog: t } = await getMessages({ locale });
  if (!query || initial.kind !== "ready") return privateMetadata(t.title);
  const title = filters.q ? `${t.title}: ${filters.q}` : t.title;
  return publicMetadata(locale, catalogHref(locale, filters, query.pageSize), title, t.subtitle);
}

export async function eventMetadata({ params }: DetailProps) {
  const { eventId, locale: lang } = await params;
  const locale = checkedLocale(lang);
  const result = await loadDetail(locale, eventId);
  const { EventDetail: t } = await getMessages({ locale });
  if (result.kind === "missing") notFound();
  if (result.kind !== "full") return privateMetadata(t[result.kind]);
  if (result.noindex) return privateMetadata(t.withdrawn);
  const { card } = result.event;
  const date = new Intl.DateTimeFormat(locale, {
    timeZone: card.availability.timeZone,
    dateStyle: "long",
    timeStyle: "short",
  }).format(new Date(card.availability.startsAt));
  return publicMetadata(
    locale,
    `/${locale}/events/${eventId}`,
    card.title,
    `${date}. ${card.city.name}, ${card.venue.name}.`,
    card.cover,
  );
}

function CatalogRichText({ html }: { html: string }) {
  // Symfony validates the accepted CMS snapshot against an HTML allowlist.
  return <div dangerouslySetInnerHTML={{ __html: html }} />;
}

export async function EventPage({ params, searchParams }: DetailProps) {
  const { eventId, locale: lang } = await params;
  const locale = checkedLocale(lang);
  const [result, messages, search] = await Promise.all([
    loadDetail(locale, eventId),
    getMessages({ locale }),
    searchParams,
  ]);
  if (result.kind === "missing") notFound();
  const { filters, query } = parseCatalogQuery(locale, search);
  const alternate = locale === "ru" ? "en" : "ru";
  const backHref = query ? catalogHref(locale, filters, query.pageSize) : `/${locale}`;
  let detail: EventDetail;
  if (result.kind === "full") {
    const { card, description, program, speakers, venueAddress } = result.event;
    detail = {
      kind: "full",
      title: card.title,
      startsAt: card.availability.startsAt,
      timeZone: card.availability.timeZone,
      city: card.city.name,
      venue: card.venue.name,
      address: venueAddress,
      topics: card.topics.map(({ name }) => name),
      priceMinor: card.priceMinor,
      availability: {
        state: card.availability.registrationState,
        remainingPlaces: card.availability.remainingPlaces,
      },
      description: <CatalogRichText html={description} />,
      programme: <CatalogRichText html={program} />,
      speakers: speakers.map(({ id, name, position, biography }) => ({
        id,
        name,
        position,
        biography: biography ? <CatalogRichText html={biography} /> : undefined,
      })),
    };
  } else {
    detail = { kind: result.kind };
  }
  return (
    <EventDetailScreen
      locale={locale}
      localeHref={languageHref(`/${locale}/events/${eventId}`, alternate, rawSearch(search))}
      backHref={backHref}
      messages={messages.Catalog}
      detailMessages={messages.EventDetail}
      detail={detail}
      booking={
        result.kind === "full" &&
        !result.noindex &&
        result.event.card.availability.registrationState === "open" ? (
          <div className="mb-6 flex flex-wrap gap-3">
            <ButtonLink
              className="min-h-12 whitespace-normal"
              href={`/${locale}/events/${eventId}/book/self`}
            >
              {messages.Booking.self}
            </ButtonLink>
            <ButtonLink
              variant="outline"
              className="min-h-12 whitespace-normal"
              href={`/${locale}/events/${eventId}/book/group`}
            >
              {messages.Booking.group}
            </ButtonLink>
          </div>
        ) : undefined
      }
      availability={
        result.kind === "full" && !result.noindex && detail.kind === "full" ? (
          <LiveAvailability
            key={`${eventId}:${locale}`}
            eventId={eventId}
            value={detail.availability}
            startsAt={detail.startsAt}
            timeZone={detail.timeZone}
            messages={messages.Catalog}
            detailMessages={messages.EventDetail}
          />
        ) : undefined
      }
    />
  );
}

export async function MissingEventPage() {
  const locale = checkedLocale(await getLocale());
  const messages = await getMessages({ locale });
  const alternate = locale === "ru" ? "en" : "ru";
  return (
    <EventDetailScreen
      locale={locale}
      localeHref={`/${alternate}`}
      backHref={`/${locale}`}
      messages={messages.Catalog}
      detailMessages={messages.EventDetail}
      detail={{ kind: "missing" }}
    />
  );
}
