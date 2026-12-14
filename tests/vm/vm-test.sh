#!/bin/bash
# vm-test.sh - install test on an Unraid TEST VM (never a production server):
#   state snapshot -> install the built package (a copy of the .plg that reads the txz from /tmp, same blocks otherwise)
#   -> screenshots (empty, a 10 s check, the two example servers, dark and light themes) -> plugin remove
#   Since 2026.12.05d also: the Plugins page row (before = FC_VM_BEFORE_PLG/FC_VM_BEFORE_PKG installed first, after =
#   this build, installed over it as an update), the background check the install starts (last-run reason install),
#   the page starting a check by itself when it has no result (progress, then the result without a click), a wake
#   trace of the automatic path (flux-run, as event/started runs it), the VM's idle interrupt rate, term popovers by
#   mouse and keyboard in both themes, every Unraid page link (status + title), and axe on the result in both themes.
#   -> state snapshot -> theme restored -> diff of the two snapshots. Output: tests/.work/vm/ (the README screenshots
#   come from this run with FC_VM_README_SHOTS=1, or without a VM from tests/render-shots.sh).
# Optional: FC_VM_TRACE = a local copy of a ftrace wrapper "SCRIPT -- CMD" that prints "bio=N scsi=N" for CMD's whole
#   process tree: the installed collector is traced, and a 4 KiB direct read of a VM disk is the control.
# Where things are comes from the environment, so nothing about a test lab is kept in the repository:
#   FC_VM_HOST       address of the Unraid test VM            FC_VM_PORT   its SSH port (root login by key)
#   FC_VM_PWFILE     local file with the VM's root password (the browser login for the screenshots)
#   FC_VM_LOCK       lock file shared by everyone who uses the VM (flock)
#   FC_SHOT_SSH      user@host of the machine that runs the Playwright container and reaches the VM's web page
#   FC_SHOT_DOCKER   docker context of that machine          FC_SHOT_NM   its node_modules directory holding playwright
#   FC_SHOT_URL      the VM's web address as seen from that machine, ex. http://127.0.0.1:8080
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 2
FC_VM_LOCK_WAIT=${FC_VM_LOCK_WAIT:-1800}
for v in FC_VM_HOST FC_VM_PORT FC_VM_PWFILE FC_VM_LOCK FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM FC_SHOT_URL; do
  [ -n "${!v:-}" ] || { echo "set $v (see the header of this script)"; exit 2; }
done
REPO=$PWD; OUT=$REPO/tests/.work/vm; mkdir -p "$OUT"
# every step that can fail counts here, and the exit status says so (F16: the run used to end 0 whatever failed)
FAILS=0
fail() { echo "FAIL $*"; FAILS=$((FAILS + 1)); }
H="ssh -o BatchMode=yes -o ConnectTimeout=8 $FC_SHOT_SSH"
R="ssh -o BatchMode=yes -o ConnectTimeout=8 -p $FC_VM_PORT root@$FC_VM_HOST"
VER=$(sed -n 's/.*ENTITY version *"\([^"]*\)".*/\1/p' unraid-flux-capacitor.plg)
PKG=unraid-flux-capacitor-$VER-x86_64-1.txz
[ -f "packages/$PKG" ] || { echo "build first: packages/$PKG missing"; exit 2; }
exec 9>"$FC_VM_LOCK"
flock -w "$FC_VM_LOCK_WAIT" 9 || { echo "VM lock busy for $FC_VM_LOCK_WAIT s: giving up"; exit 3; }
echo "lock held $(date -Is)"
$R 'cat /etc/unraid-version' | grep -q '7.4.0' || { echo "not the 7.4.0 VM"; exit 4; }
snap() { $R 'ls -la /var/log/plugins/ /boot/config/plugins/ | grep -v "^total"; ls /usr/local/emhttp/plugins/ | sort; ls -d /var/run/unraid-flux-capacitor 2>&1; grep "^theme=" /boot/config/plugins/dynamix/dynamix.cfg; ls /boot/config/plugins-removed/ /boot/config/plugins-error/ 2>&1' ; }
snap > "$OUT/snap-before.txt"
# the VM's idle interrupt rate (nothing of ours installed yet): /proc/stat "intr" total over 30 s
# shellcheck disable=SC2016  # expanded on the VM
$R 'a=$(awk "/^intr/{print \$2}" /proc/stat); sleep 30; b=$(awk "/^intr/{print \$2}" /proc/stat); echo "idle_irq_per_s=$(( (b - a) / 30 ))"; uptime; cat /sys/devices/system/cpu/cpu0/cpuidle/state*/name | tr "\n" " "; echo' > "$OUT/vm-idle-irq.txt" 2>&1
echo "VM idle: $(head -1 "$OUT/vm-idle-irq.txt")"
THEME=$(sed -n 's/^theme="\(.*\)"/\1/p' "$OUT/snap-before.txt")
echo "theme before: $THEME"
shot() { local n=$1; shift; $H "rm -rf ~/fc-test/gui/out/$n"; docker --context "$FC_SHOT_DOCKER" run --rm --network host --user 1000:1000 -e HOME=/tmp -e B="$FC_SHOT_URL" -e PWM=/nm/node_modules/playwright -e PWFILE=/w/.pw -e LINKS="${LINKS:-}" \
  -v "$FC_SHOT_NM:/nm:ro" -v "$GUI:/w" -w /w mcr.microsoft.com/playwright:v1.65.2-noble node /w/fc-shot.js "/w/out/$n" "$@"; local rc=$?; echo "shot $n rc=$rc"; [ $rc -eq 0 ] || fail "shot $n (rc $rc)"; return $rc; }
