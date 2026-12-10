#!/usr/bin/env bash
# Deploy a branch, tag or commit of this repo to familie.nemo.info.
#
#   deploy/deploy.sh            # deploys origin/master
#   deploy/deploy.sh v8.2.2     # deploys a tag
#   HOST=other deploy/deploy.sh # another SSH host (default: netcup2026)
#
# Only pushed commits can be deployed: the server builds from GitHub.
set -euo pipefail

REF="${1:-master}"
HOST="${HOST:-netcup2026}"

ssh "$HOST" bash -s -- "$REF" <<'REMOTE'
set -euo pipefail
REF="$1"
cd /opt/familycloud/src
git fetch --quiet --tags origin
if git rev-parse --verify --quiet "origin/$REF^{commit}" >/dev/null; then
  git checkout --quiet --force --detach "origin/$REF"
else
  git checkout --quiet --force --detach "$REF"
fi
echo "Deploying $(git log -1 --format='%h %s')"

compose() {
  docker compose -f deploy/compose.yaml --env-file /opt/familycloud/.env "$@"
}
compose build app
compose up -d --remove-orphans
compose logs --tail 20 app

# Every build leaves the previous image and its build layers behind; on a
# 78 GB disk that adds up fast. Drop the untagged old images and keep the
# build cache under 3 GB, enough for the next build to stay quick.
docker image prune -f >/dev/null
docker builder prune -f --max-used-space 3GB >/dev/null
df -h / | awk 'NR==2 {print "Disk: " $3 " used, " $4 " free"}'
REMOTE
