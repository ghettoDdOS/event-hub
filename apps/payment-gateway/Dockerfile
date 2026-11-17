FROM node:22-alpine

WORKDIR /app
COPY apps/payment-gateway/package.json ./apps/payment-gateway/package.json
COPY apps/payment-gateway/src/ ./apps/payment-gateway/src/
COPY packages/mock-support/ ./packages/mock-support/

ENV NODE_ENV=production
RUN mkdir -p /data && chown node:node /data
USER node
WORKDIR /app/apps/payment-gateway
EXPOSE 8080
CMD ["node", "src/gateway.js"]
