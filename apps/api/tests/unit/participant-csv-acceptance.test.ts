import { expect, test } from "vitest";

import {
  verifyCsvBytes,
  verifyCsvAudit,
  verifyCsvDatabase,
  verifyRevokedBody,
} from "../Product/participant-csv-evidence.mts";

const expected = Buffer.from(
  '\uFEFFe-mail,имя,дата записи,статус записи\r\nperson@example.test,"Имя,\r\nс переносом",,Бронь\r\n',
);

test("CSV evidence compares the complete independent reference, including multiline cells", () => {
  expect(verifyCsvBytes(Buffer.from(expected), expected)).toMatchObject({
    bytes: expected.length,
    sha256: expect.stringMatching(/^[a-f0-9]{64}$/),
  });
});

test("CSV evidence accepts the quoted header emitted by the PHP writer", () => {
  const reference = Buffer.from(
    '\uFEFFe-mail,имя,"дата записи","статус записи"\r\nperson@example.test,"Имя,\r\nс переносом",,Бронь\r\n',
  );
  expect(verifyCsvBytes(reference, reference)).toMatchObject({ bytes: reference.length });
});

test.each([
  expected.subarray(3),
  Buffer.from(expected.toString().replace("Бронь", "Истекла")),
  Buffer.concat([expected, Buffer.from("extra@example.test,Extra,,Бронь\r\n")]),
  Buffer.from("\uFEFFe-mail,имя,дата записи,статус записи\r\n"),
])("CSV evidence refuses missing BOM, changed cells, extra rows and truncation", (actual) => {
  expect(() => verifyCsvBytes(actual, expected)).toThrow();
});

test("CSV mismatch diagnostics never print participant cells", () => {
  let failure: unknown;
  try {
    verifyCsvBytes(Buffer.from("private@example.test,Secret name"), expected);
  } catch (error) {
    failure = error;
  }
  expect(failure).toBeInstanceOf(Error);
  expect(String(failure)).not.toMatch(/private@example|Secret name|person@example/);
});

const evidence = {
  actorId: "11111111-1111-4111-8111-111111111111",
  eventId: "22222222-2222-4222-8222-222222222222",
  filterStatus: null,
  createRequestId: "csv-create",
  downloadRequestId: "csv-download",
  replayRequestId: "csv-replay",
  deniedRequestIds: ["csv-denied-download", "csv-denied-status", "csv-denied-list"],
};
const rows = [
  {
    actor_account_id: evidence.actorId,
    target_id: evidence.eventId,
    subject: "status:all",
    action: "participant.csv_export.create",
    result: "accepted",
    request_id: "csv-create",
  },
  {
    actor_account_id: evidence.actorId,
    target_id: evidence.eventId,
    subject: "status:all",
    action: "participant.csv_export.download",
    result: "allowed",
    request_id: "csv-download",
  },
];

test("audit evidence requires the correlated create and download without a denied issuance", () => {
  expect(() => verifyCsvAudit(rows, evidence)).not.toThrow();
  expect(() =>
    verifyCsvAudit([...rows, { ...rows[1], request_id: "csv-denied-download" }], evidence),
  ).toThrow();
});

test.each([
  [],
  rows.slice(0, 1),
  [...rows, rows[1]],
  [rows[0], { ...rows[1], actor_account_id: "another-actor" }],
  [rows[0], { ...rows[1], target_id: "another-event" }],
  [rows[0], { ...rows[1], subject: "status:held" }],
  [rows[0], { ...rows[1], result: "denied" }],
  [...rows, { ...rows[0], request_id: "csv-replay" }],
])("audit evidence rejects missing, duplicate or mismatched authorization", (actual) => {
  expect(() => verifyCsvAudit(actual, evidence)).toThrow();
});

test("database evidence detects an extra export or intent despite an idempotent response", () => {
  expect(() => verifyCsvDatabase({ audit: rows, exports: 1, intents: 1 }, evidence)).not.toThrow();
  expect(() => verifyCsvDatabase({ audit: rows, exports: 2, intents: 1 }, evidence)).toThrow();
  expect(() => verifyCsvDatabase({ audit: rows, exports: 1, intents: 2 }, evidence)).toThrow();
});

test("revoked API response rejects protected extra fields and PII in a valid Problem", () => {
  const problem = {
    type: "about:blank",
    title: "Forbidden",
    status: 403,
    code: "ORGANIZATIONAL_ACCESS_REQUIRED",
    requestId: "denied",
  };
  expect(() => verifyRevokedBody(JSON.stringify(problem), ["person@example.test"])).not.toThrow();
  expect(() =>
    verifyRevokedBody(JSON.stringify({ ...problem, participants: [] }), ["person@example.test"]),
  ).toThrow();
  expect(() =>
    verifyRevokedBody(JSON.stringify({ ...problem, detail: "person@example.test" }), [
      "person@example.test",
    ]),
  ).toThrow();
});
