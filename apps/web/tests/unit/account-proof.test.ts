import { expect, it } from "vitest";

import { parseAccountProof } from "../../src/_pages/account/model/proof";

const proof = "A".repeat(43);

it("accepts only the canonical fragment written into an account email", () => {
  expect(parseAccountProof(`#proof=${proof}`)).toBe(proof);
  for (const fragment of [
    "",
    `?proof=${proof}`,
    `#proof=${proof}&proof=${proof}`,
    `#proof=${proof}&other=1`,
    `#proof=%41${proof.slice(1)}`,
    `#proof=${proof}=`,
  ]) {
    expect(parseAccountProof(fragment)).toBeNull();
  }
});
