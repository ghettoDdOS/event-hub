FROM node:22-alpine

WORKDIR /app
COPY apps/partner-api/package.json ./apps/partner-api/package.json
COPY apps/partner-api/src/ ./apps/partner-api/src/
COPY packages/mock-support/ ./packages/mock-support/

ENV NODE_ENV=production
RUN mkdir -p /data && chown node:node /data
USER node
WORKDIR /app/apps/partner-api
EXPOSE 8080
CMD ["node", "src/partner.js"]
