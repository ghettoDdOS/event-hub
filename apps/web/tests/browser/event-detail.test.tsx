import { flushSync } from "react-dom";
import { createRoot, type Root } from "react-dom/client";
import { afterEach, expect, it } from "vitest";
import { page } from "vitest/browser";

import "../../src/_app/styles/globals.css";
import { EventDetailScreen, type EventDetail } from "../../src/_pages/catalog";
import en from "../../src/shared/i18n/messages/en.json";
import ru from "../../src/shared/i18n/messages/ru.json";

let root: Root | undefined;
afterEach(() => {
  flushSync(() => root?.unmount());
  document.body.replaceChildren();
});

function render(detail: EventDetail, locale: "ru" | "en" = "en") {
  const container = document.createElement("div");
  document.body.append(container);
  root = createRoot(container);
  flushSync(() =>
    root!.render(
      <EventDetailScreen
        locale={locale}
        localeHref={locale === "en" ? "/ru/events/test" : "/en/events/test"}
        backHref={`/${locale}?q=ai`}
        messages={(locale === "en" ? en : ru).Catalog}
        detailMessages={(locale === "en" ? en : ru).EventDetail}
        detail={detail}
      />,
    ),
  );
}

it("shows the event’s venue date, price, programme and server registration state", async () => {
  render({
    kind: "full",
    title: "Applied AI",
    startsAt: "2026-12-12T22:30:00Z",
    timeZone: "Asia/Yekaterinburg",
    city: "Yekaterinburg",
    venue: "Lecture hall",
    address: "1 Example Street",
    topics: ["Engineering"],
    priceMinor: 0,
    availability: { state: "notOpen", remainingPlaces: 15 },
    description: "Learn about model evaluation.",
    programme: "From dataset to production",
    speakers: [{ id: "speaker", name: "Example speaker", position: "Engineer" }],
  });
  await expect.element(page.getByRole("heading", { name: "Applied AI" })).toBeVisible();
  await expect.element(page.getByText(/December 13, 2026.*03:30, Yekaterinburg/)).toBeVisible();
  await expect.element(page.getByText(/Asia\/Yekaterinburg/)).toBeVisible();
  await expect.element(page.getByText("Free")).toBeVisible();
  await expect.element(page.getByText("Registration not open yet")).toBeVisible();
  await expect.element(page.getByRole("heading", { name: "Programme" })).toBeVisible();
  await expect.element(page.getByText("Example speaker")).toBeVisible();
  await expect
    .element(page.getByRole("button", { name: /register|book|pay/i }))
    .not.toBeInTheDocument();
  await expect
    .element(page.getByRole("link", { name: "Back to calendar" }))
    .toHaveAttribute("href", "/en?q=ai");
});

it.each([
  ["withdrawn", "Мероприятие снято с публикации"],
  ["error", "Не удалось загрузить мероприятие"],
  ["missing", "Мероприятие не найдено"],
] as const)(
  "renders a distinct neutral %s state without private details",
  async (kind, heading) => {
    render({ kind }, "ru");
    await expect.element(page.getByRole("heading", { name: heading })).toBeVisible();
    await expect.element(page.getByRole("heading", { name: "Программа" })).not.toBeInTheDocument();
    await expect
      .element(page.getByRole("link", { name: "К календарю" }))
      .toHaveAttribute("href", "/ru?q=ai");
  },
);