settheme() { $R "sed -i 's/^theme=.*/theme=\"$1\"/' /boot/config/plugins/dynamix/dynamix.cfg"; }
$H 'mkdir -p ~/fc-test/gui && chmod 700 ~/fc-test' && scp -q tests/vm/fc-shot.js "$FC_SHOT_SSH:fc-test/gui/"
$H 'umask 077; cat > ~/fc-test/gui/.pw' < "$FC_VM_PWFILE"
GUI=$($H 'cd ~/fc-test/gui && pwd')
# the Plugins page row before: an earlier release installed first (optional)
if [ -n "${FC_VM_BEFORE_PLG:-}" ] && [ -n "${FC_VM_BEFORE_PKG:-}" ]; then
  # Unraid names a plugin after its .plg file: the earlier .plg keeps its name, in a directory of its own
  mkdir -p "$OUT/before"; sed 's|<URL>&pkgURL;</URL>|<LOCAL>/tmp/\&pkg;</LOCAL>|' "$FC_VM_BEFORE_PLG" > "$OUT/before/unraid-flux-capacitor.plg"
  $R 'mkdir -p /tmp/fc-before' && scp -q -P "$FC_VM_PORT" "$OUT/before/unraid-flux-capacitor.plg" "root@$FC_VM_HOST:/tmp/fc-before/" && scp -q -P "$FC_VM_PORT" "$FC_VM_BEFORE_PKG" "root@$FC_VM_HOST:/tmp/" || exit 6
  $R 'plugin install /tmp/fc-before/unraid-flux-capacitor.plg forced' > "$OUT/install-before.log" 2>&1; rc=$?; echo "install before rc=$rc"; [ $rc -eq 0 ] || fail "install of the earlier release (rc $rc)"; tail -3 "$OUT/install-before.log"
  shot plugins-before plugins-before plugins
