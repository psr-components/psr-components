FROM caddy:2.11.9@sha256:ba5419d52b77fc3e52d78418342ed27f009d9d36dbae790d12a5dfbbde1b4ab7 AS caddy

FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends nghttp2-server > /dev/null \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install apcu > /dev/null \
    && docker-php-ext-enable apcu

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends libssl-dev > /dev/null \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install excimer > /dev/null

COPY . /usr/src/psr_http

RUN cd /usr/src/psr_http \
    && phpize > /dev/null \
    && ./configure > /dev/null \
    && make -j"$(nproc)" > /dev/null \
    && make install > /dev/null \
    && docker-php-ext-enable psr_http \
    && mkdir /usr/local/etc/php/php-path.d \
    && cp /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini /usr/local/etc/php/php-path.d/

COPY --from=caddy /usr/bin/caddy /usr/local/bin/caddy

RUN docker-php-ext-install sockets > /dev/null \
    && cd /usr/local/etc/php \
    && cp conf.d/docker-php-ext-sockets.ini php-path.d/ \
    && mkdir no-sockets.d php-path-no-sockets.d \
    && cp conf.d/*.ini no-sockets.d/ \
    && rm no-sockets.d/docker-php-ext-sockets.ini \
    && cp conf.d/docker-php-ext-apcu.ini php-path-no-sockets.d/
