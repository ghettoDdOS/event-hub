import { tmpdir } from "node:os";
import path from "node:path";

import { pluginFetch } from "@kubb/plugin-fetch";
import { pluginTs } from "@kubb/plugin-ts";
import { pluginZod } from "@kubb/plugin-zod";
import { defineConfig } from "kubb/config";

const temporaryOutput = process.env.EVENTHUB_CODEGEN_OUTPUT || undefined;
if (
  temporaryOutput &&
  !path.resolve(temporaryOutput).startsWith(path.join(tmpdir(), "eventhub-codegen-"))
) {
  throw new Error(
    "Temporary codegen output must be an eventhub-codegen directory in the OS temp directory",
  );
}

export default defineConfig({
  input: "../contracts/eventhub/openapi/openapi.yaml",
  output: {
    path: temporaryOutput ?? "./src/generated",
    clean: !temporaryOutput,
    barrel: { type: "named" },
  },
  plugins: [
    pluginTs({ output: { path: "types" } }),
    pluginZod({ output: { path: "schemas" } }),
    pluginFetch({ output: { path: "client" }, validator: "zod" }),
  ],
});
