import { createPublicEnv } from "../src/shared/config/env/public-schema";
import { createServerEnv, parseConfiguredWebOrigin } from "../src/shared/config/env/server-schema";

createServerEnv(process.env.API_INTERNAL_URL);
parseConfiguredWebOrigin(process.env.WEB_ORIGIN);
createPublicEnv(process.env.NEXT_PUBLIC_API_URL);
