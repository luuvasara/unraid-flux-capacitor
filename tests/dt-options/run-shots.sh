#!/bin/bash
# run-shots.sh OUTDIR - the background history block (Disk Talkers per disk, spin-down off) rendered with Unraid's own stylesheets (kit/render harness,
# tests/.work/webgui) and shot on the shot machine (FC_SHOT_*), not the workstation: one php:8.2-cli container per tree and
# theme (before = the 2026.12.06a commit c70515a, after = this working tree, 2026.12.07a), one Playwright container for the shots + axe.
set -uo pipefail
HERE=$(cd "$(dirname "$0")/../.." && pwd); OUT=${1:?outdir}; NAME=unraid-flux-capacitor
# where things are comes from the environment, as in tests/vm/vm-test.sh: FC_SHOT_SSH (user@host of the shot machine),
# FC_SHOT_DOCKER (its docker context), FC_SHOT_NM (its node_modules directory holding playwright and axe-core)
for v in FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM; do [ -n "${!v:-}" ] || { echo "set $v"; exit 2; }; done
H=$FC_SHOT_SSH; CTX=$FC_SHOT_DOCKER; RD=fc-dtopt
W=$(mktemp -d "$HERE/tests/.work/dtopt.XXXX")
stage() {  # stage <dir> <plugin-src-dir>
  mkdir -p "$1/plugins" "$1/webGui/javascript"
  cp -a "$2" "$1/plugins/$NAME"
  cp "$HERE/tests/dt-options/DtOptions.page" "$1/plugins/$NAME/"; cp "$HERE/tests/dt-options/fixture.php" "$1/plugins/$NAME/dt-fixture.php"
  cp -a "$HERE/tests/.work/webgui/webGui/styles" "$1/webGui/"; cp "$HERE/tests/.work/webgui/webGui/javascript/jquery.js" "$1/webGui/javascript/"
}
mkdir -p "$W/src06a"; git -C "$HERE" archive c70515a "src/usr/local/emhttp/plugins/$NAME" | tar -x -C "$W/src06a"
stage "$W/before" "$W/src06a/src/usr/local/emhttp/plugins/$NAME"
stage "$W/after" "$HERE/src/usr/local/emhttp/plugins/$NAME"
cp "$HERE/kit/render/router.php" "$HERE/tests/dt-options/shot.cjs" "$W/"
ssh -o BatchMode=yes $H "rm -rf ~/$RD && mkdir -p ~/$RD && chmod 700 ~/$RD && mkdir ~/$RD/out" || exit 3
tar -C "$W" -cf - before after router.php shot.cjs | ssh -o BatchMode=yes $H "tar -C ~/$RD -xf -" || exit 3
RH=$(ssh -o BatchMode=yes $H "cd ~/$RD && pwd")
ids=()
port=18600
declare -A URL
for tree in before after; do for th in black white; do port=$((port + 1))
  id=$(docker --context $CTX run -d --rm --network host --user 1000:1000 -e THEME=$th -e WEBROOT=/w/$tree -e PLUGIN=$NAME -e "TABS=Disk Talkers=DtOptions" \
    -v "$RH:/w:ro" php:8.2-cli php -d short_open_tag=1 -S 127.0.0.1:$port -t /w/$tree /w/router.php) || exit 4
  ids+=("$id"); URL[$tree-$th]=http://127.0.0.1:$port
done; done
sleep 2
J='['; sep=''
add() { J+="$sep[\"$1\",\"${URL[$2]}\",\"$3\",\"$4\",$5${6:+,\"$6\"}]"; sep=','; }
for th in black white; do for sc in tower mixed; do for w in 1500 390; do
  add "before-06a-$sc-$w-$th" before-$th x $sc $w
  add "after-07a-$sc-$w-$th" after-$th x $sc $w
done; done; done
add "tip-busywith-black" after-black x tower 1500 dt-awake
add "tip-wokeit-white" after-white x mixed 1500 dt-woke
add "tip-spindelay-white" after-white x tower 1500 spindelay
J+=']'
docker --context $CTX run --rm --network host --user 1000:1000 -e HOME=/tmp -e PWM=/nm/node_modules/playwright -e AXE=/nm/node_modules/axe-core/axe.min.js \
  -e OUT=/o -e "JOBS=$J" -v "$FC_SHOT_NM:/nm:ro" -v "$RH:/w:ro" -v "$RH/out:/o" mcr.microsoft.com/playwright:v1.65.2-noble node /w/shot.cjs
rc=$?
echo "shots rc=$rc"
for id in "${ids[@]}"; do docker --context $CTX logs "$id" 2>&1 | grep -iE "fatal|warning|error" | head -5; docker --context $CTX stop "$id" >/dev/null; done
mkdir -p "$OUT"; ssh -o BatchMode=yes $H "tar -C ~/$RD/out -cf - ." | tar -C "$OUT" -xf -
ssh -o BatchMode=yes $H "rm -rf ~/$RD"; rm -rf "$W"
ls "$OUT" | wc -l
exit $rc
