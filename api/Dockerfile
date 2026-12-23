# Development image (docker-compose.yml: the source and vendor/ are mounted). The production
# image is Dockerfile.prod; both run the API with Octane on FrankenPHP (docker/entrypoint.sh:
# octane:start --server=frankenphp), so both start from the FrankenPHP base image, which carries
# the frankenphp binary Octane needs.

# The FrankenPHP base of the runtime stage, from the reqs mirror (REQS_IMAGES of lib/mirror.sh in
# BRF-Tech/runr-runtimes); Dockerfile.prod has the same. It is an exact upstream tag,
# <FrankenPHP version>-php<PHP version>-alpine on PHP_MIN_VERSION or later, or the floating
# 1-php8.3-alpine while upstream has none on it; the guard of the runtime stage refuses an older
# PHP either way.
ARG FRANKENPHP_TAG=1.14.2-php8.3-alpine

# ─── Stage 1: Composer dependencies ──────────────────────────────────────────
FROM ghcr.io/brf-tech/runr/reqs/composer:2.7 AS vendor

WORKDIR /app
COPY composer.json composer.lock ./
# Copy the modules' composer.json files FIRST so the merge plugin can find them
COPY Modules/Tenancy/composer.json Modules/Tenancy/composer.json
COPY Modules/AuthProvider/composer.json Modules/AuthProvider/composer.json
COPY Modules/Ticket/composer.json Modules/Ticket/composer.json
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-req=ext-pcntl

# ─── Stage 2: Runtime image ───────────────────────────────────────────────────
FROM ghcr.io/brf-tech/runr/reqs/frankenphp:${FRANKENPHP_TAG} AS base

LABEL org.opencontainers.image.title="RunR API (development)" \
      org.opencontainers.image.description="RunR API (development)" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.vendor="BRF Teknoloji" \
      org.opencontainers.image.source="https://github.com/BRF-Tech/runr"

# The oldest PHP the image may ship: the PHP 8.3 security release of 2026-12-17, whose 15
# advisories include CVE-2026-151070 (SQL injection through mysqlnd's gb18030 escaping),
# CVE-2026-128988 (command injection through shell escaping with legacy charsets), CVE-2026-150691
# (OPcache JIT memory corruption) and CVE-2026-150185 (shell escaping that hangs requests on ZTS
# builds, which FrankenPHP's are) (https://www.php.net/archive/2026.php#2026-12-17-1), after
# 8.3.37 (CVE-2026-129289, CVE-2026-115560, CVE-2026-126714, CVE-2026-129496) and 8.3.36
# (CVE-2026-109618, CVE-2026-109619); Dockerfile.prod has the same. The build fails when the base
# image's PHP is older, or is on another branch than PHP_MIN_VERSION (a base on a new PHP branch
# sets that branch's fixed release here).
ARG PHP_MIN_VERSION=8.3.38
RUN php -r '$min = $argv[1] ?? ""; \
        $branch = implode(".", array_slice(explode(".", $min), 0, 2)) . "."; \
        exit(str_starts_with(PHP_VERSION, $branch) && version_compare(PHP_VERSION, $min, ">=") ? 0 : 1);' \
        "$PHP_MIN_VERSION" \
    || { echo "PHP $(php -r 'echo PHP_VERSION;') of the base image is not PHP_MIN_VERSION=${PHP_MIN_VERSION} or a later release of its branch" >&2; exit 1; }

# PHP extensions. phpredis by version: without one, PECL downloads the newest release while the
# installer answers the build's questions for the one PECL's stable.txt names. The two differed when
# 6.4.0 came out (2026-12-22, a new question about phpser), and no image could be built.
ARG PHPREDIS_VERSION=6.3.0
RUN install-php-extensions \
    pdo \
    pdo_mysql \
    pdo_pgsql \
    pdo_sqlite \
    bcmath \
    pcntl \
    opcache \
    "redis-${PHPREDIS_VERSION}"

# System packages + helm
# git-daemon: git-http-backend of the project git remotes (/git/<org>/<project>.git)
# openssh-client: Git runtime sources with an SSH deploy key (docs/runtimes.md#private-sources)
# zstd: organization export packages (docs/org-export.md)
# helm is pinned and checked against its published SHA-256 (amd64 / arm64), so every build of a
# release tag gets the same binary
ARG HELM_VERSION=v4.3.3
RUN apk add --no-cache git git-daemon openssh-client sqlite curl libpq zstd \
    && KUBE_ARCH="$(uname -m | sed 's/x86_64/amd64/;s/aarch64/arm64/')" \
    && case "$KUBE_ARCH" in \
         amd64) HELM_SHA=6cdf79e68da335e67f615c89c9ff090ff4733dbfef5ee8fd5f93ffbdd7460656 ;; \
         arm64) HELM_SHA=4df87b2eb63600185b960efb3eb16524e4cc50a0165555943639fae4ca462637 ;; \
         *) echo "unsupported architecture $KUBE_ARCH" >&2; exit 1 ;; \
       esac \
    && curl -fsSL --retry 5 --retry-all-errors -o /tmp/helm.tar.gz "https://get.helm.sh/helm-${HELM_VERSION}-linux-${KUBE_ARCH}.tar.gz" \
    && echo "${HELM_SHA}  /tmp/helm.tar.gz" | sha256sum -c - \
    && tar xzf /tmp/helm.tar.gz -C /tmp \
    && mv "/tmp/linux-${KUBE_ARCH}/helm" /usr/local/bin/helm \
    && rm -rf /tmp/linux-* /tmp/helm.tar.gz

