import "server-only";
import { bookingIdSchema } from "@eventhub/api-client/schemas";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound, redirect } from "next/navigation";

import { createCatalogDetailApi } from "../../shared/api/server";
import { loginHref } from "../../shared/auth/return-context";
import { readAccount } from "../../shared/auth/session";
import { routing } from "../../shared/i18n";
import { BookingForm } from "./ui/booking-form";

type Props = { params: Promise<{ locale: string; eventId: string }> };

export async function bookingMetadata({ params }: Props) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const { Booking } = await getMessages({ locale });
  return { title: `${Booking.title} | EventHub`, robots: { index: false, follow: false } };
}

export async function BookingPage({ params }: Props) {
  const { locale, eventId } = await params;
  if (!hasLocale(routing.locales, locale) || !bookingIdSchema.safeParse(eventId).success)
    notFound();
  const eventHref = `/${locale}/events/${eventId}`;
  const bookingHref = `${eventHref}/booking`;
  const { Booking: messages } = await getMessages({ locale });
  const account = await readAccount().catch(() => undefined);
  if (account === null) redirect(loginHref(locale, eventHref));
  if (account && !account.emailVerified) redirect(loginHref(locale, bookingHref));
  const detail = account
    ? await createCatalogDetailApi()
        .then((api) => api.getCatalogEvent(eventId, { locale }))
        .catch(() => null)
    : null;
  const card = detail?.event.visibility === "full" ? detail.event.card : null;
  return (
    <main className="mx-auto max-w-xl px-5 py-8 sm:px-8">
      <a href={eventHref}>{messages.back}</a>
      <h1 id="content" tabIndex={-1} className="mt-6 text-2xl font-semibold">
        {messages.title}
      </h1>
      {card && <p className="mt-2">{card.title}</p>}
      {card && !detail?.noindex && card.availability.registrationState === "open" ? (
        <BookingForm
          eventId={eventId}
          locale={locale}
          priceMinor={card.priceMinor}
          messages={messages}
        />
      ) : (
        <p role="status" className="mt-5">
          {card || detail ? messages.closed : messages.unavailable}
        </p>
      )}
    </main>
  );
}
