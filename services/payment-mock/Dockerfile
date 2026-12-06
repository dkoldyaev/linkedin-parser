FROM node:22-alpine
WORKDIR /srv
COPY package.json server.mjs ./
ENV NODE_ENV=production PORT=4010 BASE_PATH=/mock-pay
USER node
EXPOSE 4010
CMD ["node", "server.mjs"]
