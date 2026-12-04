import { useState } from "react";
import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it } from "vitest";
import { page, userEvent } from "vitest/browser";

import "../../src/_app/styles/globals.css";
import { CatalogScreen, type CatalogFilters, type CatalogResults } from "../../src/_pages/catalog";
import en from "../../src/shared/i18n/messages/en.json";
import ru from "../../src/shared/i18n/messages/ru.json";

let root: Root | undefined;
afterEach(() => {
  flushSync(() => root?.unmount());
  document.body.replaceChildren();
});

const initial: CatalogFilters = {
  q: "",
  cityId: "",
  topicId: "",
  fromDate: "",
  toDate: "",
  onlyAvailable: false,
};

const items = [
  {
    id: "test-event",
    title: "Инженерный практикум",
    startsAt: "2026-12-12T22:30:00Z",
    timeZone: "Asia/Yekaterinburg",
    city: "Екатеринбург",
    topics: ["Инженерия"],
    priceMinor: 125_000,
    availability: "open",
    href: "/ru/events/test-event",
  },
] as const;

function mount(locale: "ru" | "en" = "ru") {
  function Harness() {
    const [filters, setFilters] = useState(initial);
    const [attempts, setAttempts] = useState(0);
    const [next, setNext] = useState(false);
    const results: CatalogResults =
      filters.q === "pending"
        ? { kind: "pending" }
        : filters.q === "retry" && attempts === 0
          ? { kind: "error" }
          : { kind: "ready", items: filters.q === "nothing" ? [] : items, hasNext: !next };
    return (
      <>
        <CatalogScreen
          locale={locale}
          messages={(locale === "ru" ? ru : en).Catalog}
          localeHref={locale === "ru" ? "/en" : "/ru"}
          filters={filters}
          cities={[{ value: "ekb", label: "Екатеринбург" }]}
          topics={[{ value: "engineering", label: "Инженерия" }]}
          results={results}
          onFiltersChange={setFilters}
          onRetry={() => setAttempts(attempts + 1)}
          onNext={() => setNext(true)}
        />
        <div aria-label="Applied filters" hidden>
          {JSON.stringify(filters)}
        </div>
      </>
    );
  }
  const node = document.createElement("div");
  document.body.append(node);
  root = createRoot(node);
  flushSync(() => root!.render(<Harness />));
}

function appliedFilters(): CatalogFilters {
  return JSON.parse(page.getByLabelText("Applied filters").element().textContent ?? "{}");
}

it("groups by venue date, shows price and state, and links to the event", async () => {
  mount();
  await expect.element(page.getByRole("heading", { name: /13 декабря/i })).toBeVisible();
  const event = page.getByRole("link", { name: items[0].title });
  await expect.element(event).toHaveAttribute("href", items[0].href);
  await expect.element(page.getByText("03:30")).toBeVisible();
  await expect.element(page.getByText(/1\s250\s₽/)).toBeVisible();
  await expect.element(page.getByText("Есть места")).toBeVisible();
  await page.getByRole("button", { name: "Следующая страница" }).click();
  await expect
    .element(page.getByRole("button", { name: "Следующая страница" }))
    .not.toBeInTheDocument();
});

it("applies a city and seat filter with the keyboard", async () => {
  mount("en");
  const select = page.getByRole("combobox", { name: "City" });
  await select.click();
  await userEvent.keyboard("{End}{Enter}");
  await expect.poll(() => select.element().textContent).toContain("Екатеринбург");
  const seats = page.getByRole("checkbox", { name: "Places available only" });
  (seats.element() as HTMLElement).focus();
  await userEvent.keyboard(" ");
  await expect.element(seats).toBeChecked();
  await expect.poll(appliedFilters).toMatchObject({ cityId: "ekb", onlyAvailable: true });
});

