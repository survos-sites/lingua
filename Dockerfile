# syntax=docker/dockerfile:1.7

# Pin the FrankenPHP 1.13 security release; rebuild with --pull for PHP image updates.
# PHP 8.6 (FrankenPHP 1.13.6) is blocked by the PECL redis release, which does not compile against 8.6 (2026-11-30:
# INI_INT/INI_STR were removed); install-php-extensions below fails on it.
ARG FRANKENPHP_VERSION=1.13.1
ARG PHP_VERSION=8.5

# ---- base: OS packages + PHP extensions FrankenPHP needs to run this app.
# Shared by both stages below and cached as one layer across deploys -- it only
# rebuilds when this file changes, not when application code changes.
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION} AS base

WORKDIR /app

# Derived by scanning composer.lock for every `ext-*` required by ANY package, not
# just lingua's own require block. Everything omitted is already compiled into the
# base image (ctype, dom, filter, iconv, json, libxml, mbstring, pcre, pdo, phar,
# simplexml, tokenizer, xml, xmlwriter, zlib).
#
# Worth noting:
#   pdo_pgsql - the production DSN is postgresql://...; NOTHING in composer.lock
#               declares it, because the driver is only needed at runtime. Miss it
#               and the image builds clean then fails to connect.
#   sqlite3 /
#   pdo_sqlite- lingua really does use both: bin/predeploy.sh --local swaps
#               DATABASE_URL to sqlite for local runs, and folio/translation
#               artifacts are SQLite.
#   redis     - a dependency declares ext-redis, so composer install fails on
#               platform requirements without it, independently of whether lingua
#               uses Redis at runtime.
#   sodium    - lingua's own require; Symfony's secrets vault uses it.
# openssh-client: App\Service\EngineScaling\SshEngineScaler (restricted forced-command key; see
# docs/libretranslate-autoscaling.md). Needed only when ENGINE_AUTOSCALE_ENABLED=1.
# libc++1, libc++abi1: the native EuroNano bridge (see the bergamot stage) links clang's C++ library.
RUN apt-get update && apt-get install -y --no-install-recommends openssh-client libc++1 libc++abi1 \
    && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions \
        ffi \
        intl \
        opcache \
        pdo_pgsql \
        pdo_sqlite \
        redis \
        sockets \
        sodium \
        sqlite3 \
        xsl \
        zip

COPY Caddyfile /etc/caddy/Caddyfile
COPY docker/php.ini $PHP_INI_DIR/conf.d/app.ini

# ---- bergamot: the native EuroNano engine (App\Translation\BergamotBridge), opt-in as `euronano-native`.
# Compiles the C bridge and fetches QVAC's runtime and the Base xx-en model, all checksum-pinned. Only /opt/bergamot
# ships; clang and the downloads stay here. See docker/bergamot/README.md.
FROM base AS bergamot

ARG TARGETARCH
ARG QVAC_NMT_VERSION=10.0.0
ARG QVAC_RUNTIME_SHA256_AMD64=496d26e21e213f05150039024d189a56f174692ae8bff7cef6a54331e7105cc6
ARG QVAC_RUNTIME_SHA256_ARM64=bcbca75b18fb6fcdad9c8fc68a9ef57cfe8e5dbc4aadee7d866544a5ec649e49
ARG EURONANO_REVISION=3a5e1e4e2f7001ff5cfd79785bef03cf19281b73
ARG EURONANO_MODEL_SHA256=50f86c092f4c55055eab7c9052e3c952d38ef601d906d375e6245c0ba129fc2b
ARG EURONANO_VOCAB_SHA256=772276ad54e95628b7ded9a835b6a9eaf08e76b8e754bc57b99bf1cd3d99c138

RUN apt-get update && apt-get install -y --no-install-recommends clang libc++-dev libc++abi-dev curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

