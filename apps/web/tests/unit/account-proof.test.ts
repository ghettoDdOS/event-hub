import { expect, it } from "vitest";

import { readProof } from "../../src/_pages/account/model/proof";

it("reads only a single valid proof from the fragment", () => {
  const proof = "A".repeat(43);
  expect(readProof(`#proof=${proof}`)).toBe(proof);
  expect(readProof(`#proof=${proof}&proof=${proof}`)).toBeNull();
  expect(readProof("?proof=" + proof)).toBeNull();
  expect(readProof("#proof=short")).toBeNull();
});
