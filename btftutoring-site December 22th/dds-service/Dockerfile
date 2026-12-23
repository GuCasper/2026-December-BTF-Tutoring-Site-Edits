FROM node:22-bookworm-slim

WORKDIR /app
COPY vendor/bridge-dds ./vendor/bridge-dds
COPY minibridge-dds-analysis.mjs ./minibridge-dds-analysis.mjs
COPY dds-service ./dds-service

ENV NODE_ENV=production
ENV PORT=8080
EXPOSE 8080

USER node
CMD ["node", "dds-service/server.js"]
