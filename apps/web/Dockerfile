FROM oven/bun:1.4.4 AS bun
FROM node:26.13.1-bookworm-slim AS dependencies
COPY --from=bun /usr/local/bin/bun /usr/local/bin/bun
WORKDIR /workspace
COPY . .
RUN bun install --frozen-lockfile --ignore-scripts

FROM dependencies AS development
WORKDIR /workspace/apps/web
EXPOSE 3000
CMD ["bun", "run", "dev", "--hostname", "0.0.0.0", "--port", "3000"]

FROM dependencies AS build
ARG NEXT_PUBLIC_API_URL
ENV NEXT_PUBLIC_API_URL=$NEXT_PUBLIC_API_URL
ARG API_INTERNAL_URL
ENV API_INTERNAL_URL=$API_INTERNAL_URL
ARG NEXT_PUBLIC_SENTRY_DSN=""
ENV NEXT_PUBLIC_SENTRY_DSN=$NEXT_PUBLIC_SENTRY_DSN
RUN bun run --cwd apps/web build

FROM node:26.13.1-bookworm-slim AS production
WORKDIR /workspace
ENV NODE_ENV=production WEB_HOST=0.0.0.0 PORT=3000
COPY --from=build --chown=node:node /workspace/apps/web/.next/standalone ./
COPY --from=build --chown=node:node /workspace/apps/web/.next/static ./apps/web/.next/static
COPY --from=build --chown=node:node /workspace/apps/web/.next/validate-env.mjs ./apps/web/.next/validate-env.mjs
COPY --from=build --chown=node:node /workspace/apps/web/scripts/container-start.mjs ./apps/web/scripts/container-start.mjs
USER node
WORKDIR /workspace/apps/web
EXPOSE 3000
CMD ["node", "scripts/container-start.mjs"]