fi
sed 's|<URL>&pkgURL;</URL>|<LOCAL>/tmp/\&pkg;</LOCAL>|' unraid-flux-capacitor.plg > "$OUT/unraid-flux-capacitor.plg"
grep -q '<LOCAL>/tmp/&pkg;</LOCAL>' "$OUT/unraid-flux-capacitor.plg" || { echo "test plg rewrite failed"; exit 5; }
scp -q -P "$FC_VM_PORT" "packages/$PKG" "$OUT/unraid-flux-capacitor.plg" "root@$FC_VM_HOST:/tmp/" || exit 6
# the earlier release's install check may have written last-run already: only a last-run written after this install
# counts (U28), so the old one goes and its time is the floor
$R 'rm -f /var/run/unraid-flux-capacitor/last-run'
T_INSTALL=$($R 'date +%s')
$R 'plugin install /tmp/unraid-flux-capacitor.plg forced' > "$OUT/install.log" 2>&1; rc=$?; echo "install rc=$rc" | tee -a "$OUT/install.log"; [ $rc -eq 0 ] || fail "install (rc $rc)"
tail -15 "$OUT/install.log"
# the background check the install started (20 s delay + a 30 s window): wait for its last-run, up to 150 s
got=
for _ in $(seq 30); do $R "f=/var/run/unraid-flux-capacitor/last-run; test -s \$f && [ \$(stat -c %Y \$f) -ge $T_INSTALL ]" && { got=1; break; }; sleep 5; done
[ -n "$got" ] || fail "no last-run from this install's background check within 150 s"
$R 'cat /var/run/unraid-flux-capacitor/last-run; ls -l /var/run/unraid-flux-capacitor/' > "$OUT/install-run.txt" 2>&1; echo "install run:"; cat "$OUT/install-run.txt"
shot plugins-after plugins-after plugins
$R 'ls -l /var/log/plugins/unraid-flux-capacitor.plg; ls /usr/local/emhttp/plugins/unraid-flux-capacitor/' >> "$OUT/install.log" 2>&1
# read-only claim, measured: the collector run on the VM over SSH (bash -s) writes nothing
$R 'touch /tmp/fc-marker; sleep 1'
$R 'bash -s -- --window 3' < src/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect > "$OUT/vm-facts.json"; echo "ssh collect rc=$?"
# files changed since the marker on / and /boot (other services on the VM may write too: the list is saved for reading)
$R 'touch /tmp/fc-control; find / /boot -xdev -newer /tmp/fc-marker -type f 2>&1 | grep -vE "^/(proc|sys|dev)/" | sort; rm -f /tmp/fc-marker /tmp/fc-control' > "$OUT/ssh-collect-writes.txt"; echo "files changed during the SSH collect run: $(grep -c . "$OUT/ssh-collect-writes.txt") (see ssh-collect-writes.txt; /tmp/fc-control is the planted control and must be listed)"; if grep -qx /tmp/fc-control "$OUT/ssh-collect-writes.txt"; then echo "control listed: the check can see a write"; else fail "CONTROL MISSING: the write check is blind"; fi
if jq -e '.schema_version == 1' "$OUT/vm-facts.json" >/dev/null; then echo "VM facts: valid JSON"; else fail "VM facts: INVALID"; fi
php src/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-capacitor analyze "$OUT/vm-facts.json" > "$OUT/vm-analysis.txt"; rc=$?; echo "analyze rc=$rc"; [ $rc -eq 0 ] || fail "analyze of the VM facts (rc $rc)"
if [ -n "${FC_VM_TRACE:-}" ]; then
  scp -q -P "$FC_VM_PORT" "$FC_VM_TRACE" "root@$FC_VM_HOST:/tmp/fc-trace.sh"
  $R 'bash /tmp/fc-trace.sh -- /usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect --window 3; echo' > "$OUT/vm-trace.txt" 2>&1
  # shellcheck disable=SC2016  # expanded on the VM
  $R 'd=$(ls /dev/sd[b-z] | head -1); echo "control on $d:"; bash /tmp/fc-trace.sh -- dd if="$d" of=/dev/null bs=4096 count=1 iflag=direct status=none; echo; rm -f /tmp/fc-trace.sh' >> "$OUT/vm-trace.txt" 2>&1
  # the automatic path as event/started runs it (5 s delay instead of 3 h; busy() check, nice/ionice, flock), traced whole
  scp -q -P "$FC_VM_PORT" "$FC_VM_TRACE" "root@$FC_VM_HOST:/tmp/fc-trace.sh"
  $R 'bash /tmp/fc-trace.sh -- /usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-run --reason started --delay 5 --window 10; echo; cat /var/run/unraid-flux-capacitor/last-run; rm -f /tmp/fc-trace.sh' > "$OUT/vm-trace-auto.txt" 2>&1
  echo "wake trace (collector, then the control read):"; cat "$OUT/vm-trace.txt"
  echo "wake trace of the automatic path (flux-run --reason started):"; cat "$OUT/vm-trace-auto.txt"
