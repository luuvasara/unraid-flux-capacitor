#!/bin/bash
# render-shots.sh - the README screenshots without a server: the "Why not lower?" tab and the About tab, rendered with
# Unraid's own stylesheets in the kit's render harness (kit/render), from the example servers in tests/hosts/run/
# (facts + overlay, as the current collector reads them), black and white themes, one panel per image.
# Needs a built package, php, Chrome and node with playwright. Env: PLAYWRIGHT_MODULE (path of the playwright node
# module), CHROME (default google-chrome), OUT (default docs/screenshots).
set -euo pipefail
HERE=$(cd "$(dirname "$0")/.." && pwd); NAME=unraid-flux-capacitor
: "${PLAYWRIGHT_MODULE:?set PLAYWRIGHT_MODULE to the playwright node module path}"
OUT=${OUT:-$HERE/docs/screenshots}; mkdir -p "$OUT"
# shellcheck disable=SC1091
. "$HERE/kit/render/render-lib.sh"
PLUGIN_ROOT=$HERE "$HERE/kit/render/fetch-webgui.sh"
W=$HERE/tests/.work/shots; rm -rf "$W"; mkdir -p "$W"
web=$W/web; stage_web "$web" || exit 1
P=$web/plugins/$NAME
# a test copy of the tab that reads its results from a fixture directory instead of /var/run and takes the theme from
# the harness (on a server both come from Unraid); the shipped page is not changed
# shellcheck disable=SC2016  # PHP code: the $ are for PHP, not the shell
sed -e 's#FluxPage::stackHtml(\$fc_root)#FluxPage::stackHtml($fc_root, (string)getenv("FC_DIR"))#' \
    -e 's#^\$fc_dark = .*#$fc_dark = in_array(getenv("THEME"), ["black", "gray"], true);#' \
    "$P/FluxCapacitorStack.page" >"$P/FluxCapacitorStackShot.page"
if ! grep -q 'getenv("FC_DIR")' "$P/FluxCapacitorStackShot.page" || ! grep -q 'getenv("THEME")' "$P/FluxCapacitorStackShot.page"; then
  echo "FAIL the test copy of the page was not rewritten"; exit 1
fi
for c in empty example-a example-b; do
  mkdir -p "$W/run-$c"
  [ "$c" = empty ] && continue
  # shellcheck disable=SC2016  # PHP code
  php -r '$f = json_decode(file_get_contents($argv[1]), true); $o = json_decode(file_get_contents($argv[2]), true); unset($o["_note"]);
    file_put_contents($argv[3], json_encode(array_replace_recursive($f, $o)));' \
    "$HERE/tests/hosts/run/$c.facts.json" "$HERE/tests/hosts/run/$c.overlay.json" "$W/run-$c/facts.json"
done
shoot() {  # shoot <case> <theme> <name-prefix>
  local port; port=$(free_port)
  FC_DIR=$W/run-$1 start_harness "$web" "$port" "$2" "Why not lower?=FluxCapacitorStackShot,About=FluxCapacitorAbout" ""
  BASE="http://127.0.0.1:$port" PREFIX="$OUT/$3" node "$HERE/tests/render-shots.cjs"
  render_cleanup
  # shellcheck disable=SC2034  # PIDS belongs to render-lib.sh
  PIDS=()
}
shoot example-a white example-a-light
shoot example-a black example-a-dark
shoot example-b white example-b-light
shoot example-b black example-b-dark
shoot empty black first-run-dark
shoot empty white first-run-light
echo "shots in $OUT"
