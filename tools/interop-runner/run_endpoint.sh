#!/bin/bash

/setup.sh

if [ "$ROLE" != "client" ]; then
    exit 127
fi

/wait-for-it.sh sim:57832 -s -t 30 || exit 1

php /app/tools/interop-runner/client.php 2>&1 | tee /logs/client.log
exit "${PIPESTATUS[0]}"