fi
# screenshots in a Playwright container on the shot machine
# the page with the result of the automatic run, then with no result at all: it starts a check by itself
settheme black; shot black-auto-result black-auto-result
$R 'rm -f /var/run/unraid-flux-capacitor/facts.json /var/run/unraid-flux-capacitor/last-run'
shot black-empty black-empty auto
shot black black run psu
$R "cat /boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg" > "$OUT/psu-cfg.txt" 2>&1; echo "PSU cfg after the page save: $(tr "\n" " " < "$OUT/psu-cfg.txt")"
$R 'ls -la /var/run/unraid-flux-capacitor/; cat /var/run/unraid-flux-capacitor/collect.err 2>&1 | head -20' > "$OUT/vm-run-dir.txt" 2>&1
settheme white; shot white white
# the page with an example server's stack: tests/hosts/run/example-*.facts.json + overlay (what the current collector
# reads from the same files), placed in the plugin's RAM dir
for h in example-a example-b; do
  # shellcheck disable=SC2016  # PHP code
  php -r '$f = json_decode(file_get_contents($argv[1]), true); $o = json_decode(file_get_contents($argv[2]), true); unset($o["_note"]);
    file_put_contents($argv[3], json_encode(array_replace_recursive($f, $o)));' "tests/hosts/run/$h.facts.json" "tests/hosts/run/$h.overlay.json" "$OUT/$h.facts.json"
  scp -q -P "$FC_VM_PORT" "$OUT/$h.facts.json" "root@$FC_VM_HOST:/var/run/unraid-flux-capacitor/facts.json"
  settheme black; shot "$h-black" "$h-black"; settheme white; shot "$h-white" "$h-white"
done
# example-a again: term popovers and axe in both themes, then every Unraid page link it shows plus the fixed list
scp -q -P "$FC_VM_PORT" "$OUT/example-a.facts.json" "root@$FC_VM_HOST:/var/run/unraid-flux-capacitor/facts.json"
for t in black white; do settheme $t; shot "tips-$t" "tips-$t" tips; shot "axe-$t" "axe-$t" axe; shot "layout-$t" "layout-$t" layout; done
LINKS=$(php -r 'require "src/usr/local/emhttp/plugins/unraid-flux-capacitor/include/Glossary.php"; echo implode(" ", array_unique(array_values(FluxGlossary::PATHS))), " /Main/Device?name=disk1";')
export LINKS; shot links links links
$R 'rm -f /var/run/unraid-flux-capacitor/facts.json'
settheme "$THEME"; echo "theme restored to $THEME"
mkdir -p "$OUT/shots"; $H 'tar -C ~/fc-test/gui/out -cf - .' | tar -C "$OUT/shots" -xf -
$H 'rm -rf ~/fc-test'
grep -hv 'Permissions policy violation: unload' "$OUT"/shots/*/*-errors.txt > "$OUT/page-errors.txt"; echo "page errors: $(grep -c . "$OUT/page-errors.txt")"
# remove and compare
$R 'plugin remove unraid-flux-capacitor.plg' > "$OUT/remove.log" 2>&1; rc=$?; echo "remove rc=$rc"; [ $rc -eq 0 ] || fail "remove (rc $rc)"; tail -3 "$OUT/remove.log"
$R 'rm -rf /tmp/fc-before; rm -f /tmp/'"$(basename "${FC_VM_BEFORE_PKG:-none}")"'; rm -f /tmp/unraid-flux-capacitor.plg /tmp/'"$PKG"'; rm -f /boot/config/plugins-removed/unraid-flux-capacitor.plg'
snap > "$OUT/snap-after.txt"
if diff <(awk '{print $NF}' "$OUT/snap-before.txt") <(awk '{print $NF}' "$OUT/snap-after.txt") > "$OUT/snap-diff.txt"; then echo "state after remove = before"; else fail "STATE DIFFERS:"; cat "$OUT/snap-diff.txt"; fi
find "$OUT/shots" -name '*.png' | sed "s#^$OUT/##" | sort
# FC_VM_README_SHOTS=1: the README screenshots from this run (single panels of the example servers, the empty page, About)
if [ "${FC_VM_README_SHOTS:-}" = 1 ]; then
  for pair in example-a-white/example-a-white-stack:example-a-light example-a-black/example-a-black-stack:example-a-dark \
    example-b-white/example-b-white-stack:example-b-light example-b-black/example-b-black-stack:example-b-dark \
    black-empty/black-empty-progress:first-run-dark white/white-about:about-light black/black-about:about-dark; do
    cp "$OUT/shots/${pair%%:*}.png" "docs/screenshots/${pair#*:}.png" || fail "MISSING ${pair%%:*}"
  done
fi
echo "done $(date -Is): $FAILS failure(s)"
exit $((FAILS > 0))
