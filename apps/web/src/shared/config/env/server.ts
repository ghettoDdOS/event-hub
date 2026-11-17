import "server-only";
import { createServerEnv } from "./server-schema";

export const serverEnv = createServerEnv(process.env.API_INTERNAL_URL);
