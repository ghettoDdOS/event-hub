import "server-only";
import type { Metadata } from "next";

import { publicEnv } from "../../../shared/config/env/public";
import { parseConfiguredWebOrigin } from "../../../shared/config/env/server-schema";
import type { Locale } from "../../../shared/i18n";
import signal from "../ui/signal-media/signal.png";

export function webOrigin() {
  const configured = parseConfiguredWebOrigin(process.env.WEB_ORIGIN);
  if (configured !== undefined) return configured;
  // Product config enforces https://api.<WEB_HOST> on the identical external port.
  const url = new URL(publicEnv.NEXT_PUBLIC_API_URL);
  if (url.protocol === "https:" && url.hostname.startsWith("api.eventhub.")) {
    url.hostname = url.hostname.slice(4);
    return url.origin;
  }
  throw new Error("Configure WEB_ORIGIN for public event links");
}

export function privateMetadata(title: string): Metadata {
  return { title: `${title} | EventHub`, robots: { index: false, follow: false } };
}

export function publicMetadata(
  locale: Locale,
  href: string,
  title: string,
  description: string,
  image?: { url: string; alt: string } | null,
): Metadata {
  const origin = webOrigin();
  const url = new URL(href, origin);
  const publicImage = image?.url.startsWith("https://") ? image : null;
  return {
    title: `${title} | EventHub`,
    description,
    alternates: { canonical: url },
    openGraph: {
      type: "website",
      locale: locale === "ru" ? "ru_RU" : "en_US",
      url,
      title,
      description,
      siteName: "EventHub",
      images: [publicImage ?? { url: new URL(signal.src, origin), alt: "EventHub" }],
    },
  };
}
