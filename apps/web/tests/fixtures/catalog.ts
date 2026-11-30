import type { IncomingMessage, ServerResponse } from "node:http";

import type { CatalogEventCard, CatalogEventDetails } from "@eventhub/api-client/types";

const publicId = "75b71339-59e8-4e75-b86b-50c559d532fe";
const anotherId = "68362dac-f3a5-4060-b062-a692f736143f";
const hiddenId = "cd472c7e-a001-432b-96d0-9e4ed4ffb6a2";
const errorId = "ba74bcee-ea11-4ebe-ba63-90feb051501c";
const cityId = "3536b5d9-c3bf-4f3e-b523-252d07ffb18f";
const venueId = "561b7ca6-dd85-42a5-8701-eeb008075301";
const topicId = "7679eb00-c27e-4143-8142-dac318eddcf2";
const requestId = "catalog-fixture";
const cursor = "fixture.continuation";

export function respondCatalog(request: IncomingMessage, response: ServerResponse, url: URL) {
  if (!/^\/api\/events(?:\/[^/]+(?:\/availability)?)?$/.test(url.pathname)) return false;
  response.setHeader("X-Request-ID", requestId);
  const send = (body: unknown) => response.end(JSON.stringify(body));
  function problem(status: number, code: string) {
    response.writeHead(status, { "Content-Type": "application/problem+json" });
    send({ type: "about:blank", title: "External diagnostic", status, code, requestId });
  }
  const [, , , id, availability] = url.pathname.split("/");
  const locale = url.searchParams.get("locale");
  const ru = locale === "ru";
  function card(eventId: string): CatalogEventCard {
    return {
      title:
        eventId === hiddenId
          ? "Private workshop"
          : eventId === anotherId
            ? ru
              ? "Практикум по дизайну"
              : "Design workshop"
            : ru
              ? "Инженерный практикум"
              : "Engineering workshop",
      city: { id: cityId, name: ru ? "Москва" : "Moscow" },
      venue: { id: venueId, name: ru ? "Лаборатория" : "Lab" },
      topics: [{ id: topicId, name: ru ? "Инженерия" : "Engineering" }],
      cover: null,
      priceMinor: 0,
      currency: "RUB",
      availability: {
        eventId,
        visibility: "full",
        timeZone: "Europe/Moscow",
        startsAt: "2026-12-02T21:30:00Z",
        registrationOpensAt: "2026-11-21T18:00:00Z",
        registrationClosesAt: "2026-12-02T21:30:00Z",
        serverNow: "2026-11-27T17:00:00Z",
        registrationState: eventId === hiddenId ? "withdrawn" : "open",
        remainingPlaces: eventId === hiddenId ? 0 : 3,
      },
    };
  }
  if (request.method !== "GET") {
    problem(405, "METHOD_NOT_ALLOWED");
  } else if (!availability && locale !== "ru" && locale !== "en") {
    problem(400, "INVALID_LOCALE");
  } else if (!id) {
    if (
      request.headers.cookie ||
      request.headers.authorization ||
      request.headers["x-csrf-token"]
    ) {
      problem(400, "INVALID_CATALOG_FILTER");
      return true;
    }
    const continuation = url.searchParams.get("cursor");
    const q = url.searchParams.get("q");
    if (continuation && q === "restart") {
      problem(409, "CATALOG_GENERATION_CHANGED");
      return true;
    }
    if (continuation && continuation !== cursor) {
      problem(400, "INVALID_CURSOR");
      return true;
    }
    const items = [card(publicId), card(anotherId)].filter((item) => {
      const params = url.searchParams;
      const day = "2026-12-03";
      return (
        (!q ||
          ["all", "restart"].includes(q) ||
          item.title.toLowerCase().includes(q.toLowerCase())) &&
        (!params.has("cityId") || params.get("cityId") === cityId) &&
        (!params.has("topicId") || params.get("topicId") === topicId) &&
        (!params.has("fromDate") || params.get("fromDate")! <= day) &&
        (!params.has("toDate") || params.get("toDate")! >= day)
      );
    });
    const size = Number(url.searchParams.get("pageSize") ?? 20);
    const offset = continuation ? size : 0;
    send({
      items: items.slice(offset, offset + size),
      nextCursor: items.length > offset + size ? cursor : null,
    });
  } else if (id === errorId) {
    problem(503, "CATALOG_UNAVAILABLE");
  } else if (![publicId, anotherId, hiddenId].includes(id)) {
    problem(404, "EVENT_NOT_FOUND");
  } else {
    if (id === hiddenId) {
      response.setHeader("X-Robots-Tag", "noindex");
      if (request.headers.cookie !== "eventhub_session=fixture-access") {
        send({ visibility: "withdrawn", eventId: id });
        return true;
      }
    }
    const event = card(id);
    const detail: CatalogEventDetails = {
      visibility: "full",
      card: event,
      description: ru ? "<p>Мастерская</p>" : "<p>Hands-on workshop</p>",
      program: ru ? "<p>Практика</p>" : "<p>Practical session</p>",
      venueAddress: ru ? "Улица Пример, 1" : "1 Sample Street",
      speakers: [],
    };
    send(availability ? event.availability : detail);
  }
  return true;
}
