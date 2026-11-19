import createMiddleware from "next-intl/middleware";
import { NextResponse, type NextRequest } from "next/server";

import { routing } from "./src/shared/i18n";

const localize = createMiddleware(routing);

export default function proxy(request: NextRequest) {
  const segment = request.nextUrl.pathname.split("/")[1];
  // Let the route reject an explicit unsupported language, rather than
  // turning /de/technical into a Russian page at /ru/de/technical.
  if (
    segment &&
    /^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i.test(segment) &&
    !routing.locales.some((locale) => locale === segment)
  )
    return NextResponse.next();
  return localize(request);
}

export const config = { matcher: ["/((?!api|_next|_vercel|.*\\..*).*)"] };