COPY docker/bergamot /tmp/bergamot
RUN set -eu; \
    case "${TARGETARCH:-amd64}" in \
        amd64) platform=linux-x64; runtime_sha=$QVAC_RUNTIME_SHA256_AMD64 ;; \
        arm64) platform=linux-arm64; runtime_sha=$QVAC_RUNTIME_SHA256_ARM64 ;; \
        *) echo "no QVAC runtime for $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    home=/opt/bergamot; models=$home/models/euronano-native/base/xx-en; \
    mkdir -p $home/native $models; \
    clang++ -std=c++17 -O3 -stdlib=libc++ -shared -fPIC /tmp/bergamot/bergamot_bridge.cpp -ldl -o $home/native/libbergamot_bridge.so; \
    curl -fsSL "https://registry.npmjs.org/@qvac/translation-nmtcpp/-/translation-nmtcpp-${QVAC_NMT_VERSION}.tgz" \
        | tar -xz -C /tmp "package/prebuilds/$platform/qvac__translation-nmtcpp.bare"; \
    mv "/tmp/package/prebuilds/$platform/qvac__translation-nmtcpp.bare" $home/native/libeuronano-qvac-${QVAC_NMT_VERSION}.so; \
    hf="https://huggingface.co/qvac/TranslatePsy-EuroNano/resolve/$EURONANO_REVISION/xx-en/Base/intgemm"; \
    curl -fsSL "$hf/model.intgemm.alphas.bin" -o $models/model.intgemm.alphas.bin; \
    curl -fsSL "$hf/vocab.spm" -o $models/vocab.spm; \
    printf '%s  %s\n' "$runtime_sha" $home/native/libeuronano-qvac-${QVAC_NMT_VERSION}.so \
        "$EURONANO_MODEL_SHA256" $models/model.intgemm.alphas.bin \
        "$EURONANO_VOCAB_SHA256" $models/vocab.spm | sha256sum -c -; \
    cp /tmp/bergamot/LICENSE.qvac $home/; \
    rm -rf /tmp/package /tmp/bergamot

# ---- build: composer + asset-mapper. Needs the full toolchain but none of it
# ships in the final image. No Node/npm stage -- asset-mapper compiles
# importmap-managed assets directly, unlike Encore.
FROM base AS build

RUN install-php-extensions @composer

# Everything here runs as root (no USER switch). Composer detects that and silently
# disables all plugins in --no-interaction mode unless told otherwise -- including
# symfony/runtime's, which generates the bootstrap glue bin/console needs. Without
# this, bin/console fails with "Symfony Runtime is missing" right after
# dump-autoload even though composer install reported success.
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV APP_ENV=prod APP_DEBUG=0

COPY composer.json composer.lock symfony.lock ./
RUN --mount=type=cache,target=/root/.cache/composer \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .

# These move here from bin/predeploy.sh, which used to run them on every deploy.
# Order matters and two are silent when missing:
#
#   cache:clear BEFORE asset-map:compile -- survos/js-twig-bundle's
#   FosRoutingCacheWarmer generates var/js_twig_bundle/generated/fos_routes.js and
#   asset-map:compile fails without it already on disk.
#
#   assets:install is NOT optional. composer's auto-scripts normally run it, but
#   --no-scripts above skips them and public/bundles/ is gitignored, so it is absent
#   from the build context dokku pushes. Without it every bundle-provided asset 404s
#   while public/assets/ serves fine -- which is what makes it confusing.
#
#   memory_limit=-1 or the build OOMs.
# DataTables constructs its token manager during cache warmup. Give only this
# build step a secret; production receives its real APP_SECRET from Dokku.
RUN export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')" \
    && composer dump-autoload --classmap-authoritative --no-dev --no-interaction \
    && php -d memory_limit=-1 bin/console cache:clear --env=prod --no-debug \
    && php -d memory_limit=-1 bin/console assets:install public --env=prod \
    && php -d memory_limit=-1 bin/console importmap:install --env=prod \
    && php -d memory_limit=-1 bin/console asset-map:compile --env=prod

# ---- prod: base image + the built app. No composer, no .git, no build cache.
FROM base AS prod

ENV APP_ENV=prod APP_DEBUG=0

COPY --from=build --chown=www-data:www-data /app /app
COPY --from=bergamot /opt/bergamot /opt/bergamot
# A real environment variable outranks .env's local default (../ai-tools/var), which is right here: this is image layout.
ENV BERGAMOT_HOME=/opt/bergamot

EXPOSE 80

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
