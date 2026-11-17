import { createPublicEnv } from "./public-schema";

export const publicEnv = createPublicEnv(process.env.NEXT_PUBLIC_API_URL);
