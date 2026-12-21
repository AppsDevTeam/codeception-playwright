# Instalace jako v projektu: balíček (tady zabalený z pracovní kopie) jako závislost serveru, verze playwrightu
# přes overrides podle base image, který má její prohlížeče předinstalované
FROM mcr.microsoft.com/playwright:v1.64.1-noble
ARG PLAYWRIGHT_VERSION=1.64.1

COPY package.json server.js /tmp/package/
WORKDIR /opt/playwright-server
RUN npm pack --pack-destination /tmp /tmp/package \
	&& npm init -y > /dev/null \
	&& npm pkg set overrides.playwright=$PLAYWRIGHT_VERSION \
	&& npm install --omit=dev --no-audit --no-fund /tmp/adt-codeception-playwright-*.tgz

USER pwuser
CMD ["/opt/playwright-server/node_modules/.bin/codeception-playwright-server"]
