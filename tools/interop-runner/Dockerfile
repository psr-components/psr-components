FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618 AS build

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends unzip > /dev/null \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer/composer:2-bin@sha256:d3e0428ae2845c9a97ffc106720a3eacd8316729f976b760b29c226a84fce6af /composer /usr/bin/composer

WORKDIR /app

COPY packages packages
COPY tools/src/InteropRunner tools/src/InteropRunner
COPY tools/interop-runner/client.php tools/interop-runner/client.php

COPY <<'JSON' composer.json
{
    "require": {
        "psr-components/http-client": "*"
    },
    "repositories": [
        {
            "type": "path",
            "url": "packages/*",
            "options": {
                "symlink": false
            }
        }
    ],
    "minimum-stability": "dev",
    "prefer-stable": true,
    "autoload": {
        "psr-4": {
            "PsrComponents\\Tools\\": "tools/src/"
        }
    }
}
JSON

RUN version="$(php -r 'echo json_decode(file_get_contents("packages/http-client/composer.json"), true)["extra"]["branch-alias"]["dev-main"];')" \
    && for manifest in packages/*/composer.json; do composer config --file="$manifest" version "$version"; done \
    && composer install --no-dev --no-interaction --no-progress --classmap-authoritative \
    && rm -rf packages composer.json composer.lock

FROM php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618

RUN apt-get update -qq \
    && apt-get install -y -qq --no-install-recommends ethtool hostname iproute2 net-tools > /dev/null \
    && rm -rf /var/lib/apt/lists/*

COPY --from=martenseemann/quic-network-simulator-endpoint@sha256:78d81987a522d543e0781f89c46954a6427588f891b52456f744391ac2b9909b /setup.sh /wait-for-it.sh /
COPY --from=build /app /app
COPY tools/interop-runner/run_endpoint.sh /run_endpoint.sh

ENTRYPOINT ["/run_endpoint.sh"]
