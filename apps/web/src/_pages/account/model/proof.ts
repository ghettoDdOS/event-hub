import { proofSecretSchema } from "@eventhub/api-client/schemas";

export function parseAccountProof(fragment: string): string | null {
  if (!fragment.startsWith("#proof=")) return null;
  const parsed = proofSecretSchema.safeParse(fragment.slice("#proof=".length));
  return parsed.success ? parsed.data : null;
}
