# PHP image for the local compatibility matrix. Built by tools/matrix.sh.
# It also carries the pinned Node (from .nvmrc) for test:js and test:browser,
# and Playwright's Chromium with its system libraries for test:browser.
ARG PHP_IMAGE=php:8.3.36-cli-bookworm
FROM composer:2.11.1 AS composer
FROM ${PHP_IMAGE}

RUN apt-get update \
	&& apt-get install -y --no-install-recommends \
		ca-certificates curl default-mysql-client git iproute2 libicu-dev libzip-dev rsync unzip zip \
	&& docker-php-ext-install -j"$(nproc)" intl mysqli zip \
	&& rm -rf /var/lib/apt/lists/*

# Node: the official linux-x64 build, checked against its SHA-256 from
# https://nodejs.org/dist/v22.19.0/SHASUMS256.txt. Raise together with .nvmrc.
ARG NODE_VERSION=22.19.0
ARG NODE_SHA256=c0649af18e6a24f6fe5535a3e86b341dd49a8e71117c8b68bde973ef834f16f2
RUN curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-x64.tar.xz" -o /tmp/node.tar.xz \
	&& echo "${NODE_SHA256}  /tmp/node.tar.xz" | sha256sum --check --strict - \
	&& tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 --no-same-owner \
	&& rm /tmp/node.tar.xz \
	&& node --version && npm --version

# Playwright's Chromium and the system libraries it needs, for the
# @playwright/test version in package.json (tools/matrix.sh passes it), so
# the browser is the one the locked Playwright expects. Readable by the
# unprivileged user the cells run as.
ARG PLAYWRIGHT_VERSION=1.65.0
ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright
RUN npx -y "playwright@${PLAYWRIGHT_VERSION}" install --with-deps chromium \
	&& chmod -R a+rX "$PLAYWRIGHT_BROWSERS_PATH" \
	&& rm -rf /root/.npm /var/lib/apt/lists/*

# No memory limit for PHP, as on the command line of Debian's and Ubuntu's
# PHP. The image keeps PHP's built-in 128 MB, which phpcs over the whole tree
# and the integration suite, one process per configuration, run out of.
RUN echo 'memory_limit = -1' > "$PHP_INI_DIR/conf.d/sitechorus-matrix.ini"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /workspace
