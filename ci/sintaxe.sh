#!/usr/bin/env bash
# Verifica a sintaxe de todos os arquivos PHP do repositório com o PHP da imagem do GLPI.
set -uo pipefail
cd "${CI_PROJECT_DIR:-$(dirname "$0")/..}"
php -v | head -1
erros=0; total=0
while IFS= read -r -d '' f; do
  total=$((total + 1))
  if ! saida=$(php -l "$f" 2>&1); then
    erros=$((erros + 1)); echo "ERRO $f"; echo "$saida" | head -3
  fi
done < <(find . -name '*.php' -not -path './.git/*' -print0 | sort -z)
echo "$total arquivos PHP verificados, $erros com erro de sintaxe"
[ "$erros" -eq 0 ] || exit 1

# Sem SQL direto fora da instalação: o código usa $DB->request(), insert(), update() e delete() (via src/Db.php).
diretos=$(grep -rnE "(->|::)(doQuery|query|queryOrDie|doQueryOrDie|doMultipleQueries)\(" src front ajax hook.php setup.php --include=*.php | grep -v "^src/Install.php" || true)
if [ -n "$diretos" ]; then
  echo "SQL direto fora de src/Install.php:"; echo "$diretos"; exit 1
fi
echo "nenhum SQL direto fora da instalação"
