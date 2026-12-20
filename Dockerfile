# ============================================================================
# Mcaster1StackSmith — Celenite Stack Container
# DevSecOps Container & Infrastructure Management Platform
# Debian Trixie + PHP 8.4 + C++17 compiled core
#
# Build:  docker-compose build
# Run:    docker-compose up -d
# Access: https://localhost:9580
# ============================================================================

# ── Stage 1: Build C++ binary ───────────────────────────────────────────────
FROM --platform=linux/amd64 debian:trixie-slim AS builder

RUN apt-get update && apt-get install -y --no-install-recommends \
    g++ \
    make \
    libssl-dev \
    libyaml-cpp-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /build
COPY src/ src/
COPY Makefile .

RUN make && strip build/mcaster1-stacksmith && ls -lh build/mcaster1-stacksmith

# ── Stage 2: Runtime ────────────────────────────────────────────────────────
FROM --platform=linux/amd64 debian:trixie-slim

LABEL maintainer="Dave St. John <davestj@gmail.com>"
LABEL description="Mcaster1StackSmith — DevSecOps Container & Infrastructure Management (Celenite Stack)"
LABEL architecture="celenite-stack"
LABEL version="0.1.0-alpha"

RUN apt-get update && apt-get install -y --no-install-recommends \
    # C++ runtime
    libssl3t64 \
    libyaml-cpp0.8 \
    # PHP 8.4 FPM + extensions
    php8.4-fpm \
    php8.4-mysql \
    php8.4-curl \
    php8.4-mbstring \
    php8.4-xml \
    php8.4-gd \
    php8.4-intl \
    php8.4-bcmath \
    php8.4-zip \
    php8.4-opcache \
    php8.4-readline \
    # Docker CLI (to manage sibling containers)
    docker.io \
    # MariaDB client
    mariadb-client \
    # Utilities
    openssl \
    curl \
    ca-certificates \
    procps \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /run/php

# App user
RUN groupadd -g 1000 mcaster1 && useradd -u 1000 -g mcaster1 -m -s /bin/bash mcaster1 \
    && usermod -aG docker mcaster1

# Directory structure
RUN mkdir -p /app/{build,web,etc,sql,logs} /etc/ssl/mcaster1

# Copy binary
COPY --from=builder /build/build/mcaster1-stacksmith /app/build/mcaster1-stacksmith

# Copy app files
COPY web/ /app/web/
COPY sql/ /app/sql/
COPY docker/stacksmith.yaml /app/etc/Mcaster1StackSmith.yaml
COPY docker/stacksmith-fpm.conf /etc/php/8.4/fpm/pool.d/stacksmith.conf
COPY docker/entrypoint.sh /app/entrypoint.sh

# Dev TLS cert
RUN openssl req -x509 -nodes -days 3650 \
    -newkey rsa:2048 \
    -keyout /etc/ssl/mcaster1/mcaster1.key \
    -out /etc/ssl/mcaster1/mcaster1.com-fullchain.crt \
    -subj "/C=US/ST=Washington/L=Lynden/O=Mcaster1/CN=*.mcaster1.com" \
    && chmod 644 /etc/ssl/mcaster1/mcaster1.com-fullchain.crt \
    && chmod 600 /etc/ssl/mcaster1/mcaster1.key \
    && chown mcaster1:mcaster1 /etc/ssl/mcaster1/mcaster1.key

# PHP-FPM config
RUN rm -f /etc/php/8.4/fpm/pool.d/www.conf \
    && sed -i 's|error_log = .*|error_log = /app/logs/php-fpm.log|' /etc/php/8.4/fpm/php-fpm.conf

# Permissions
RUN chown -R mcaster1:mcaster1 /app /run/php \
    && chmod +x /app/entrypoint.sh /app/build/mcaster1-stacksmith

EXPOSE 9580 9581

HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
    CMD curl -fsk https://127.0.0.1:9580/ || exit 1

ENTRYPOINT ["/app/entrypoint.sh"]
