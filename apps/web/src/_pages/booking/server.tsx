import "server-only";
import { ApiClientError } from "@eventhub/api-client";
import { bookingIdSchema } from "@eventhub/api-client/schemas";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound, redirect } from "next/navigation";

import { createWebServerApi } from "../../shared/api/server";
import { routing } from "../../shared/i18n";
import { BookingForm } from "./ui/booking-form";
import { JourneyShell, EventBack } from "./ui/journey-shell";
import { OrderStatus } from "./ui/order-status";

import styles from "./ui/journey.module.css";

export const bookingMetadata = { robots: { index: false, follow: false } };

function signIn(locale: string, destination: string): never {
  redirect(`/${locale}/sign-in?${new URLSearchParams({ next: destination })}`);
}

export async function BookingPage({
  params,
}: {
  params: Promise<{ locale: string; eventId: string; mode: string }>;
}) {
  const { locale, eventId, mode } = await params;
  if (
    !hasLocale(routing.locales, locale) ||
    !bookingIdSchema.safeParse(eventId).success ||
    (mode !== "self" && mode !== "group")
  )
    notFound();
  const path = `/events/${eventId}/book/${mode}`;
  const api = await createWebServerApi();
  if (!api) signIn(locale, `/${locale}${path}`);
  const { Booking: t } = await getMessages({ locale });
  let details:
    | {
        title: string;
        date: string;
        startsAt: string;
        timeZone: string;
        city: string;
        venue: string;
        priceMinor: number;
      }
    | undefined;
  let failure: "verify" | "closed" | "unavailable" = "unavailable";
  try {
    const { account } = await api.getIdentitySession();
    if (!account.emailVerified) failure = "verify";
    else {
      const { event, noindex } = await api.getCatalogEvent(eventId, { locale });
      if (
        event.visibility !== "full" ||
        noindex ||
        event.card.availability.registrationState !== "open"
      )
        failure = "closed";
      else {
        const { card } = event;
        const date = new Intl.DateTimeFormat(locale, {
          timeZone: card.availability.timeZone,
          dateStyle: "long",
          timeStyle: "short",
        }).format(new Date(card.availability.startsAt));
        details = {
          title: card.title,
          date,
          startsAt: card.availability.startsAt,
          timeZone: card.availability.timeZone,
          city: card.city.name,
          venue: card.venue.name,
          priceMinor: card.priceMinor,
        };
      }
    }
  } catch (error) {
    if (error instanceof ApiClientError && error.status === 401)
      signIn(locale, `/${locale}${path}`);
    failure = "unavailable";
  }
  return (
    <JourneyShell locale={locale} path={path} title={t[mode]} messages={t}>
      <EventBack href={`/${locale}/events/${eventId}`}>{t.back}</EventBack>
      {details ? (
        <div className={styles.grid}>
          <section className={styles.event} aria-label={details.title}>
            <h2>{details.title}</h2>
            <p>
              <time dateTime={details.startsAt}>{details.date}</time>
            </p>
            <p>{details.timeZone}</p>
            <p>
              {details.city}, {details.venue}
            </p>
          </section>
          <BookingForm
            eventId={eventId}
            mode={mode}
            locale={locale}
            priceMinor={details.priceMinor}
            messages={t}
          />
        </div>
      ) : (
        <p role="alert">{t[failure]}</p>
      )}
    </JourneyShell>
  );
}

export async function OrderPage({
  params,
}: {
  params: Promise<{ locale: string; orderId: string }>;
}) {
  const { locale, orderId } = await params;
  if (!hasLocale(routing.locales, locale) || !bookingIdSchema.safeParse(orderId).success)
    notFound();
  const path = `/orders/${orderId}`;
  const api = await createWebServerApi();
  if (!api) signIn(locale, `/${locale}${path}`);
  const { Booking: t, Order: messages, Cancellation: cancellation } = await getMessages({ locale });
  let order;
  try {
    order = await api.getBookingOrder(orderId);
  } catch (error) {
    if (error instanceof ApiClientError && error.status === 401)
      signIn(locale, `/${locale}${path}`);
    if (error instanceof ApiClientError && error.status === 404) notFound();
  }
  return (
    <JourneyShell locale={locale} path={path} title={messages.title} messages={t} order>
      {order ? (
        <OrderStatus
          initial={order}
          locale={locale}
          messages={messages}
          cancellation={cancellation}
        />
      ) : (
        <p role="alert">{t.unavailable}</p>
      )}
    </JourneyShell>
  );
}
