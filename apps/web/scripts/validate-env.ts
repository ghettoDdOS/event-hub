import { createPublicEnv } from "../src/shared/config/env/public-schema";
import { createServerEnv } from "../src/shared/config/env/server-schema";

createServerEnv(process.env.API_INTERNAL_URL);
createPublicEnv(process.env.NEXT_PUBLIC_API_URL);
