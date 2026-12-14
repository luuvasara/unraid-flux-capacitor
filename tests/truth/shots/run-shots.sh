#!/bin/bash
# run-shots.sh OUTDIR [BEFORE_COMMIT] - the truth-audit views (result layout, background history) rendered with Unraid's own
# stylesheets (kit/render harness, tests/.work/webgui from kit/render/fetch-webgui.sh) and shot on the shot machine (FC_SHOT_*):
# one php:8.2-cli container per tree (before = BEFORE_COMMIT, default 0ac553f = 2026.12.11c; after = this working tree), one
# Playwright container for the shots + axe. Dark theme, 1300 and 390 px wide. Example data only (fixture.php).
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../../.." && pwd); OUT=${1:?outdir}; BEFORE=${2:-0ac553f}; NAME=unraid-flux-capacitor
for v in FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM; do [ -n "${!v:-}" ] || { echo "set $v"; exit 2; }; done
H=$FC_SHOT_SSH; CTX=$FC_SHOT_DOCKER; RD=fc-truthshots
mkdir -p "$HERE/tests/.work"; W=$(mktemp -d "$HERE/tests/.work/truthshots.XXXX") || exit 2
[ -n "$W" ] && [ -d "$W" ] || exit 2
S=$HERE/tests/truth/shots
stage() {  # stage <dir> <plugin-src-dir>
  mkdir -p "$1/plugins" "$1/webGui/javascript"
  cp -a "$2" "$1/plugins/$NAME"
  cp "$S/TruthShots.page" "$1/plugins/$NAME/"; cp "$S/fixture.php" "$1/plugins/$NAME/truth-fixture.php"
  mkdir -p "$1/plugins/$NAME/tests/hosts" "$1/plugins/$NAME/tests/truth"
  cp "$HERE/tests/hosts/example-a.facts.json" "$1/plugins/$NAME/tests/hosts/"; cp "$HERE/tests/truth/slots-bus-only.json" "$1/plugins/$NAME/tests/truth/"
  cp -a "$HERE/tests/.work/webgui/webGui/styles" "$1/webGui/"; cp "$HERE/tests/.work/webgui/webGui/javascript/jquery.js" "$1/webGui/javascript/"
}
mkdir -p "$W/srcold"; git -C "$HERE" archive "$BEFORE" "src/usr/local/emhttp/plugins/$NAME" | tar -x -C "$W/srcold"
stage "$W/before" "$W/srcold/src/usr/local/emhttp/plugins/$NAME"
stage "$W/after" "$HERE/src/usr/local/emhttp/plugins/$NAME"
cp "$HERE/kit/render/router.php" "$S/shot.cjs" "$W/"
ssh -o BatchMode=yes "$H" "rm -rf ~/$RD && mkdir -p ~/$RD && chmod 700 ~/$RD && mkdir ~/$RD/out" || exit 3
tar -C "$W" -cf - before after router.php shot.cjs | ssh -o BatchMode=yes "$H" "tar -C ~/$RD -xf -" || exit 3
RH=$(ssh -o BatchMode=yes "$H" "cd ~/$RD && pwd")
ids=(); port=18720; declare -A URL
for tree in before after; do port=$((port + 1))
  id=$(docker --context "$CTX" run -d --rm --network host --user 1000:1000 -e THEME=black -e WEBROOT=/w/$tree -e PLUGIN=$NAME -e "TABS=Truth audit=TruthShots" \
    -v "$RH:/w" php:8.2-cli php -d short_open_tag=1 -S 127.0.0.1:$port -t /w/$tree /w/router.php) || exit 4
  ids+=("$id"); URL[$tree]=http://127.0.0.1:$port
done
sleep 2
J='['; sep=''
for w in 1300 390; do for tree in before after; do for v in stack history; do
  J+="$sep[\"$tree-$v-$w\",\"${URL[$tree]}\",\"$v\",$w]"; sep=','
done; done; done
J+=']'
docker --context "$CTX" run --rm --network host --user 1000:1000 -e HOME=/tmp -e PWM=/nm/node_modules/playwright -e AXE=/nm/node_modules/axe-core/axe.min.js \
  -e OUT=/o -e "JOBS=$J" -v "$FC_SHOT_NM:/nm:ro" -v "$RH:/w:ro" -v "$RH/out:/o" mcr.microsoft.com/playwright:v1.65.2-noble node /w/shot.cjs
rc=$?
echo "shots rc=$rc"
mkdir -p "$OUT"; n=0; for id in "${ids[@]}"; do n=$((n + 1)); docker --context "$CTX" logs "$id" > "$OUT/php-server-$n.log" 2>&1; docker --context "$CTX" stop "$id" >/dev/null; done
mkdir -p "$OUT"; ssh -o BatchMode=yes "$H" "tar -C ~/$RD/out -cf - ." | tar -C "$OUT" -xf -
ssh -o BatchMode=yes "$H" "rm -rf ~/$RD"; rm -rf "$W"
ls "$OUT" | wc -l
exit $rc
