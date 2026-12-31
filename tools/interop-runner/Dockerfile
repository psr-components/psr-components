FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618 AS build

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends unzip > /dev/null \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer/composer:2-bin@sha256:d3e0428ae2845c9a97ffc106720a3eacd8316729f976b760b29c226a84fce6af /composer /usr/bin/composer

WORKDIR /app

COPY packages/clock/src packages/clock/src
COPY packages/async/src packages/async/src
COPY packages/dns/src packages/dns/src
COPY packages/http-message/src packages/http-message/src
COPY packages/http-factory/src packages/http-factory/src
COPY packages/http-client/src packages/http-client/src
COPY tools/src/InteropRunner tools/src/InteropRunner
COPY tools/interop-runner/composer.json tools/interop-runner/composer.lock tools/interop-runner/
COPY tools/interop-runner/client.php tools/interop-runner/client.php

RUN composer install --working-dir=tools/interop-runner --no-dev --no-interaction --no-progress --classmap-authoritative

ARG EXTENSION=0

COPY extensions/http /usr/src/psr_http

RUN mkdir /extension \
    && if [ "$EXTENSION" = 1 ]; then \
        apt-get update -qq \
        && apt-get install -y -qq --no-install-recommends libssl-dev > /dev/null \
        && rm -rf /var/lib/apt/lists/* \
        && cd /usr/src/psr_http \
        && phpize > /dev/null \
        && ./configure --enable-psr-http-interop > /dev/null \
        && make -j"$(nproc)" > /dev/null \
        && make install INSTALL_ROOT=/extension > /dev/null; \
    fi

FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends ethtool hostname iproute2 net-tools > /dev/null \
    && rm -rf /var/lib/apt/lists/*

COPY --from=martenseemann/quic-network-simulator-endpoint@sha256:78d81987a522d543e0781f89c46954a6427588f891b52456f744391ac2b9909b /setup.sh /wait-for-it.sh /
COPY --from=build /app /app
COPY --from=build /extension/ /

ARG EXTENSION=0

RUN if [ "$EXTENSION" = 1 ]; then \
        docker-php-ext-enable psr_http \
        && php --ri psr_http | grep -qx 'interop build => yes'; \
    fi

COPY tools/interop-runner/run_endpoint.sh /run_endpoint.sh

ENTRYPOINT ["/run_endpoint.sh"]
