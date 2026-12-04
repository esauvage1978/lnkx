#!/usr/bin/env bash
# Produit le zip de déploiement : uniquement les fichiers modifiés entre deux commits, chemins relatifs à la racine lnkx.fr.
# N'envoie JAMAIS .htaccess ni r.php. Aucun secret. Usage : ./deploy-build.sh [BASE] [HEAD] [SORTIE_DIR]
set -euo pipefail
BASE="${1:-7180853}"          # commit initial « État en ligne au 04/12/2026 »
HEAD="${2:-main}"
OUT="${3:-/workspace/lnkx-deploy}"
STAMP="${STAMP:-20261204}"
cd "$(dirname "$0")"
EXCLUDE='^(\.htaccess|r\.php|README\.md|\.gitignore|deploy-build\.sh)$'
mapfile -t FILES < <(git diff --name-only --diff-filter=AM "$BASE" "$HEAD" | grep -Ev "$EXCLUDE" || true)
[ "${#FILES[@]}" -gt 0 ] || { echo "Aucun fichier modifié"; exit 1; }
mkdir -p "$OUT" "$OUT/rollback-$STAMP"
rm -f "$OUT/deploy-$STAMP.zip"
STAGE="$(mktemp -d)"; trap 'rm -rf "$STAGE"' EXIT
for f in "${FILES[@]}"; do
  mkdir -p "$STAGE/$(dirname "$f")";  git show "$HEAD:$f" > "$STAGE/$f"
  # version d'origine (si le fichier existait) pour le retour arrière
  if git cat-file -e "$BASE:$f" 2>/dev/null; then mkdir -p "$OUT/rollback-$STAMP/$(dirname "$f")"; git show "$BASE:$f" > "$OUT/rollback-$STAMP/$f"; fi
done
printf '%s\n' "${FILES[@]}" > "$OUT/deploy-$STAMP.files.txt"
(cd "$STAGE" && python3 -m zipfile -c "$OUT/deploy-$STAMP.zip" *)
( cd "$OUT" && sha256sum "deploy-$STAMP.zip" > "deploy-$STAMP.zip.sha256" )
echo "OK : ${#FILES[@]} fichiers -> $OUT/deploy-$STAMP.zip"
