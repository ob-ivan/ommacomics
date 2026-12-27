#!/bin/sh -eu

export PATH="${PATH:-/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin}"
# composer requires HOME to be available in environment.
export HOME="/home/$(whoami)"
PATH="$HOME/bin:$PATH"
PHP="/usr/bin/php"

DIR="$(cd "$(dirname "$0")" && pwd)"
REQUEST_PATH="$DIR/var/deploy.request"
LOCK_PATH="$DIR/var/deploy.lock"

# If no request has been made, take no action. This is not an error.
[ -f "$REQUEST_PATH" ] || exit 0

(
    flock -x -n 9 || exit 0
    [ -f "$REQUEST_PATH" ] || exit 0
    rm -f "$REQUEST_PATH"
    cd "$DIR"

    echo "Deployment started at [$(date)]"

    # If a command fails, fix the problem and create var/deploy.request to retry.
    # Commands to run
    echo "Deployment runs git-pull at [$(date)]"
    git pull
    echo "Deployment runs 'composer install' at [$(date)]"
    composer --working-dir="$PWD" install
    echo "Deployment runs Doctrine migrations at [$(date)]"
    "$PHP" "$DIR/bin/console" doctrine:migrations:migrate --no-interaction --env=prod
    echo "Deployment runs 'npm ci' at [$(date)]"
    npm ci
    echo "Deployment runs 'npm run build' at [$(date)]"
    npm run build

    echo "Deployment finished at [$(date)]"
) 9>"$LOCK_PATH"
