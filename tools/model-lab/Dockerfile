# Skynet model lab: Vue UI + zero-dependency Node server (runs .ts natively on Node 24).
FROM node:24-slim AS build
WORKDIR /lab
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM node:24-slim
ENV NODE_ENV=production LAB_PORT=5180
WORKDIR /lab
COPY server ./server
COPY shared ./shared
COPY package.json ./
COPY --from=build /lab/dist ./dist
EXPOSE 5180
CMD ["node", "server/index.ts"]
