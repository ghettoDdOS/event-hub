import { describe, expect, it } from "vitest";

import { createPublicEnv } from "../../src/shared/config/env/public-schema";
import { createServerEnv } from "../../src/shared/config/env/server-schema";

describe("API environment boundaries", () => {
  it.each([undefined, "", "broken", "file:///tmp/api", "ftp://api.test"])(
    "rejects public API URL %s",
    (value) => {
      expect(() => createPublicEnv(value)).toThrow();
    },
  );
  it.each([undefined, "", "broken", "file:///tmp/api"])("rejects internal API URL %s", (value) => {
    expect(() => createServerEnv(value)).toThrow();
  });
  describe.each([
    ["public", createPublicEnv],
    ["internal", createServerEnv],
  ] as const)("%s API origin", (_name, createEnv) => {
    it.each([
      "https://api.example.test/v1",
      "https://api.example.test/?tenant=web",
      "https://api.example.test/#context",
      "https://user@api.example.test",
      "https://:password@api.example.test",
      "https://user:password@api.example.test",
    ])("rejects non-origin configuration %s through env validation", (value) => {
      expect(() => createEnv(value)).toThrow("Invalid environment variables");
    });

    it.each([
      "https://api.example.test/",
      "http://api:8080",
      "http://127.0.0.1:8080/",
      "http://[::1]:8080",
    ])("accepts API origin %s without changing its value", (value) => {
      expect(Object.values(createEnv(value))).toEqual([value]);
    });
  });
  it("keeps public configuration limited to the browser URL", () => {
    expect(createPublicEnv("https://api.example.test")).toEqual({
      NEXT_PUBLIC_API_URL: "https://api.example.test",
    });
    expect(createServerEnv("http://api:8080")).toEqual({ API_INTERNAL_URL: "http://api:8080" });
  });
});
