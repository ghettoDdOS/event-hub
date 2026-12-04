import "server-only";
import { bookingIdSchema } from "@eventhub/api-client/schemas";
import { hasLocale } from "next-intl";
import { getMessages } from "next-intl/server";
import { notFound, redirect } from "next/navigation";

import { createWebServerApi } from "../../shared/api/server";
import { loginHref } from "../../shared/auth/return-context";
import { routing } from "../../shared/i18n";
import { readOrder } from "./model/snapshot";
import { OrderScreen } from "./ui/order-screen";

type Props = { params: Promise<{ locale: string; orderId: string }> };

export async function orderMetadata({ params }: Props) {
  const { locale } = await params;
  if (!hasLocale(routing.locales, locale)) notFound();
  const { Order } = await getMessages({ locale });
  return { title: `${Order.title} | EventHub`, robots: { index: false, follow: false } };
}

export async function OrderPage({ params }: Props) {
  const { locale, orderId } = await params;
  if (!hasLocale(routing.locales, locale) || !bookingIdSchema.safeParse(orderId).success)
    notFound();
  const { Order: messages } = await getMessages({ locale });
  const path = `/${locale}/orders/${orderId}`;
  const snapshot = await createWebServerApi()
    .then((api) => (api ? readOrder(api, orderId) : ({ kind: "guest" } as const)))
    .catch(() => ({ kind: "unavailable" }) as const);
  if (snapshot.kind === "guest") redirect(loginHref(locale, path));
  if (snapshot.kind === "missing") notFound();
  return (
    <OrderScreen
      key={path}
      locale={locale}
      orderId={orderId}
      initial={snapshot}
      messages={messages}
    />
  );
}
