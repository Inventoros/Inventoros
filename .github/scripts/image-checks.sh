#!/usr/bin/env bash
# Checks run against a freshly built production image, before anything is
# pushed. docker.yml runs the same commands, in the same order, in the
# `image` job (pull requests, manual runs) and the `publish` job (version
# tags), so what a release is tested with cannot drift from what a pull
# request is tested with.
#
#   IMAGE_TAGS="<docker/metadata-action tags>" IMAGE=ghcr.io/inventoros/inventoros \
#     .github/scripts/image-checks.sh <command>
#
# Commands: record, start-slow, smoke, db-unreachable, installer,
# check-slow, verify-tags, logs. The first line of IMAGE_TAGS is the image
# under test. Every file a check writes goes to $RUNNER_TEMP, never into the
# checkout, which is the build context.
set -euo pipefail

command="${1:?usage: image-checks.sh record|start-slow|smoke|db-unreachable|installer|check-slow|verify-tags|logs}"

image_under_test() {
  : "${IMAGE_TAGS:?IMAGE_TAGS is required}"
  printf '%s\n' "$IMAGE_TAGS" | head -n1
}

case "$command" in
  # Right after the build: remember the ID of the image the checks run on.
  record)
    image="$(image_under_test)"
    docker image inspect --format '{{.Id}}' "$image" > "$RUNNER_TEMP/tested-image-id"
    echo "Image under test: $image = $(cat "$RUNNER_TEMP/tested-image-id")"
    ;;

  # After the checks: every tag still names the image that was checked (so
  # pushing the tags pushes exactly that image), and no check left a file
  # in the checkout.
  verify-tags)
    tested="$(cat "$RUNNER_TEMP/tested-image-id")"
    test -n "$tested"
    while IFS= read -r tag; do
      [ -n "$tag" ] || continue
      id="$(docker image inspect --format '{{.Id}}' "$tag")"
      if [ "$id" != "$tested" ]; then
        echo "::error::$tag is $id, not the tested image $tested."
        exit 1
      fi
      echo "$tag = $id"
    done <<< "$IMAGE_TAGS"
    stray="$(git status --porcelain --untracked-files=all)"
    if [ -n "$stray" ]; then
      echo "::error::The checks changed the checkout:"
      printf '%s\n' "$stray"
      exit 1
    fi
    ;;

  # Migrations run before /up answers. A start that takes longer than the
  # old 60 s start period plus five failed probes (210 s) must still end
  # healthy, not unhealthy. Started early so it runs alongside the next
  # checks; judged by check-slow after the installer.
  start-slow)
    set -x
    image="$(image_under_test)"
    # json prints the duration in nanoseconds; the plain template prints it
    # as text ("10m0s").
    start_period="$(docker inspect --format '{{json .Config.Healthcheck.StartPeriod}}' "$image")"
    test "$start_period" -ge 600000000000
    # Record its events from before it starts, so none can be missed;
    # check-slow stops the recorder and reads the file.
    nohup docker events --filter container=inventoros-slow --format '{{.Action}}' \
      > "$RUNNER_TEMP/slow-events.log" 2>&1 &
    echo $! > "$RUNNER_TEMP/slow-events.pid"
    sleep 1
    docker run -d --name inventoros-slow \
      -e APP_KEY="base64:$(openssl rand -base64 32)" \
      -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
      -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync \
      --entrypoint sh "$image" \
      -c 'sleep 240; exec inventoros-entrypoint frankenphp run --config /etc/caddy/Caddyfile'
    ;;

  smoke)
    set -x
    image="$(image_under_test)"
    docker run -d --name inventoros-smoke -p 8080:8080 \
      -v inventoros-smoke-plugins:/app/plugins \
      -v inventoros-smoke-plugin-assets:/app/public/plugin-assets \
      -e APP_KEY="base64:$(openssl rand -base64 32)" \
      -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: \
      -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync \
      "$image"
    for _ in $(seq 1 30); do
      if curl -fsS http://127.0.0.1:8080/up >/dev/null; then break; fi
      sleep 2
    done
    curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/up
    test "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/install)" = "200"
    docker exec inventoros-smoke whoami | grep -qx app

    docker exec inventoros-smoke sh -c 'test -s /app/plugins/hello-world/dist/plugin.js && test -s /app/plugins/hello-world/dist/plugin.css && test -s /app/plugins/tax-billing/dist/plugin.js && test -s /app/plugins/tax-billing/dist/plugin.css'

    # Browser fixtures contain known test credentials and never ship.
    docker exec inventoros-smoke sh -c 'test -z "$(find /app/database/seeders -type f \( -name "E2E*Seeder.php" -o -name "ScreenshotSeeder.php" -o -name "ReadmeDemoSeeder.php" -o -name "DemoDataSeeder.php" \) -print)" && test -z "$(find /app -maxdepth 1 -type f -name "playwright*.config.*" -print)" && test -s /app/database/seeders/DatabaseSeeder.php && test -s /app/database/seeders/RoleSeeder.php'

    # The unprivileged web process can install plugins, and a fresh
    # worker/container sees the same files after the web container is gone.
    docker exec inventoros-smoke sh -c 'printf plugin > /app/plugins/persistence-check.txt; printf asset > /app/public/plugin-assets/persistence-check.txt'
    docker stop inventoros-smoke
    docker rm inventoros-smoke
    docker run --rm --entrypoint sh \
      -v inventoros-smoke-plugins:/app/plugins \
      -v inventoros-smoke-plugin-assets:/app/public/plugin-assets \
      "$image" -c 'test "$(cat /app/plugins/persistence-check.txt)" = plugin && test "$(cat /app/public/plugin-assets/persistence-check.txt)" = asset && test "$(whoami)" = app'
    ;;

  # An unreachable database stops the container with a reason.
  db-unreachable)
    set -x
    image="$(image_under_test)"
    if timeout 60 docker run --rm -e APP_KEY="base64:$(openssl rand -base64 32)" \
        -e DB_CONNECTION=pgsql -e DB_HOST=10.255.255.1 -e DB_WAIT_SECONDS=3 \
        "$image" > "$RUNNER_TEMP/db-wait.log" 2>&1; then
      cat "$RUNNER_TEMP/db-wait.log"
      exit 1
    fi
    cat "$RUNNER_TEMP/db-wait.log"
    grep -q "not reachable after 3s" "$RUNNER_TEMP/db-wait.log"
    ;;

  installer)
    set -x
    : "${IMAGE:?IMAGE is required}"
    image="$(image_under_test)"
    version="$(tr -d '\r\n' < VERSION)"
    # The installer pins ghcr.io/inventoros/inventoros:$version; point that
    # tag at the image just built, and use this checkout's Compose files
    # rather than the release's.
    docker tag "$image" "${IMAGE}:${version}"
    sudo INVENTOROS_SOURCE_DIR="$PWD" INVENTOROS_SKIP_PULL=true bash scripts/install.sh --version "$version" --dir /tmp/inventoros --port 8090 --yes
    test "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8090/install)" = "200"
    sudo grep -q '^APP_KEY=base64:' /tmp/inventoros/.env
    test "$(sudo stat -c %a /tmp/inventoros/.env)" = "600"
    key="$(sudo grep '^APP_KEY=' /tmp/inventoros/.env)"
    # A re-run keeps the secrets and the running stack.
    sudo INVENTOROS_SOURCE_DIR="$PWD" INVENTOROS_SKIP_PULL=true bash scripts/install.sh --version "$version" --dir /tmp/inventoros --yes
    test "$(sudo grep '^APP_KEY=' /tmp/inventoros/.env)" = "$key"
    sudo grep -qx 'APP_PORT=8090' /tmp/inventoros/.env
    # Moving back to an older release is refused.
    if sudo INVENTOROS_SOURCE_DIR="$PWD" INVENTOROS_SKIP_PULL=true bash scripts/install.sh --version 1.0.0 --dir /tmp/inventoros --yes; then exit 1; fi
    ;;

  check-slow)
    # Wait until it is healthy, then judge from its health events: a
    # container that was unhealthy for a while turns healthy again at the
    # next passing probe, so its current state alone proves nothing.
    for _ in $(seq 1 90); do
      status="$(docker inspect --format '{{.State.Health.Status}}' inventoros-slow)"
      echo "health: $status"
      [ "$status" != healthy ] || break
      sleep 10
    done
    # Let the recorder write the last event, then stop it.
    sleep 2
    kill "$(cat "$RUNNER_TEMP/slow-events.pid")" || true
    events="$(grep '^health_status' "$RUNNER_TEMP/slow-events.log" || true)"
    printf 'health events:\n%s\n' "$events"
    if printf '%s\n' "$events" | grep -q 'unhealthy'; then
      docker logs --tail 50 inventoros-slow
      exit 1
    fi
    if ! printf '%s\n' "$events" | grep -qx 'health_status: healthy'; then
      docker logs --tail 50 inventoros-slow
      exit 1
    fi
    ;;

  # Diagnostics after a failure.
  logs)
    sudo cat /tmp/inventoros/install.log || true
    (cd /tmp/inventoros && sudo docker compose logs --no-color --tail 100) || true
    docker logs inventoros-smoke || true
    docker logs inventoros-slow || true
    ;;

  *)
    echo "Unknown command: $command" >&2
    exit 2
    ;;
esac
