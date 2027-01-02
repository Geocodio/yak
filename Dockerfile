# syntax=docker/dockerfile:1
# Built on the cbox base image (https://github.com/cboxdk/php-baseimages): Debian 13 (trixie) with
# PHP 8.5 and every extension Yak needs, nginx, Node 22, Composer and cbox-init as the process
# manager. Pinned by digest to the 2026-12-17 build (PHP 8.5.14, the php.net security release of that
# day): a floating tag is served from the build host's image cache, so a rebuild alone would keep an
# older PHP. Move the digest to take a newer nightly build.
FROM ghcr.io/cboxdk/php-baseimages/php-fpm-nginx:8.5-trixie-v2@sha256:a2fc8abce976c7b08f82a1f7124e27ca68fadf9fc90ad9b2d1d2ea33e4312d90 AS base

# The build fails rather than ship an older PHP than the last security release, or a base image
# that dropped an extension Yak needs (sockets serves the credential socket, pcntl the queue workers).
ARG PHP_MINIMUM_VERSION="8.5.14"
RUN php -r 'exit(version_compare(PHP_VERSION, getenv("PHP_MINIMUM_VERSION"), ">=") ? 0 : 1);' \
    || { echo "PHP $(php -r 'echo PHP_VERSION;') is older than the required $PHP_MINIMUM_VERSION. Move the base image digest."; exit 1; }
RUN for extension in pdo_mysql pdo_sqlite mbstring xml gd exif zip bcmath pcntl sockets intl redis; do \
        php -r "exit(extension_loaded('$extension') ? 0 : 1);" || { echo "The base image has no $extension extension."; exit 1; }; \
    done

ENV DEBIAN_FRONTEND=noninteractive

# Incus client: the queue workers manage sandbox containers on the host through the host's Incus Unix
# socket, which is mounted at runtime; entrypoint.sh adds www-data to the matching `incus-admin` group.
RUN install -m 0755 -d /etc/apt/keyrings \
    && curl -fsSL https://pkgs.zabbly.com/key.asc -o /etc/apt/keyrings/zabbly.asc \
    && chmod a+r /etc/apt/keyrings/zabbly.asc \
    && echo "deb [signed-by=/etc/apt/keyrings/zabbly.asc] https://pkgs.zabbly.com/incus/stable $(. /etc/os-release && echo "$VERSION_CODENAME") main" > /etc/apt/sources.list.d/zabbly-incus.list \
    && apt-get update && apt-get install -y --no-install-recommends \
    sudo \
    zip \
    sqlite3 \
    chromium \
    ffmpeg \
    poppler-utils \
    python3-dkim \
    incus-client \
    && rm -rf /var/lib/apt/lists/*

ENV CHROME_PATH=/usr/bin/chromium
ENV PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true
ENV PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium

# The base image's npm 12 intermittently crashes `npm ci` with "Exit handler never called!", so npm is
# pinned to 11. Revisit on npm 12 bumps.
RUN npm install -g npm@11.21.3

# Claude Code CLI is installed in two places:
#  - Inside each Incus sandbox (where the agent actually runs), and
#  - Here, on the yak app container, so the /skills dashboard page can
#    install/uninstall/update plugins. Skills written to /home/yak/.claude
#    are mounted from the host and pushed into each sandbox at create time.
RUN npm install -g @anthropic-ai/claude-code

# 1Password's command line tool reads the one key that a person approved for a thread, from their vault.
ARG ONE_PASSWORD_VERSION=2.44.0
RUN set -eu; \
    architecture="$(dpkg --print-architecture)"; \
    case "$architecture" in \
        amd64) checksum=1a4ee124f17d306bb280916be7cb51b0ff897944f776f2110d2d19b05b54824c ;; \
        arm64) checksum=8f16080e2a947bdc41b50c1169eb02c1b8a2aacda5a326ffbc67cc3833182c4a ;; \
        *) echo "No 1Password tool for $architecture" >&2; exit 1 ;; \
    esac; \
    curl -fsSL "https://cache.agilebits.com/dist/1P/op2/pkg/v${ONE_PASSWORD_VERSION}/op_linux_${architecture}_v${ONE_PASSWORD_VERSION}.zip" -o /tmp/op.zip; \
    echo "$checksum  /tmp/op.zip" | sha256sum -c -; \
    python3 -m zipfile -e /tmp/op.zip /tmp/op; \
    install -m 0755 /tmp/op/op /usr/local/bin/op; \
    rm -r /tmp/op /tmp/op.zip; \
    op --version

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

# Read by the base image's entrypoint, which renders the nginx server block and the php-fpm pool from
# them before it starts cbox-init. The app lives in /app, not the base image's /var/www/html.
#
# PHP_FPM_LISTEN and PHP_FPM_SOCKET_PATH are pinned, not inherited, so a change of the base image's
# default cannot move the socket. The pool's limits are the pool's own (php_admin_value, set from the
# PHP_FPM_* names); docker/php.ini repeats them for the CLI. Setting PHP_FPM_MAX_CHILDREN switches the
# base image's memory-based pool sizing off. NGINX_FASTCGI_READ_TIMEOUT and
# PHP_FPM_REQUEST_TERMINATE_TIMEOUT end a stuck request at the same 90 s.
#
# CBOX_INIT_WATCH: the process definitions never change in a running container.
ENV WORKDIR=/app \
    NGINX_WEBROOT=/app/public \
    NGINX_CLIENT_MAX_BODY_SIZE=100M \
    NGINX_FASTCGI_READ_TIMEOUT=90s \
    PHP_FPM_LISTEN=unix \
    PHP_FPM_SOCKET_PATH=/run/php/php-fpm.sock \
    PHP_FPM_PM=dynamic \
    PHP_FPM_MAX_CHILDREN=16 \
    PHP_FPM_START_SERVERS=4 \
    PHP_FPM_MIN_SPARE=2 \
    PHP_FPM_MAX_SPARE=6 \
    PHP_FPM_REQUEST_TERMINATE_TIMEOUT=90s \
    PHP_FPM_MEMORY_LIMIT=512M \
    PHP_FPM_UPLOAD_MAX_FILESIZE=10M \
    PHP_FPM_POST_MAX_SIZE=100M \
    PHP_FPM_MAX_FILE_UPLOADS=20 \
    CBOX_INIT_WATCH=false

COPY docker/nginx-locations.conf /etc/nginx/server.d/yak.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zzz-yak.ini

# The base image disables every pcntl_* function in the FPM pool while leaving the extension loaded,
# which is the exact guard Laravel checks (Worker::supportsAsyncSignals) before calling them, so a sync
# dispatch from a web request would pass the guard and fatal. Disabling is one-way in php-fpm, so the
# line has to go rather than be overridden.
RUN sed -i '/^php_admin_value\[disable_functions\]/d' /usr/local/etc/php-fpm.d/zz-custom.conf

COPY docker/cbox-init /etc/cbox-init/yak
COPY --chmod=0755 docker/run-logged.sh /usr/local/bin/run-logged
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/entrypoint.sh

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

# The base image's HEALTHCHECK expects nginx and php-fpm in every container, which a worker container
# never runs. The deploy sets its own healthcheck.
HEALTHCHECK NONE

# cbox-init treats SIGTERM and the base image's SIGQUIT alike: every process gets its own stop signal
# and stop window (docker/cbox-init/*.yaml). Give `docker stop` a timeout that covers the longest.
STOPSIGNAL SIGTERM

ENTRYPOINT ["entrypoint.sh"]
CMD ["all"]