it("restores the date trigger focus on Escape and applies a one-sided date range", async () => {
  mount("en");
  const dates = page.getByRole("button", { name: /Dates/ });
  await dates.click();
  await expect.element(page.getByRole("dialog", { name: "Date range" })).toBeVisible();
  await userEvent.keyboard("{Escape}");
  await expect.element(dates).toHaveFocus();
  await dates.click();
  await page.getByLabelText("From").fill("2026-12-13");
  await page.getByRole("button", { name: "Apply dates" }).click();
  await expect.poll(appliedFilters).toMatchObject({ fromDate: "2026-12-13", toDate: "" });
  await expect.element(dates).toHaveFocus();
});

it("keeps an inverted date interval in the dialog and points to the invalid field", async () => {
  mount("en");
  await page.getByRole("button", { name: /Dates/ }).click();
  await page.getByLabelText("From").fill("2026-12-15");
  const end = page.getByLabelText("To", { exact: true });
  await end.fill("2026-12-13");
  await page.getByRole("button", { name: "Apply dates" }).click();
  await expect.element(end).toHaveFocus();
  await expect.element(end).toHaveAttribute("aria-invalid", "true");
  await expect.element(end).toHaveAccessibleDescription(en.Catalog.invalidDates);
  expect(appliedFilters()).toEqual(initial);
});

it.each([
  ["pending", "Loading events…"],
  ["nothing", "No matching events"],
  ["retry", "Events could not be loaded"],
])("announces %s without discarding the submitted search", async (term, status) => {
  mount("en");
  const search = page.getByRole("searchbox", { name: "Search" });
  await search.fill(term);
  await userEvent.keyboard("{Enter}");
  await expect.element(page.getByRole("status")).toHaveTextContent(status);
  await expect.element(search).toHaveValue(term);
  if (term === "retry") {
    await page.getByRole("button", { name: "Try again" }).click();
    await expect.element(page.getByRole("link", { name: items[0].title })).toBeVisible();
    await expect.element(search).toHaveValue(term);
  }
  if (term === "nothing") {
    await page.getByRole("button", { name: "Clear filters" }).click();
    await expect.element(search).toHaveValue("");
    await expect.element(search).toHaveFocus();
  }
});

it("fits a 320px screen and visibly focuses search", async () => {
  await page.viewport(320, 800);
  try {
    mount("en");
    const search = page.getByRole("searchbox", { name: "Search" });
    await userEvent.keyboard("{Tab}{Tab}{Tab}{Tab}");
    await expect.element(page.getByRole("link", { name: "Account" })).toHaveFocus();
    await userEvent.keyboard("{Tab}");
    await expect.element(search).toHaveFocus();
    expect(getComputedStyle(search.element()).outlineStyle).not.toBe("none");
    expect(document.documentElement.scrollWidth).toBe(document.documentElement.clientWidth);
    const date = page.getByRole("heading", { name: /December 13/i }).element();
    const event = page.getByRole("link", { name: items[0].title }).element();
    expect(date.getBoundingClientRect().bottom).toBeLessThan(event.getBoundingClientRect().top);
  } finally {
    await page.viewport(1280, 720);
  }
});

it("renders the approved bitmap and typeface with dates beside events on desktop", async () => {
  await page.viewport(1440, 900);
  mount();
  const heading = page.getByRole("heading", { level: 1 }).element();
  const strip = heading.parentElement!.parentElement!;
  const style = getComputedStyle(strip);
  expect(style.backgroundColor).toBe("rgb(255, 133, 61)");
  const url = style.backgroundImage.match(/url\("(.+)"\)/)?.[1];
  expect(url).toBeDefined();
  const bitmap = await createImageBitmap(await (await fetch(url!)).blob());
  expect(bitmap.width).toBeGreaterThan(320);
  bitmap.close();
  await document.fonts.ready;
  expect(
    [...document.fonts].some(
      (font) => font.family.includes("EventHub Unbounded") && font.status === "loaded",
    ),
  ).toBe(true);
  const date = page.getByRole("heading", { name: /13 декабря/i }).element();
  const event = page.getByRole("link", { name: items[0].title }).element();
  expect(date.getBoundingClientRect().right).toBeLessThan(event.getBoundingClientRect().left);
});
