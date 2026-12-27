FROM node:24-alpine
WORKDIR /app
COPY server.mjs ./
COPY public ./public
USER node
CMD ["node", "server.mjs"]