# kubectl, for `kubectl exec`: sandbox commands the native client cannot run and the console's
# terminal. kubectl is supported within one minor of its API server and RunR accepts clusters from
# Kubernetes 1.30 on, so the image carries one for every second minor (1.31, 1.33, 1.35 and 1.37:
# each covers the minor below and the one above it) at /usr/local/lib/runr/kubectl/<minor>/kubectl,
# and the API runs the one of each region's minor (App\Services\Sandboxes\Exec\KubectlBinary);
# kubectl on PATH is the newest. Each is its minor's newest patch, checked against its published
# SHA-256 (amd64 / arm64); the dependency bot moves each within its minor and reports a newer
# Kubernetes minor (ci/deps/packages.sh)
ARG KUBECTL_1_31_VERSION=v1.31.14
ARG KUBECTL_1_33_VERSION=v1.33.13
ARG KUBECTL_1_35_VERSION=v1.35.12
ARG KUBECTL_1_37_VERSION=v1.37.4
RUN KUBE_ARCH="$(uname -m | sed 's/x86_64/amd64/;s/aarch64/arm64/')" \
    && case "$KUBE_ARCH" in \
         amd64) set -- \
                  1.31 "$KUBECTL_1_31_VERSION" 8791ec7c8966b61420d55103a5fb948de9f0ca3d7306d789734975ad9704bdb0 \
                  1.33 "$KUBECTL_1_33_VERSION" 316d712726d857c20744c57cb36aa47cfc79bc0af7e82cebf3780244b654c073 \
                  1.35 "$KUBECTL_1_35_VERSION" 8f92535a14b567adbda5b48f8192105ad42f53027d9b5f9edb869451809917e6 \
                  1.37 "$KUBECTL_1_37_VERSION" dbb78632a3ce9f64c5dbe98bf4200d3063ef67f806745cdf95caf0e1497f4ca8 ;; \
         arm64) set -- \
                  1.31 "$KUBECTL_1_31_VERSION" 3abb0c2d7121e1833831f56fd857a93de386e76d14b64baf86220d0afe495209 \
                  1.33 "$KUBECTL_1_33_VERSION" 9fe8aadd5aab9421978c7ac95de6fad304a3c4c0ce9dbf4127579779e0699080 \
                  1.35 "$KUBECTL_1_35_VERSION" 5b00a68918f73c03b370264504ba5d378b39493d3267130b69f29cab0e019569 \
                  1.37 "$KUBECTL_1_37_VERSION" 266da77a984d697e61062c7e37ddfee81b95804913ea7e564a9188a04784d871 ;; \
         *) echo "unsupported architecture $KUBE_ARCH" >&2; exit 1 ;; \
       esac \
    && while [ "$#" -ge 3 ]; do \
         case "$2" in "v$1".*) ;; *) echo "kubectl $2 is no $1 release" >&2; exit 1 ;; esac; \
         mkdir -p "/usr/local/lib/runr/kubectl/$1" \
         && curl -fsSL --retry 5 --retry-all-errors -o "/usr/local/lib/runr/kubectl/$1/kubectl" "https://dl.k8s.io/release/$2/bin/linux/${KUBE_ARCH}/kubectl" \
         && echo "$3  /usr/local/lib/runr/kubectl/$1/kubectl" | sha256sum -c - \
         && chmod 0755 "/usr/local/lib/runr/kubectl/$1/kubectl" \
         || exit 1; \
         newest="$1"; shift 3; \
       done \
    && ln -s "/usr/local/lib/runr/kubectl/${newest}/kubectl" /usr/local/bin/kubectl

# Composer binary (required for dump-autoload in the entrypoint)
COPY --from=vendor /usr/bin/composer /usr/local/bin/composer

# PHP config
COPY docker/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php.ini     /usr/local/etc/php/conf.d/app.ini

# Entrypoint
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# runr-kubectl: the bundled kubectl of the server's Kubernetes minor, for the chart's Jobs (the
# bootstrap Job's Secret) and other kubectl calls of this image against a cluster
COPY docker/runr-kubectl /usr/local/bin/runr-kubectl
RUN chmod 0755 /usr/local/bin/runr-kubectl

# Version (git SHA at build time, overridden by CI/CD with tag)
ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION}

# Application (vendor/ comes from the api_vendor volume that docker-compose.yml's vendor-init
# fills from the vendor stage)
WORKDIR /var/www/html
COPY . .

# Clear stale caches coming from the host (they may be incompatible with the --no-dev vendor)
RUN rm -f bootstrap/cache/packages.php bootstrap/cache/services.php

# Git identity (FaaS commit operations)
RUN git config --global user.email "runr@runr.sh" \
    && git config --global user.name "RunR"

# Writable directories
RUN mkdir -p storage/framework/{sessions,views,cache} storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

EXPOSE 80

ENTRYPOINT ["/entrypoint.sh"]
