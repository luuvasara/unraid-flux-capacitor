#!/bin/bash
# run-shots.sh OUTDIR [BEFORE_COMMIT] - the finding of an Asustor AS6706T's on-board ASM1166 (tests/onboard/fixture.php,
# example data) in the result layout, rendered with Unraid's own stylesheets (kit/render harness, tests/.work/webgui from
# kit/render/fetch-webgui.sh) and shot on the shot machine (FC_SHOT_*): one php:8.2-cli container per tree (before =
# BEFORE_COMMIT, default 2dab432 = 2026.12.12a; after = this working tree), one Playwright container for the shots + axe.
# Dark theme, 1300 and 390 px wide, the finding's row opened. Optional env: FC_BIOS ("V1.21|12/01/2022": the unit's BIOS
# version and date), CAP_BEFORE / CAP_AFTER (the captions over the pair).
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd); OUT=${1:?outdir}; BEFORE=${2:-2dab432}; NAME=unraid-flux-capacitor
for v in FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM; do [ -n "${!v:-}" ] || { echo "set $v"; exit 2; }; done
H=$FC_SHOT_SSH; CTX=$FC_SHOT_DOCKER; RD=fc-onboardshots
mkdir -p "$HERE/tests/.work"; W=$(mktemp -d "$HERE/tests/.work/onboardshots.XXXX") || exit 2
[ -n "$W" ] && [ -d "$W" ] || exit 2
S=$HERE/tests/onboard
stage() {  # stage <dir> <plugin-src-dir>
  mkdir -p "$1/plugins" "$1/webGui/javascript"
  cp -a "$2" "$1/plugins/$NAME"
  cp "$S/OnboardShots.page" "$1/plugins/$NAME/"; cp "$S/fixture.php" "$1/plugins/$NAME/onboard-fixture.php"
  mkdir -p "$1/plugins/$NAME/tests/hosts"
  cp "$HERE/tests/hosts/example-a.facts.json" "$1/plugins/$NAME/tests/hosts/"
  cp -a "$HERE/tests/.work/webgui/webGui/styles" "$1/webGui/"; cp "$HERE/tests/.work/webgui/webGui/javascript/jquery.js" "$1/webGui/javascript/"
}
mkdir -p "$W/srcold"; git -C "$HERE" archive "$BEFORE" "src/usr/local/emhttp/plugins/$NAME" | tar -x -C "$W/srcold"
stage "$W/before" "$W/srcold/src/usr/local/emhttp/plugins/$NAME"
stage "$W/after" "$HERE/src/usr/local/emhttp/plugins/$NAME"
cp "$HERE/kit/render/router.php" "$S/shot.cjs" "$W/"
ssh -o BatchMode=yes "$H" "rm -rf ~/$RD && mkdir -p ~/$RD && chmod 700 ~/$RD && mkdir ~/$RD/out" || exit 3
tar -C "$W" -cf - before after router.php shot.cjs | ssh -o BatchMode=yes "$H" "tar -C ~/$RD -xf -" || exit 3
RH=$(ssh -o BatchMode=yes "$H" "cd ~/$RD && pwd")
ids=(); port=18740; declare -A URL
# the PHP servers stop on every exit, also when the second one fails to start (they hold fixed ports)
stopsrv() { local id; for id in "${ids[@]}"; do docker --context "$CTX" stop "$id" >/dev/null 2>&1 || echo "could not stop server $id" >&2; done; ids=(); }
trap stopsrv EXIT
for tree in before after; do port=$((port + 1))
  id=$(docker --context "$CTX" run -d --rm --network host --user 1000:1000 -e THEME=black -e "FC_BIOS=${FC_BIOS:-}" -e WEBROOT=/w/$tree -e PLUGIN=$NAME -e "TABS=On-board controller=OnboardShots" \
    -v "$RH:/w" php:8.2-cli php -d short_open_tag=1 -S 127.0.0.1:$port -t /w/$tree /w/router.php) || exit 4
  ids+=("$id"); URL[$tree]=http://127.0.0.1:$port
done
sleep 2
J='['; sep=''
for w in 1300 390; do for tree in before after; do
  J+="${sep}[\"$tree-$w\",\"${URL[$tree]}\",$w]"; sep=','
done; done
J+=']'
docker --context "$CTX" run --rm --network host --user 1000:1000 -e HOME=/tmp -e PWM=/nm/node_modules/playwright -e AXE=/nm/node_modules/axe-core/axe.min.js \
  -e OUT=/o -e "JOBS=$J" -e "CAP_BEFORE=${CAP_BEFORE:-}" -e "CAP_AFTER=${CAP_AFTER:-}" -v "$FC_SHOT_NM:/nm:ro" -v "$RH:/w:ro" -v "$RH/out:/o" mcr.microsoft.com/playwright:v1.65.2-noble node /w/shot.cjs
rc=$?
echo "shots rc=$rc"
mkdir -p "$OUT"; n=0; for id in "${ids[@]}"; do n=$((n + 1)); docker --context "$CTX" logs "$id" > "$OUT/php-server-$n.log" 2>&1; done
stopsrv
# the remote copy goes only once the shots are here: a failed fetch keeps it and fails the run
if ssh -o BatchMode=yes "$H" "tar -C ~/$RD/out -cf - ." | tar -C "$OUT" -xf - && [ "${PIPESTATUS[0]}" = 0 ]; then
  ssh -o BatchMode=yes "$H" "rm -rf ~/$RD"
else
  echo "FAIL: fetching the shots from $H:~/$RD/out (kept there)"; rc=5
fi
rm -rf "${W:?}"
ls "$OUT" | wc -l
exit $rc
