import { z } from "zod";

export const apiOriginSchema = z.url({ protocol: /^https?$/ }).refine(
  (value) => {
    try {
      const url = new URL(value);
      return !url.username && !url.password && url.pathname === "/" && !url.search && !url.hash;
    } catch {
      return false;
    }
  },
  { error: "Expected an API origin without credentials, path, query or fragment" },
);
