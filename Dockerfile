# syntax=docker/dockerfile:1
FROM php:8.5-fpm AS base

# The php:8.5-fpm tag moves with every PHP release, but a build that reuses a cached base layer keeps
# the older PHP. 8.5.14 is the php.net security release of 2026-12-17; the build fails rather than ship
# anything older.
ARG PHP_MINIMUM_VERSION="8.5.14"
RUN php -r 'exit(version_compare(PHP_VERSION, getenv("PHP_MINIMUM_VERSION"), ">=") ? 0 : 1);' \
    || { echo "PHP $(php -r 'echo PHP_VERSION;') is older than the required $PHP_MINIMUM_VERSION. Build with --pull to fetch the current base image."; exit 1; }

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    sudo \
    unzip \
    zip \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libonig-dev \
    libxml2-dev \
    libicu-dev \
    libsqlite3-dev \
    sqlite3 \
    nginx \
    supervisor \
    cron \
    chromium \
    ffmpeg \
    python3-dkim \
    ca-certificates \
    gnupg \
    openssl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
    pdo_sqlite \
    pdo_mysql \
    mbstring \
    xml \
    gd \
    zip \
    bcmath \
    pcntl \
    sockets \
    intl \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

ENV CHROME_PATH=/usr/bin/chromium
ENV PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true
ENV PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium

# Incus client — used by the queue worker to manage sandbox containers
# on the host. The host's Incus Unix socket is mounted at runtime; the
# www-data user is added to the matching `incus-admin` group via
# entrypoint.sh so it can talk to the daemon.
RUN install -m 0755 -d /etc/apt/keyrings \
    && curl -fsSL https://pkgs.zabbly.com/key.asc -o /etc/apt/keyrings/zabbly.asc \
    && chmod a+r /etc/apt/keyrings/zabbly.asc \
    && echo "deb [signed-by=/etc/apt/keyrings/zabbly.asc] https://pkgs.zabbly.com/incus/stable $(. /etc/os-release && echo "$VERSION_CODENAME") main" > /etc/apt/sources.list.d/zabbly-incus.list

RUN curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get update && apt-get install -y --no-install-recommends \
        nodejs \
        incus-client \
    && rm -rf /var/lib/apt/lists/*

# Claude Code CLI is installed in two places:
#  - Inside each Incus sandbox (where the agent actually runs), and
#  - Here, on the yak app container, so the /skills dashboard page can
#    install/uninstall/update plugins. Skills written to /home/yak/.claude
#    are mounted from the host and pushed into each sandbox at create time.
RUN npm install -g @anthropic-ai/claude-code

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV HOME=/var/www
ENV CLAUDE_CONFIG_DIR=/home/yak/.claude

# ── Build frontend assets ────────────────────────────────────────────
FROM base AS build

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts

COPY package.json package-lock.json* ./
RUN npm ci --include=optional

COPY . .
# Source maps upload to Sentry only when the token secret, SENTRY_ORG and SENTRY_PROJECT are all present.
# The token is a BuildKit secret, so it never lands in an image layer.
ARG YAK_COMMIT=""
ARG SENTRY_ORG=""
ARG SENTRY_PROJECT=""
RUN --mount=type=secret,id=sentry_auth_token \
    YAK_COMMIT="$YAK_COMMIT" SENTRY_ORG="$SENTRY_ORG" SENTRY_PROJECT="$SENTRY_PROJECT" \
    SENTRY_AUTH_TOKEN="$(cat /run/secrets/sentry_auth_token 2>/dev/null || true)" \
    npm run build

# Install Remotion project deps for the video walkthrough renderer.
# Built inside the image so node_modules is Linux-native and carried
# through to the production stage via COPY --from=build.
RUN cd video && npm install --no-audit --no-fund

# Bundle the theme settings page's live <Player> preview and publish it (plus
# the sample still it resolves through staticFile()) under public/vendor/.
RUN cd video && npm run build:preview \
    && mkdir -p /app/public/vendor/v3 \
    && cp /app/video/dist/preview.js /app/public/vendor/video-preview.js \
    && cp /app/video/public/v3/preview-still.jpg /app/public/vendor/v3/preview-still.jpg

# Bake Remotion's Chrome Headless Shell into the image. Remotion otherwise
# downloads it on first render into node_modules/.remotion (its
# getDownloadsCacheDir()), which the www-data render worker cannot write.
RUN cd video && npx remotion browser ensure

# Build yak-browser bundle. IncusSandboxManager::pushYakBrowser() reads
# sandbox-tools/yak-browser/dist/yak-browser.js at runtime and pushes it
# into each fresh Incus sandbox, so the bundle must exist inside the
# host image. Produces a single standalone JS file (no runtime deps).
RUN cd sandbox-tools/yak-browser && npm install --no-audit --no-fund && npm run build

# ── Agent runner bundle ──────────────────────────────────────────────
# runner/ plus its production node_modules, packed as one tarball with a version
# hash. ThreadCommands and OneShotRuns push it into a sandbox whose
# /opt/yak-runner/.version differs, so every app deploy carries the runner.
FROM base AS runner-bundle

WORKDIR /app
COPY runner ./runner
COPY scripts/build-runner-bundle.sh scripts/verify-runner-bundle.sh ./scripts/
RUN ./scripts/build-runner-bundle.sh /out && ./scripts/verify-runner-bundle.sh /out

# ── Production image ─────────────────────────────────────────────────
FROM base AS production

WORKDIR /app

COPY --from=build /app /app
COPY --from=runner-bundle /out /opt/yak-runner-bundle

RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

COPY docker/nginx.conf /etc/nginx/sites-available/default
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-yak.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/yak.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

RUN chown -R www-data:www-data /app/storage /app/bootstrap/cache \
    && chmod -R 775 /app/storage /app/bootstrap/cache \
    && mkdir -p /app/video/node_modules/.cache /app/video/node_modules/.remotion \
    && chown -R www-data:www-data /app/video/node_modules/.cache /app/video/node_modules/.remotion

RUN mkdir -p /data \
    && chown -R www-data:www-data /data \
    && chmod -R 775 /data

# Claude config dir is mounted from the host at runtime; it holds the
# shared Claude Max session token that gets pushed into each sandbox.
RUN mkdir -p /home/yak/.claude

EXPOSE 80

# Set last so a new commit does not invalidate the cached layers above.
ARG YAK_COMMIT=""
ENV SENTRY_RELEASE=${YAK_COMMIT}

VOLUME ["/data", "/home/yak/.claude"]

ENTRYPOINT ["entrypoint.sh"]
CMD ["supervisord", "-n", "-c", "/etc/supervisor/conf.d/yak.conf"]
