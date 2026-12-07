# Task F-003: headless browser for screenshots. Browsers come from the official Playwright image;
# only the matching npm package is added, so a screenshot run needs no network at run time.
FROM mcr.microsoft.com/playwright:v1.56.1-jammy

RUN npm install -g --no-fund --no-audit playwright@1.56.1

ENV NODE_PATH=/usr/lib/node_modules
WORKDIR /work
