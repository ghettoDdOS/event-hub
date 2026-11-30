import type { NextConfig } from "next";
import createNextIntlPlugin from "next-intl/plugin";

import { publicEnv } from "./src/shared/config/env/public";
import { createServerEnv, parseConfiguredWebOrigin } from "./src/shared/config/env/server-schema";

createServerEnv(process.env.API_INTERNAL_URL);
parseConfiguredWebOrigin(process.env.WEB_ORIGIN);
void publicEnv.NEXT_PUBLIC_API_URL;

const config: NextConfig = { output: "standalone", htmlLimitedBots: /.*/ };
export default createNextIntlPlugin("./src/shared/i18n/request.ts")(config);
