#!/usr/bin/env bash
# Sobe um GLPI limpo (imagem oficial) sobre um MariaDB descartável, instala e ativa o plugin
# e carrega todas as classes de src/. Falha se o plugin não ativar ou se alguma classe der erro
# fatal (ex.: propriedade herdada com tipo diferente do núcleo, método removido do GLPI).
# Roda como qualquer UID (OpenShift): nada é escrito em /var/www/glpi nem em /var/glpi.
set -euo pipefail

PLUGIN="${PLUGIN:-planco}"
ORIGEM="${CI_PROJECT_DIR:-$(cd "$(dirname "$0")/.." && pwd)}"
SAIDA="$ORIGEM/ci-saida"
GLPI=/var/www/glpi
BASE="${GLPI_CI_BASE:-/tmp/glpi-ci}"
DB_HOST="${GLPI_DB_HOST:-127.0.0.1}"
DB_NAME="${MARIADB_DATABASE:-glpi}"
DB_USER="${MARIADB_USER:-glpi}"
DB_PASS="${MARIADB_PASSWORD:-glpi-ci}"

export GLPI_CONFIG_DIR="$BASE/config" GLPI_VAR_DIR="$BASE/files" \
       GLPI_MARKETPLACE_DIR="$BASE/marketplace" GLPI_LOG_DIR="$BASE/logs"
mkdir -p "$SAIDA" "$GLPI_CONFIG_DIR" "$GLPI_MARKETPLACE_DIR" "$GLPI_LOG_DIR"
for d in _cache _cron _dumps _graphs _locales _lock _pictures _plugins _rss _sessions _tmp _uploads _inventories; do
  mkdir -p "$GLPI_VAR_DIR/$d"
done
# o console do GLPI recusa rodar como root sem esta opção (há runners que rodam o job como UID 0)
RAIZ_OK=(); [ "$(id -u)" -eq 0 ] && RAIZ_OK=(--allow-superuser)
console() { (cd "$GLPI" && php bin/console "$@" --no-interaction "${RAIZ_OK[@]}"); }
sql() { mariadb --skip-ssl -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" -N -B -e "$1"; }
falhar() { echo "FALHA: $*"; cp -r "$GLPI_LOG_DIR" "$SAIDA/logs-glpi" 2>/dev/null || true; exit 1; }

echo "== GLPI $(cd "$GLPI" && php bin/console --version "${RAIZ_OK[@]}" 2>/dev/null | tail -1) | $(php -v | head -1 | cut -d' ' -f1-2) | UID $(id -u)"

echo "== aguardando o banco em $DB_HOST"
for i in $(seq 1 60); do
  sql 'select 1' >/dev/null 2>&1 && break
  [ "$i" -eq 60 ] && falhar "banco não respondeu em 120 s"
  sleep 2
done

echo "== instalando o GLPI (banco vazio)"
console database:install --db-host="$DB_HOST" --db-name="$DB_NAME" --db-user="$DB_USER" \
  --db-password="$DB_PASS" --force --quiet || falhar "database:install"

echo "== copiando o plugin para o marketplace"
mkdir -p "$GLPI_MARKETPLACE_DIR/$PLUGIN"
(cd "$ORIGEM" && tar cf - --exclude=.git --exclude=ci-saida .) | tar xf - -C "$GLPI_MARKETPLACE_DIR/$PLUGIN"

echo "== plugin:install / plugin:activate"
console plugin:install "$PLUGIN" -u glpi 2>&1 | tee "$SAIDA/plugin-install.txt" || falhar "plugin:install"
console plugin:activate "$PLUGIN" 2>&1 | tee "$SAIDA/plugin-activate.txt" || falhar "plugin:activate"
estado=$(sql "select concat(state,' ',version) from glpi_plugins where directory='$PLUGIN'")
echo "estado no banco (1 = ativo): $estado"
[ "${estado%% *}" = "1" ] || falhar "plugin não ficou ativo (state=${estado%% *})"
echo "tabelas do plugin: $(sql "select count(*) from information_schema.tables where table_schema=database() and table_name like 'glpi\\_plugin\\_${PLUGIN}\\_%'")"

echo "== carregando as classes de src/"
NS=$(grep -rhoE '^namespace +GlpiPlugin\\[A-Za-z0-9_]+' "$ORIGEM/src" | head -1 | awk '{print $2}')
cat > "$BASE/carregar.php" <<'PHP'
<?php
require '/var/www/glpi/vendor/autoload.php';
$k = new Glpi\Kernel\Kernel('production');
$k->boot();
$c = $argv[1];
echo (class_exists($c) || interface_exists($c) || trait_exists($c) || enum_exists($c)) ? "OK $c\n" : "NAO-EXISTE $c\n";
PHP
ruins=0; total=0; : > "$SAIDA/classes.txt"
while IFS= read -r f; do
  rel="${f#"$ORIGEM"/src/}"; cls="${rel%.php}"; fq="$NS\\${cls//\//\\}"
  total=$((total + 1))
  out=$( (cd "$GLPI" && php "$BASE/carregar.php" "$fq") 2>&1 | grep -E '^OK |^NAO-EXISTE |Fatal|Parse error|Uncaught|Error:' | head -3 || true)
  echo "${out:-SEM-SAIDA $fq}" >> "$SAIDA/classes.txt"
  case "$out" in "OK "*) ;; *) ruins=$((ruins + 1)); echo "  PROBLEMA em $fq: ${out:-sem saída}" | cut -c1-400 ;; esac
