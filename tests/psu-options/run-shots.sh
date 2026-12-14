#!/bin/bash
# run-shots.sh OUTDIR [BEFORE_COMMIT] - the power supply form rendered with Unraid's own stylesheets (kit/render harness, tests/.work/webgui)
# and shot on the shot machine (FC_SHOT_*), not the workstation: one php:8.2-cli container per tree (before = BEFORE_COMMIT, default b02796c =
# 2026.12.11a; after = this working tree), one Playwright container for the shots + axe. Dark theme, 1300 and 390 px wide.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd); OUT=${1:?outdir}; BEFORE=${2:-b02796c}; NAME=unraid-flux-capacitor
for v in FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM; do [ -n "${!v:-}" ] || { echo "set $v"; exit 2; }; done
H=$FC_SHOT_SSH; CTX=$FC_SHOT_DOCKER; RD=fc-psuopt
W=$(mktemp -d "$HERE/tests/.work/psuopt.XXXX")
stage() {  # stage <dir> <plugin-src-dir>
  mkdir -p "$1/plugins" "$1/webGui/javascript"
  cp -a "$2" "$1/plugins/$NAME"
  cp "$HERE/tests/psu-options/PsuOptions.page" "$HERE/tests/psu-options/DiskParity.page" "$1/plugins/$NAME/"; cp "$HERE/tests/dt-options/fixture.php" "$1/plugins/$NAME/dt-fixture.php"
  printf 'PSU_MODEL=""\nPSU_CURVE=""\n' >"$1/plugins/$NAME/cfg-none.cfg"
  printf 'PSU_MODEL="Acme 9000 750 W"\nPSU_CURVE=""\n' >"$1/plugins/$NAME/cfg-unknown.cfg"
  printf 'PSU_MODEL=""\nPSU_CURVE="20:0.62, 40:0.80, 80:0.88"\n' >"$1/plugins/$NAME/cfg-table.cfg"
  printf 'PSU_MODEL="Fractal Design Ion+ 2 Platinum 860 W (FD-P-IA2P-860-EU)"\nPSU_CURVE=""\n' >"$1/plugins/$NAME/cfg-model.cfg"
  printf 'PSU_MODEL="Class Gold 230 V"\nPSU_CURVE=""\n' >"$1/plugins/$NAME/cfg-class.cfg"
  printf 'PSU_MODEL="corsair rm750x 115v"\nPSU_CURVE=""\n' >"$1/plugins/$NAME/cfg-typed.cfg"
  cp -a "$HERE/tests/.work/webgui/webGui/styles" "$1/webGui/"; cp "$HERE/tests/.work/webgui/webGui/javascript/jquery.js" "$1/webGui/javascript/"
}
mkdir -p "$W/srcold"; git -C "$HERE" archive "$BEFORE" "src/usr/local/emhttp/plugins/$NAME" | tar -x -C "$W/srcold"
stage "$W/before" "$W/srcold/src/usr/local/emhttp/plugins/$NAME"
stage "$W/after" "$HERE/src/usr/local/emhttp/plugins/$NAME"
cp "$HERE/kit/render/router.php" "$HERE/tests/psu-options/shot.cjs" "$W/"
ssh -o BatchMode=yes "$H" "rm -rf ~/$RD && mkdir -p ~/$RD && chmod 700 ~/$RD && mkdir ~/$RD/out" || exit 3
tar -C "$W" -cf - before after router.php shot.cjs | ssh -o BatchMode=yes "$H" "tar -C ~/$RD -xf -" || exit 3
RH=$(ssh -o BatchMode=yes "$H" "cd ~/$RD && pwd")
ids=(); port=18700; declare -A URL
for tree in before after; do port=$((port + 1))
  id=$(docker --context "$CTX" run -d --rm --network host --user 1000:1000 -e THEME=black -e WEBROOT=/w/$tree -e PLUGIN=$NAME -e "TABS=PSU form=PsuOptions,Disks=DiskParity" \
    -v "$RH:/w:ro" php:8.2-cli php -d short_open_tag=1 -S 127.0.0.1:$port -t /w/$tree /w/router.php) || exit 4
  ids+=("$id"); URL[$tree]=http://127.0.0.1:$port
done
sleep 2
J='['; sep=''
add() { J+="$sep[\"$1\",\"${URL[$2]}\",\"$3\",$4,\"${5:-}\"${6:+,1}]"; sep=','; }
for w in 1300 390; do
  add "before-11a-$w" before none $w
  add "before-11a-$w-model" before model $w
  add "after-$w-empty" after none $w
  add "after-$w-model" after model $w
  add "after-$w-typed-loosely" after typed $w
  add "after-$w-class" after class $w
  add "after-$w-unknown" after unknown $w
done
J+=']'
docker --context "$CTX" run --rm --network host --user 1000:1000 -e HOME=/tmp -e PWM=/nm/node_modules/playwright -e AXE=/nm/node_modules/axe-core/axe.min.js \
  -e OUT=/o -e "JOBS=$J" -v "$FC_SHOT_NM:/nm:ro" -v "$RH:/w:ro" -v "$RH/out:/o" mcr.microsoft.com/playwright:v1.65.2-noble node /w/shot.cjs
rc=$?
echo "shots rc=$rc"
for id in "${ids[@]}"; do docker --context "$CTX" stop "$id" >/dev/null; done
mkdir -p "$OUT"; ssh -o BatchMode=yes "$H" "tar -C ~/$RD/out -cf - ." | tar -C "$OUT" -xf -
ssh -o BatchMode=yes "$H" "rm -rf ~/$RD"; rm -rf "$W"
ls "$OUT" | wc -l
exit $rc
