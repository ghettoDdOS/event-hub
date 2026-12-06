import assert from "node:assert/strict";
import { createHash } from "node:crypto";

import { parse } from "csv-parse/sync";

export function verifyCsvBytes(actual: Uint8Array, expected: Uint8Array) {
  const bytes = Buffer.from(actual);
  const reference = Buffer.from(expected);
  assert.ok(
    reference.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf])),
    "Reference lacks BOM",
  );
  let records: unknown;
  try {
    records = parse(reference, { bom: true, record_delimiter: "\r\n" });
  } catch {
    throw new Error("Reference CSV is invalid");
  }
  assert.ok(
    Array.isArray(records) &&
      JSON.stringify(records[0]) ===
        JSON.stringify(["e-mail", "имя", "дата записи", "статус записи"]),
    "Reference header is invalid",
  );
  assert.ok(bytes.equals(reference), "CSV bytes differ from the independent reference");
  return { bytes: bytes.length, sha256: createHash("sha256").update(bytes).digest("hex") };
}

export type CsvAuditEvidence = {
  actorId: string;
  eventId: string;
  filterStatus: string | null;
  createRequestId: string;
  downloadRequestId: string;
  replayRequestId: string;
  deniedRequestIds: string[];
};

export function verifyCsvDatabase(database: unknown, evidence: CsvAuditEvidence) {
  assert.ok(
    database !== null &&
      typeof database === "object" &&
      "exports" in database &&
      database.exports === 1 &&
      "intents" in database &&
      database.intents === 1 &&
      "audit" in database,
    "Expected one export and one CSV outbox intent after replay",
  );
  verifyCsvAudit(database.audit, evidence);
}

export function verifyRevokedBody(body: string, markers: string[]) {
  const problem: unknown = JSON.parse(body);
  assert.ok(
    problem !== null &&
      typeof problem === "object" &&
      !Array.isArray(problem) &&
      "code" in problem &&
      problem.code === "ORGANIZATIONAL_ACCESS_REQUIRED",
    "Expected a revoked-access Problem",
  );
  assert.ok(
    Object.keys(problem).every((key) =>
      ["type", "title", "status", "code", "detail", "instance", "requestId", "errors"].includes(
        key,
      ),
    ),
    "Protected fields present in a revoked-access response",
  );
  const strings = (value: unknown): string[] => {
    if (typeof value === "string") return [value];
    if (value !== null && typeof value === "object") return Object.values(value).flatMap(strings);
    return [];
  };
  assert.ok(
    strings(problem).every((value) => markers.every((marker) => !value.includes(marker))),
    "Revoked-access response exposes participant data",
  );
}

export function verifyCsvAudit(rows: unknown, evidence: CsvAuditEvidence) {
  assert.ok(
    new Set([evidence.createRequestId, evidence.downloadRequestId, evidence.replayRequestId])
      .size === 3,
    "Creation, replay and issuance must have distinct request IDs",
  );
  assert.ok(Array.isArray(rows) && rows.length === 2, "Expected exactly two scoped CSV audit rows");
  for (const [requestId, action, result] of [
    [evidence.createRequestId, "participant.csv_export.create", "accepted"],
    [evidence.downloadRequestId, "participant.csv_export.download", "allowed"],
  ]) {
    const matches = rows.filter(
      (row: unknown) =>
        row !== null &&
        typeof row === "object" &&
        "request_id" in row &&
        row.request_id === requestId,
    );
    assert.ok(matches.length === 1, "Missing or duplicate CSV audit entry");
    const row = matches[0];
    assert.ok(
      row.actor_account_id === evidence.actorId &&
        row.target_id === evidence.eventId &&
        row.subject === `status:${evidence.filterStatus ?? "all"}` &&
        row.action === action &&
        row.result === result &&
        !evidence.deniedRequestIds.includes(row.request_id),
      "CSV audit metadata does not match the authorized operation",
    );
  }
}
