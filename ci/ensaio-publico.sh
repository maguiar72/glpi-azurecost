#!/usr/bin/env bash
# Runs the plugin tests (ci/sintaxe.sh and ci/testar-no-glpi.sh) against an official GLPI image and a
# disposable MariaDB, both in Docker. Used by the GitHub workflow and runnable on any machine with Docker.
# Usage: ci/ensaio-publico.sh [glpi_version]    (default: 12.0.2)
set -uo pipefail
VER="${1:-12.0.2}"; PLUGIN="${PLUGIN:-azurecost}"
RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
ID="azc-test-$$"; NET="$ID"; DB="$ID-db"; W="$(mktemp -d)"
# the test containers run as root, so the temporary folder is handed back to the caller before it is removed
limpar() {
  docker rm -f "$DB" >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1
  docker run --rm -v "$W:/w" alpine:3 chown -R "$(id -u):$(id -g)" /w >/dev/null 2>&1
  rm -rf "$W"
}
trap limpar EXIT

mkdir "$W/src" && (cd "$RAIZ" && tar cf - --exclude=.git --exclude=vendor --exclude=ci-saida .) | tar xf - -C "$W/src"
chmod -R a+rwX "$W"
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" --network-alias db -e MARIADB_DATABASE=glpi -e MARIADB_USER=glpi \
  -e MARIADB_PASSWORD=glpi-ci -e MARIADB_RANDOM_ROOT_PASSWORD=yes mariadb:11.4 >/dev/null

rodar() {
  docker run --rm --network "$NET" --user 0:0 --entrypoint "" -e CI_PROJECT_DIR=/plugin -e GLPI_DB_HOST=db \
    -e PLUGIN="$PLUGIN" -v "$W/src:/plugin" -w /plugin "glpi/glpi:$VER" bash "$1"
}
echo "######## GLPI $VER: syntax"; rodar ci/sintaxe.sh || exit 1
echo "######## GLPI $VER: install, load, self-test, uninstall"; rodar ci/testar-no-glpi.sh || exit 1
echo "OK: GLPI $VER"
