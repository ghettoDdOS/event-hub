import { readFile } from "node:fs/promises";

const duration = (value) => Number.isFinite(value) && value >= 0;
const p95 = (values) =>
  values.length ? values.toSorted((a, b) => a - b)[Math.ceil(values.length * 0.95) - 1] : null;
const within = (value, threshold) => (value === null ? null : value <= threshold);

function valid(row) {
  return (
    Number.isSafeInteger(row?.user) &&
    row.user > 0 &&
    typeof row.webOk === "boolean" &&
    typeof row.noCapacity === "boolean" &&
    duration(row.webMs) &&
    duration(row.orderMs) &&
    [1, 2].includes(row.places) &&
    (row.orderStatus === null ||
      (Number.isInteger(row.orderStatus) && row.orderStatus >= 100 && row.orderStatus <= 599)) &&
    (row.orderId === null ||
      (typeof row.orderId === "string" && !!row.orderId && row.orderStatus === 201)) &&
    (!row.noCapacity || row.orderStatus === 409)
  );
}

export function summarizeLoad({ rows } = {}) {
  if (
    !Array.isArray(rows) ||
    !rows.length ||
    !rows.every(valid) ||
    new Set(rows.map(({ user }) => user)).size !== rows.length
  ) {
    throw new Error("Invalid load evidence.");
  }
  const webOk = rows.filter(({ webOk }) => webOk);
  const accepted = rows.filter(({ orderId }) => orderId !== null);
  const noCapacity = rows.filter((row) => row.noCapacity).length;
  const transportFailure = rows.filter(({ orderStatus }) => orderStatus === null).length;
  const serverErrors = rows.filter(({ orderStatus }) => orderStatus >= 500).length;
  const web = {
    successful: webOk.length,
    failed: rows.length - webOk.length,
    successfulP95Ms: p95(webOk.map(({ webMs }) => webMs)),
  };
  const booking = {
    accepted: accepted.length,
    acceptedPlaces: accepted.reduce((sum, { places }) => sum + places, 0),
    duplicateAcceptedIds: accepted.length - new Set(accepted.map(({ orderId }) => orderId)).size,
    noCapacity,
    transportFailure,
    unexpectedHttp: rows.length - accepted.length - noCapacity - transportFailure,
    serverErrors,
    serverErrorRate: serverErrors / rows.length,
    acceptedP95Ms: p95(accepted.map(({ orderMs }) => orderMs)),
  };
  return {
    attempts: rows.length,
    web,
    booking,
    localTargets: {
      webP95: within(web.successfulP95Ms, 1_000),
      acceptedOrderP95: within(booking.acceptedP95Ms, 2_000),
      bookingServerErrorRate: booking.serverErrorRate < 0.01,
    },
  };
}

if (import.meta.main) {
  try {
    if (process.argv.length !== 3) throw new Error("Expected one evidence file.");
    console.log(
      JSON.stringify(summarizeLoad(JSON.parse(await readFile(process.argv[2], "utf8"))), null, 2),
    );
  } catch {
    console.error("Usage: node infra/acceptance/report.mjs <valid load evidence JSON>");
    process.exitCode = 1;
  }
}