done < <(find "$ORIGEM/src" -name '*.php' | sort)
echo "$total classes verificadas, $ruins com problema"
[ "$ruins" -eq 0 ] || falhar "classes que não carregam"

echo "== autoteste do plugin (sem rede)"
AUTOTESTE="plugins:$PLUGIN:selftest"
if console list 2>/dev/null | grep -q "$AUTOTESTE"; then
  console "$AUTOTESTE" 2>&1 | tee "$SAIDA/selftest.txt" | tail -40 || { grep FAIL "$SAIDA/selftest.txt"; falhar "$AUTOTESTE"; }
else
  echo "o plugin não tem o comando $AUTOTESTE; etapa pulada"
fi

echo "== erros de PHP/SQL registrados pelo GLPI durante o teste"
cp -r "$GLPI_LOG_DIR" "$SAIDA/logs-glpi" 2>/dev/null || true
# Avisos (WARNING/NOTICE/DEPRECATED) são listados, sem repetição, mas não reprovam o job;
# erros (ERROR/CRITICAL/…, fatais) e qualquer linha em sql-errors.log reprovam.
avisos=$(grep -hE '^\[[0-9-]+ [0-9:]+\] glpi\.(WARNING|NOTICE|INFO|DEBUG)' "$GLPI_LOG_DIR"/php-errors.log 2>/dev/null \
         | sed -E 's/^\[[^]]+\] //' | sort | uniq -c | sort -rn || true)
if [ -n "$avisos" ]; then
  echo "AVISOS (não reprovam; convém corrigir):"; echo "$avisos" | cut -c1-260 | head -30
  echo "$avisos" > "$SAIDA/avisos.txt"
fi
erros=$(grep -hE '^\[[0-9-]+ [0-9:]+\] glpi\.(ERROR|CRITICAL|ALERT|EMERGENCY)|Fatal error|Uncaught' "$GLPI_LOG_DIR"/php-errors.log 2>/dev/null || true)
errsql=$(grep -c . "$GLPI_LOG_DIR"/sql-errors.log 2>/dev/null || true)
if [ -n "$erros" ] || [ "${errsql:-0}" -gt 0 ]; then
  echo "$erros" | cut -c1-300 | head -30
  [ "${errsql:-0}" -gt 0 ] && cut -c1-300 "$GLPI_LOG_DIR"/sql-errors.log | head -30
  falhar "erros de PHP/SQL registrados pelo GLPI"
fi
echo "nenhum erro"

echo "== desinstalação sem restos"
console plugin:deactivate "$PLUGIN" >/dev/null 2>&1 || falhar "plugin:deactivate"
console plugin:uninstall "$PLUGIN" >/dev/null 2>&1 || falhar "plugin:uninstall"
sql "select 'tabelas', count(*) from information_schema.tables where table_schema=database() and table_name like 'glpi\\_plugin\\_${PLUGIN}\\_%'
 union all select 'direitos', count(*) from glpi_profilerights where name like 'plugin\\_${PLUGIN}%'
 union all select 'configuracao', count(*) from glpi_configs where context='plugin:${PLUGIN}'
 union all select 'notificacoes', count(*) from glpi_notifications where itemtype like '%${PLUGIN}%'
 union all select 'modelos', count(*) from glpi_notificationtemplates where itemtype like '%${PLUGIN}%'
 union all select 'tarefas', count(*) from glpi_crontasks where itemtype like '%${PLUGIN}%'
 union all select 'preferencias', count(*) from glpi_displaypreferences where itemtype like '%${PLUGIN}%'" | tee "$SAIDA/restos.txt"
awk '$2 != 0 {ruim=1} END {exit ruim}' "$SAIDA/restos.txt" || falhar "a desinstalação deixou restos"
echo "OK: plugin $PLUGIN instala, ativa e carrega no GLPI ${GLPI_VERSION:-}"
