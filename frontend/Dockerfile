# Node.js LTS + Angular CLI (installed from package.json) for development, tests and builds.
FROM node:26.15.1-trixie-slim

ENV NG_CLI_ANALYTICS=false \
    NPM_CONFIG_UPDATE_NOTIFIER=false \
    NPM_CONFIG_FUND=false

COPY docker-entrypoint.sh /usr/local/bin/photoz-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/photoz-entrypoint && chmod +x /usr/local/bin/photoz-entrypoint

WORKDIR /app
ENTRYPOINT ["photoz-entrypoint"]
CMD ["npm", "start"]
