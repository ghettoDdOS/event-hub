FROM node:22-alpine

WORKDIR /app
COPY apps/mail-chaos/package.json ./apps/mail-chaos/package.json
COPY apps/mail-chaos/src/ ./apps/mail-chaos/src/
COPY packages/mock-support/ ./packages/mock-support/

ENV NODE_ENV=production
RUN mkdir -p /data && chown node:node /data
USER node
WORKDIR /app/apps/mail-chaos
CMD ["node", "src/mail-chaos.js"]
