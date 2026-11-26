import { Badge } from "@eventhub/ui/badge";
import { Button, buttonVariants } from "@eventhub/ui/button";
import { cn } from "@eventhub/ui/cn";
import { Empty, EmptyDescription, EmptyTitle } from "@eventhub/ui/empty";
import {
  ArrowDownRightIcon,
  ArrowLeftIcon,
  ArrowUpRightIcon,
  CalendarDaysIcon,
  CalendarMinusIcon,
  CalendarSearchIcon,
  CircleCheckIcon,
  CircleMinusIcon,
  Clock3Icon,
  MapPinIcon,
  RotateCcwIcon,
  TicketIcon,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { copy } from "./copy.mjs";
import { FilterBar } from "./filters";
import {
  calendarUrl,
  cities,
  events,
  filterEvents,
  formatDate,
  formatPrice,
  groupEvents,
  readFilters,
  statuses,
  topics,
} from "./model.mjs";
import { calendarPath, fontOptions, themeAt, themes, typefaces } from "./themes.mjs";

type Lang = keyof typeof copy;
type Event = (typeof events)[number];
type Filters = ReturnType<typeof readFilters>;
type Theme = keyof typeof themes;

function titleCase(value: string) {
  return value.charAt(0).toUpperCase() + value.slice(1);
}

function ActionLink({
  className,
  variant = "ghost",
  ...props
}: React.ComponentProps<"a"> & { variant?: "ghost" | "outline" | "secondary" }) {
  return <a {...props} data-slot="button" className={cn(buttonVariants({ variant }), className)} />;
}

export function pageData(url: URL) {
  const lang: Lang = url.searchParams.get("lang") === "en" ? "en" : "ru";
  const t = copy[lang];
  const i = lang === "ru" ? 0 : 1;
  const index = url.pathname === "/";
  const theme = themeAt(url.pathname) ?? "cobalt";
  const font = url.searchParams.get("font") || (theme === "edition" ? "flex" : "");
  const id = url.searchParams.get("event") || "";
  const event = events.find((item) => item.id === id);
  const name = index
    ? lang === "ru"
      ? "Превью календаря"
      : "Calendar preview"
    : event
      ? event.title[i]
      : id === "withdrawn"
        ? t.unavailable
        : id
          ? t.missing
          : t.calendar;
  const description =
    event?.intro[i] || (id === "withdrawn" ? t.withdrawnHint : id ? t.missingHint : t.theme);
  return {
    lang,
    t,
    i,
    index,
    theme,
    font,
    id,
    event,
    title: `${name} | EventHub`,
    description,
    status: id && !event && id !== "withdrawn" && !index ? 404 : 200,
  };
}

function SiteHeader({ url, lang, theme }: { url: URL; lang: Lang; theme: Theme }) {
  const t = copy[lang];
  function languageLink(locale: Lang) {
    if (url.pathname === "/") return locale === "ru" ? "/" : "/?lang=en";
    const params = new URLSearchParams(url.search);
    if (locale === "en") params.set("lang", "en");
    else params.delete("lang");
    return `${calendarPath(theme)}${params.size ? `?${params}` : ""}`;
  }
  return (
    <>
      <a className="skip-link" href="#screen-title">
        {t.skip}
      </a>
      <header className="site-header">
        <div className="wrap header-row">
          <a className="wordmark" href={calendarUrl(theme, lang, readFilters(url.searchParams))}>
            <svg
              className="wordmark-icon"
              width="32"
              height="32"
              viewBox="0 0 32 32"
              aria-hidden="true"
            >
              <rect width="32" height="32" rx="7" />
              <path d="M7 9h11v4H7zm0 6h7v4H7zm0 6h11v4H7zm13-6h5v10h-5z" />
            </svg>
            EventHub
          </a>
          <span className="header-edition">{t.demo}</span>
          <div className="header-actions">
            <ActionLink href={lang === "ru" ? "/" : "/?lang=en"} className="preview-link">
              {t.index}
              <ArrowUpRightIcon data-icon="inline-end" aria-hidden="true" />
            </ActionLink>
            <nav aria-label={t.language} className="language">
              {(["ru", "en"] as const).map((locale) => (
                <ActionLink
                  key={locale}
                  variant={locale === lang ? "secondary" : "ghost"}
                  href={languageLink(locale)}
                  lang={locale}
                  hrefLang={locale}
                  aria-current={locale === lang ? "true" : undefined}
                  aria-label={locale === "ru" ? "RU (Русский)" : "EN (English)"}
                >
                  {locale === "ru" ? "RU" : "EN"}
                </ActionLink>
              ))}
            </nav>
          </div>
        </div>
      </header>
    </>
  );
}

function Footer({ lang }: { lang: Lang }) {
  return (
    <footer className="site-footer">
      <div className="wrap footer-row">
        <strong>EventHub</strong>
        <span>{copy[lang].demo}</span>
      </div>
    </footer>
  );
}

function Status({ status, lang }: { status: keyof typeof statuses; lang: Lang }) {
  const Icon =
    status === "open" ? CircleCheckIcon : status === "soon" ? Clock3Icon : CircleMinusIcon;
  return (
    <Badge variant={status === "open" ? "secondary" : "outline"} data-availability={status}>
      <Icon aria-hidden="true" />
      {statuses[status][lang === "ru" ? 0 : 1]}
    </Badge>
  );
}

function Poster({ lang }: { lang: Lang }) {
  const t = copy[lang];
  return (
    <section className="poster">
      <div className="wrap poster-content">
        <h1 id="screen-title" tabIndex={-1}>
          {t.calendar}
        </h1>
        <p>{t.theme}</p>
        <div className="poster-dateline">
          <CalendarDaysIcon aria-hidden="true" /> <time dateTime="2026-12">{t.month}</time>
        </div>
        <span className="mobile-demo">{t.demo}</span>
      </div>
    </section>
  );
}

function Schedule({
  theme,
  lang,
  filters,
  reset,
}: {
  theme: Theme;
  lang: Lang;
  filters: Filters;
  reset: () => void;
}) {
  const t = copy[lang];
  const i = lang === "ru" ? 0 : 1;
  const matches = filterEvents(filters);
  const groups = groupEvents(matches);
  return (
    <section className="schedule" aria-labelledby="schedule-title">
      <div className="schedule-bar">
        <div className="schedule-title">
          <h2 id="schedule-title">{t.schedule}</h2>
          <p role="status" aria-atomic="true">
            {t.count(matches.length)}
          </p>
        </div>
        {groups.length > 0 && (
          <nav className="day-nav" aria-label={t.dateNav}>
            {groups.map(([day]) => (
              <ActionLink key={day} href={`#day-${day}`}>
                {day.slice(-2)} {t.monthShort}
                <ArrowDownRightIcon data-icon="inline-end" aria-hidden="true" />
              </ActionLink>
            ))}
          </nav>
        )}
        {Object.values(filters).some(Boolean) && matches.length > 0 && (
          <Button variant="outline" className="reset-inline" onClick={reset}>
            <RotateCcwIcon data-icon="inline-start" aria-hidden="true" />
            {t.reset}
          </Button>
        )}
      </div>
      {groups.length ? (
        groups.map(([day, items]) => (
          <div className="agenda-day" key={day}>
            <h3 className="agenda-date" id={`day-${day}`} tabIndex={-1}>
              <time
                dateTime={day}
                aria-label={formatDate(day, lang, {
                  day: "numeric",
                  weekday: "long",
                  month: "long",
                })}
              >
                <span className="date-number">{day.slice(-2)}</span>
                <span className="date-label">{t.monthShort}</span>
              </time>
              <span className="weekday">
                {titleCase(formatDate(day, lang, { weekday: "long" }))}
              </span>
            </h3>
            <ul className="event-list" role="list">
              {items.map((event) => (
                <li key={event.id}>
                  <div className="event-row">
                    <time className="row-time" dateTime={`${event.day}T${event.time}:00+03:00`}>
                      {event.time}
                    </time>
                    <div className="row-info">
                      <h4>
                        <a
                          className="row-link"
                          id={`row-${event.id}`}
                          href={calendarUrl(theme, lang, filters, event.id, "screen-title")}
                        >
                          {event.title[i]}
                        </a>
                      </h4>
                      <div className="row-meta">
                        <span>
                          <MapPinIcon aria-hidden="true" />
                          {cities[event.city][i]}
                        </span>
                        <span>{event.format[i]}</span>
                        <span>{topics[event.topic][i]}</span>
                      </div>
                    </div>
                    <strong className="row-price">{formatPrice(event.price, lang)}</strong>
                    <div className="row-status">
                      <Status lang={lang} status={event.status} />
                    </div>
                    <span className="row-arrow" aria-hidden="true">
                      <ArrowUpRightIcon />
                    </span>
                  </div>
                </li>
              ))}
            </ul>
          </div>
        ))
      ) : (
        <Empty className="empty-schedule">
          <CalendarSearchIcon className="state-icon" aria-hidden="true" />
          <EmptyTitle>{t.empty}</EmptyTitle>
          <EmptyDescription>{t.emptyHint}</EmptyDescription>
          <Button variant="outline" onClick={reset}>
            <RotateCcwIcon data-icon="inline-start" aria-hidden="true" />
            {t.reset}
          </Button>
        </Empty>
      )}
    </section>
  );
}

function Calendar({
  theme,
  lang,
  filters,
  patch,
}: {
  theme: Theme;
  lang: Lang;
  filters: Filters;
  patch: (next: Partial<Filters>) => void;
}) {
  const search = useRef<HTMLInputElement>(null);
  function reset() {
    patch(readFilters(new URLSearchParams()));
    search.current?.focus();
  }
  return (
    <main className="calendar">
      <Poster lang={lang} />
      <div className="wrap workspace">
        <FilterBar
          lang={lang}
          path={calendarPath(theme)}
          filters={filters}
          patch={patch}
          searchRef={search}
        />
        <Schedule theme={theme} lang={lang} filters={filters} reset={reset} />
      </div>
    </main>
  );
}

function Back({ href, children }: { href: string; children: React.ReactNode }) {
  return (
    <ActionLink href={href} variant="outline" className="back-link">
      <ArrowLeftIcon data-icon="inline-start" aria-hidden="true" />
      {children}
    </ActionLink>
  );
}

function EventPage({
  theme,
  event,
  lang,
  filters,
}: {
  theme: Theme;
  event: Event;
  lang: Lang;
  filters: Filters;
}) {
  const t = copy[lang];
  const i = lang === "ru" ? 0 : 1;
  const fullDate = formatDate(event.day, lang, { day: "numeric", month: "long", year: "numeric" });
  return (
    <main className={`event-page${theme === "edition" ? " event-page-edition" : ""}`}>
      <section className="detail-poster">
        <div className="wrap detail-heading">
          <Back href={calendarUrl(theme, lang, filters, "", `row-${event.id}`)}>
            {theme === "edition" ? t.backToEdition : t.back}
          </Back>
          <h1 id="screen-title" tabIndex={-1}>
            {event.title[i]}
          </h1>
          <div className="detail-kinds">
            <Badge variant="outline">{event.format[i]}</Badge>
            <Badge variant="outline">{topics[event.topic][i]}</Badge>
          </div>
        </div>
      </section>
      <div className="wrap detail-grid">
        <aside className="event-facts" aria-label={event.title[i]}>
          <dl>
            <div>
              <dt>
                <CalendarDaysIcon aria-hidden="true" />
                {t.when}
              </dt>
              <dd>
                <time dateTime={`${event.day}T${event.time}:00+03:00`}>
                  {fullDate}, {event.time}
                </time>
                <small>{t.timeZone}</small>
              </dd>
            </div>
            <div>
              <dt>
                <MapPinIcon aria-hidden="true" />
                {t.location}
              </dt>
              <dd>
                {cities[event.city][i]}
                <small>{event.venue[i]}</small>
              </dd>
            </div>
            <div>
              <dt>
                <TicketIcon aria-hidden="true" />
                {t.price}
              </dt>
              <dd>{formatPrice(event.price, lang)}</dd>
            </div>
            <div>
              <dt>{t.booking}</dt>
              <dd>
                <Status lang={lang} status={event.status} />
              </dd>
            </div>
          </dl>
        </aside>
        <div className="event-content">
          <section>
            <h2>{t.about}</h2>
            <p>{event.intro[i]}</p>
          </section>
          <section className="programme">
            <h2>{t.agenda}</h2>
            <ol role="list">
              {event.programme.map(([time, ru, en]) => (
                <li key={time}>
                  <time dateTime={`${event.day}T${time}:00+03:00`}>{time}</time>
                  <span>{i === 0 ? ru : en}</span>
                </li>
              ))}
            </ol>
          </section>
        </div>
      </div>
    </main>
  );
}

function Unavailable({
  theme,
  lang,
  filters,
  withdrawn,
}: {
  theme: Theme;
  lang: Lang;
  filters: Filters;
  withdrawn: boolean;
}) {
  const t = copy[lang];
  return (
    <main className="wrap unavailable">
      <CalendarMinusIcon className="state-icon" aria-hidden="true" />
      <h1 id="screen-title" tabIndex={-1}>
        {withdrawn ? t.unavailable : t.missing}
      </h1>
      <p>{withdrawn ? t.withdrawnHint : t.missingHint}</p>
      <Back href={calendarUrl(theme, lang, filters)}>{t.back}</Back>
    </main>
  );
}

function PreviewIndex({ lang }: { lang: Lang }) {
  const t = copy[lang];
  const i = lang === "ru" ? 0 : 1;
  const filters = readFilters(new URLSearchParams());
  const states = [
    [
      lang === "ru" ? "Пустая выдача" : "Empty results",
      calendarUrl("cobalt", lang, { ...filters, city: "kazan", topic: "work" }),
    ],
    [
      lang === "ru" ? "Снятое мероприятие" : "Withdrawn event",
      calendarUrl("cobalt", lang, filters, "withdrawn"),
    ],
  ];
  return (
    <main className="wrap preview-index">
      <h1 id="screen-title" tabIndex={-1}>
        {lang === "ru" ? "Превью календаря" : "Calendar preview"}
      </h1>
      <ul className="theme-list" role="list">
        {(Object.keys(themes) as Theme[])
          .filter((theme) => theme !== "edition")
          .map((theme) => {
            const { name, font, caption } = themes[theme];
            return (
              <li key={theme}>
                <div className="theme-sample" data-palette={theme} aria-hidden="true">
                  <span>12</span>
                </div>
                <div className="theme-info">
                  <h2>{name[i]}</h2>
                  <p>
                    {caption[i]} / {font}
                  </p>
                  <div className="theme-links">
                    <ActionLink
                      variant="outline"
                      href={calendarUrl(theme, lang, filters)}
                      aria-label={`${t.calendar}: ${name[i]}`}
                    >
                      {lang === "ru" ? "Календарь" : "Calendar"}
                      <ArrowUpRightIcon data-icon="inline-end" aria-hidden="true" />
                    </ActionLink>
                    <ActionLink
                      href={calendarUrl(theme, lang, filters, "llm")}
                      aria-label={`${lang === "ru" ? "Страница события" : "Event page"}: ${name[i]}`}
                    >
                      {lang === "ru" ? "Страница события" : "Event page"}
                    </ActionLink>
                  </div>
                </div>
              </li>
            );
          })}
      </ul>
      <section className="typeface-panel" aria-labelledby="typeface-title">
        <h2 id="typeface-title">
          {lang === "ru" ? "Одна афиша. Пять голосов." : "One poster. Five voices."}
        </h2>
        <p>
          {lang === "ru"
            ? "Сравнение гарнитур сделано на тех же событиях и той же компоновке."
            : "The same events and composition, compared through five typefaces."}
        </p>
        <div className="typeface-list" role="list">
          {fontOptions.map((font) => (
            <a
              key={font}
              className="typeface-option"
              data-typeface={font}
              href={calendarUrl("signal", lang, { ...filters, font })}
              role="listitem"
            >
              <strong>{typefaces[font].name}</strong>
              <span>{typefaces[font].caption[i]}</span>
              <ArrowUpRightIcon data-icon="inline-end" aria-hidden="true" />
            </a>
          ))}
        </div>
      </section>
      <section className="edition-teaser" aria-labelledby="edition-title">
        <div>
          <h2 id="edition-title">{themes.edition.name[i]}</h2>
          <p>{themes.edition.caption[i]}</p>
        </div>
        <ActionLink href={calendarUrl("edition", lang, filters)} variant="secondary">
          {t.browse}
          <ArrowUpRightIcon data-icon="inline-end" aria-hidden="true" />
        </ActionLink>
      </section>
      <ul className="preview-states" role="list">
        {states.map(([title, href]) => (
          <li key={href}>
            <ActionLink href={href}>
              {title}
              <ArrowUpRightIcon data-icon="inline-end" aria-hidden="true" />
            </ActionLink>
          </li>
        ))}
      </ul>
    </main>
  );
}

function EditionCard({
  theme,
  lang,
  filters,
  event,
  featured = false,
}: {
  theme: Theme;
  lang: Lang;
  filters: Filters;
  event: Event;
  featured?: boolean;
}) {
  const i = lang === "ru" ? 0 : 1;
  const photo = event.photo?.[0] ?? event.art;
  const title = event.title[i];
  return (
    <article className={`edition-item${featured ? " edition-item-featured" : ""}`}>
      <a
        className="edition-image"
        href={calendarUrl(theme, lang, filters, event.id, "screen-title")}
      >
        <img src={`/edition-media/${photo}-1200.webp`} alt={title} />
        <span className="edition-index">{String(event.day.slice(-2))}</span>
      </a>
      <div className="edition-copy">
        <div className="edition-meta">
          <time dateTime={event.day}>
            {formatDate(event.day, lang, { day: "numeric", month: "short" })}
          </time>
          <span>{cities[event.city][i]}</span>
        </div>
        <h3>
          <a
            id={`row-${event.id}`}
            href={calendarUrl(theme, lang, filters, event.id, "screen-title")}
          >
            {title}
          </a>
        </h3>
        <p>{event.intro[i]}</p>
        <div className="edition-bottom">
          <Status lang={lang} status={event.status} />
          <span>{formatPrice(event.price, lang)}</span>
        </div>
      </div>
    </article>
  );
}

function Edition({
  theme,
  lang,
  filters,
  patch,
  reset,
}: {
  theme: Theme;
  lang: Lang;
  filters: Filters;
  patch: (next: Partial<Filters>) => void;
  reset: () => void;
}) {
  const t = copy[lang];
  const matches = filterEvents(filters);
  return (
    <main className="edition-page">
      <section className="edition-hero" aria-labelledby="screen-title">
        <div className="wrap edition-hero-inner">
          <div className="edition-hero-copy">
            <div className="section-kicker">EventHub / 12 to 19.12.2026</div>
            <h1 id="screen-title" tabIndex={-1}>
              {t.edition}
            </h1>
            <p>{t.theme}</p>
            <ActionLink href="#edition-results" variant="secondary">
              {t.browse}
              <ArrowDownRightIcon data-icon="inline-end" aria-hidden="true" />
            </ActionLink>
          </div>
          <div className="edition-hero-visual" aria-hidden="true">
            <img src="/edition-media/cowork-1200.webp" alt="" />
            <span className="hero-stamp">EH / 26</span>
          </div>
        </div>
        <div className="edition-rail" aria-hidden="true">
          <span>ИССЛЕДОВАТЬ</span>
          <span>НАСТРОИТЬ</span>
          <span>ВЫБРАТЬ</span>
        </div>
      </section>
      <div className="wrap edition-workspace" id="edition-results">
        <div className="edition-heading">
          <div>
            <h2>{t.allEvents}</h2>
          </div>
          <p role="status">{t.count(matches.length)}</p>
        </div>
        <FilterBar
          lang={lang}
          path={calendarPath(theme)}
          filters={filters}
          patch={patch}
          searchRef={useRef<HTMLInputElement>(null)}
        />
        <div className="edition-grid">
          {matches.length ? (
            matches.map((event, index) => (
              <EditionCard
                key={event.id}
                theme={theme}
                lang={lang}
                filters={filters}
                event={event}
                featured={index === 0}
              />
            ))
          ) : (
            <Empty className="empty-schedule">
              <CalendarSearchIcon className="state-icon" aria-hidden="true" />
              <EmptyTitle>{t.empty}</EmptyTitle>
              <EmptyDescription>{t.emptyHint}</EmptyDescription>
              <Button variant="outline" onClick={reset}>
                <RotateCcwIcon data-icon="inline-start" aria-hidden="true" />
                {t.reset}
              </Button>
            </Empty>
          )}
        </div>
        <p className="edition-credit">
          {lang === "ru"
            ? "Изображения: Wikimedia Commons. Авторы и лицензии указаны в README прототипа."
            : "Images: Wikimedia Commons. Authors and licenses are listed in the prototype README."}
        </p>
      </div>
    </main>
  );
}

export function App({ url }: { url: URL }) {
  const [address, setAddress] = useState(url);
  const data = pageData(address);
  const filters = readFilters(address.searchParams);
  useEffect(() => {
    function sync() {
      setAddress(new URL(window.location.href));
    }
    window.addEventListener("popstate", sync);
    return () => window.removeEventListener("popstate", sync);
  }, []);
  useEffect(() => {
    document.documentElement.lang = data.lang;
    document.title = data.title;
  }, [data.lang, data.title]);
  useEffect(() => {
    const hash = window.location.hash.slice(1);
    if (/^(row-[a-z-]+|screen-title)$/.test(hash))
      document.getElementById(hash)?.focus({ preventScroll: true });
  }, []);
  function patch(next: Partial<Filters>) {
    const target = new URL(calendarUrl(data.theme, data.lang, { ...filters, ...next }), address);
    if (target.href !== address.href) window.history.pushState(null, "", target);
    setAddress(target);
  }
  return (
    <>
      <SiteHeader url={address} lang={data.lang} theme={data.theme} />
      {data.index ? (
        <PreviewIndex lang={data.lang} />
      ) : data.theme === "edition" && !data.event && !data.id ? (
        <Edition
          theme={data.theme}
          lang={data.lang}
          filters={filters}
          patch={patch}
          reset={() => patch(readFilters(new URLSearchParams()))}
        />
      ) : data.event ? (
        <EventPage theme={data.theme} event={data.event} lang={data.lang} filters={filters} />
      ) : data.id ? (
        <Unavailable
          theme={data.theme}
          lang={data.lang}
          filters={filters}
          withdrawn={data.id === "withdrawn"}
        />
      ) : (
        <Calendar theme={data.theme} lang={data.lang} filters={filters} patch={patch} />
      )}
      <Footer lang={data.lang} />
    </>
  );
}
