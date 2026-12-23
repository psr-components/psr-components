FROM caddy:2.11.9@sha256:ba5419d52b77fc3e52d78418342ed27f009d9d36dbae790d12a5dfbbde1b4ab7 AS caddy

FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends nghttp2-server > /dev/null \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install apcu > /dev/null \
    && docker-php-ext-enable apcu

COPY --from=caddy /usr/bin/caddy /usr/local/bin/caddy
