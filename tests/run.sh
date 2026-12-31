#!/usr/bin/env bash
# tests/run.sh <container>: puts the extension into a local Paymenter in a container and runs the tests there. Never on a shop with customers.
set -e; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1; c=${1:?container}
docker cp Datalix "$c:/app/extensions/Servers/" >/dev/null; docker cp tests/run.php "$c:/tmp/datalix-tests.php" >/dev/null; docker exec "$c" php /tmp/datalix-tests.php
