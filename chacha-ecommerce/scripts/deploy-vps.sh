#!/usr/bin/env bash
set -Eeuo pipefail
REPO_DIR=/opt/chacha/repo
ENV_FILE=/etc/chacha/chacha.env
if [[ ! -d "$REPO_DIR/.git" ]]; then echo "CHACHA repository is not cloned at $REPO_DIR" >&2; exit 1; fi
if [[ ! -f "$ENV_FILE" ]]; then echo "Missing $ENV_FILE; run scripts/vps-bootstrap-ubuntu24.sh first." >&2; exit 1; fi
git -C "$REPO_DIR" fetch --prune origin main
git -C "$REPO_DIR" reset --hard origin/main
cd "$REPO_DIR/chacha-ecommerce"
docker compose --env-file "$ENV_FILE" config -q
docker compose --env-file "$ENV_FILE" up -d --build --remove-orphans
for attempt in $(seq 1 36); do
  if curl --fail --silent http://127.0.0.1:3000/api/health >/tmp/chacha-health.json; then
    cat /tmp/chacha-health.json
    exit 0
  fi
  sleep 5
done
echo "CHACHA health endpoint did not become ready. Recent app logs:" >&2
docker logs --tail 100 chacha-app >&2 || true
exit 1
