#!/bin/bash
# shellcheck disable=SC2016  # the single-quoted commands are expanded on the VM
# vm-history.sh - the background history on the Unraid TEST VM over a long run (default 2 h), never a production server:
#   lock (flock) -> state snapshot -> install the built package -> the sampler the install started is stopped (its
#   snapshot is the first flash write) -> the array disks are spun down (emcmd cmdSpindown) -> the sampler runs for
#   FC_HIST_S seconds under FC_VM_TRACE (ftrace: every bio and SCSI command of its whole process tree, per device) ->
#   spin states before/after, files written on /boot and their bytes, the snapshot size -> a control read traced the same
#   way -> screenshots and axe of the page's history block in both themes -> remove -> state compare.
# Environment: as tests/vm/vm-test.sh (FC_VM_HOST, FC_VM_PORT, FC_VM_PWFILE, FC_VM_LOCK, FC_SHOT_*), FC_VM_TRACE required,
# FC_HIST_S (default 7200). Output: tests/.work/vm-history/.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 2
for v in FC_VM_HOST FC_VM_PORT FC_VM_PWFILE FC_VM_LOCK FC_SHOT_SSH FC_SHOT_DOCKER FC_SHOT_NM FC_SHOT_URL FC_VM_TRACE; do
  [ -n "${!v:-}" ] || { echo "set $v (see tests/vm/vm-test.sh)"; exit 2; }
done
DUR=${FC_HIST_S:-7200}
OUT=$PWD/tests/.work/vm-history
H="ssh -o BatchMode=yes -o ConnectTimeout=8 $FC_SHOT_SSH"
R="ssh -o BatchMode=yes -o ConnectTimeout=8 -o ServerAliveInterval=60 -p $FC_VM_PORT root@$FC_VM_HOST"
VER=$(sed -n 's/.*ENTITY version *"\([^"]*\)".*/\1/p' unraid-flux-capacitor.plg)
PKG=unraid-flux-capacitor-$VER-x86_64-1.txz
[ -f "packages/$PKG" ] || { echo "build first: packages/$PKG missing"; exit 2; }
exec 9>"$FC_VM_LOCK"
flock -w "${FC_VM_LOCK_WAIT:-1800}" 9 || { echo "VM lock busy: giving up"; exit 3; }
# only the lock holder clears the report dir: a second run that gives up above must not wipe the running one's (F15)
rm -rf "$OUT"; mkdir -p "$OUT"
echo "lock held $(date -Is)"
$R 'cat /etc/unraid-version' | grep -q '7.4.0' || { echo "not the 7.4.0 VM"; exit 4; }
snap() { $R 'ls -la /var/log/plugins/ /boot/config/plugins/ | grep -v "^total"; ls /usr/local/emhttp/plugins/ | sort; ls -d /var/run/unraid-flux-capacitor 2>&1; grep "^theme=" /boot/config/plugins/dynamix/dynamix.cfg; ls /boot/config/plugins-removed/ /boot/config/plugins-error/ 2>&1' ; }
snap > "$OUT/snap-before.txt"
THEME=$(sed -n 's/^theme="\(.*\)"/\1/p' "$OUT/snap-before.txt")
sed 's|<URL>&pkgURL;</URL>|<LOCAL>/tmp/\&pkg;</LOCAL>|' unraid-flux-capacitor.plg > "$OUT/unraid-flux-capacitor.plg"
scp -q -P "$FC_VM_PORT" "packages/$PKG" "$OUT/unraid-flux-capacitor.plg" "$FC_VM_TRACE" "root@$FC_VM_HOST:/tmp/" || exit 6
$R "mv /tmp/$(basename "$FC_VM_TRACE") /tmp/fc-trace.sh"
$R 'plugin install /tmp/unraid-flux-capacitor.plg forced' > "$OUT/install.log" 2>&1; echo "install rc=$?"
S=/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-sampler
$R "sleep 5; $S status; $S stop; $S status" > "$OUT/sampler-before.txt" 2>&1; cat "$OUT/sampler-before.txt"
# the flash device (for the per-device trace lines) and the array disks' devices
# shellcheck disable=SC2016  # expanded on the VM
$R 'd=$(sed -n "/^\[\"flash\"\]/,/^\[/s/^device=\"\(.*\)\"/\1/p" /var/local/emhttp/disks.ini); echo "flash=$d $(cat /sys/block/$d/dev)"; for x in $(grep "^device=\"sd" /var/local/emhttp/disks.ini | sed "s/device=\"\(.*\)\"/\1/"); do echo "disk $x $(cat /sys/block/$x/dev)"; done' > "$OUT/devices.txt"; cat "$OUT/devices.txt"
$R 'for n in disk1 disk2 parity; do emcmd cmdSpindown=$n; done; sleep 60; grep -E "^(name|device|spundown)=" /var/local/emhttp/disks.ini | paste - - - | head -6' > "$OUT/spin-before.txt" 2>&1; echo "spin states before:"; cat "$OUT/spin-before.txt"
$R 'awk "{print \$3, \$4+\$8}" /proc/diskstats | grep -E "^sd" ' > "$OUT/diskstats-before.txt"
$R 'touch /tmp/fc-hist-marker'
echo "traced sampler run: $DUR s from $(date -Is)"
$R "bash /tmp/fc-trace.sh -- $S run --duration $DUR" > "$OUT/trace.txt" 2>&1; echo "trace rc=$?"
cat "$OUT/trace.txt"
$R 'grep -E "^(name|device|spundown)=" /var/local/emhttp/disks.ini | paste - - - | head -6' > "$OUT/spin-after.txt"; echo "spin states after:"; cat "$OUT/spin-after.txt"
$R 'awk "{print \$3, \$4+\$8}" /proc/diskstats | grep -E "^sd" ' > "$OUT/diskstats-after.txt"
# what was written on the flash drive during the run, and the history's size in RAM
$R 'find /boot -xdev -newer /tmp/fc-hist-marker -type f -printf "%s %p\n" 2>&1; echo "RAM history:"; du -sb /var/run/unraid-flux-capacitor/history; ls -l /var/run/unraid-flux-capacitor/history' > "$OUT/writes.txt"; cat "$OUT/writes.txt"
$R "$S status; $S export disk1 | head -c 400; echo" > "$OUT/status-after.txt" 2>&1; cat "$OUT/status-after.txt"
# control: the same trace sees a 4 KiB direct read of an array disk
# shellcheck disable=SC2016
$R 'd=$(grep -m1 "^device=\"sd" /var/local/emhttp/disks.ini | sed "s/device=\"\(.*\)\"/\1/"); echo "control on /dev/$d ($(cat /sys/block/$d/dev)):"; bash /tmp/fc-trace.sh -- dd if=/dev/$d of=/dev/null bs=4096 count=1 iflag=direct status=none; rm -f /tmp/fc-trace.sh /tmp/fc-hist-marker' > "$OUT/control.txt" 2>&1; cat "$OUT/control.txt"
# the page's history block, both themes, with axe
$H 'mkdir -p ~/fc-test/gui && chmod 700 ~/fc-test' && scp -q tests/vm/fc-shot.js "$FC_SHOT_SSH:fc-test/gui/"
$H 'umask 077; cat > ~/fc-test/gui/.pw' < "$FC_VM_PWFILE"
GUI=$($H 'cd ~/fc-test/gui && pwd')
shot() { local n=$1; shift; docker --context "$FC_SHOT_DOCKER" run --rm --network host --user 1000:1000 -e HOME=/tmp -e B="$FC_SHOT_URL" -e PWM=/nm/node_modules/playwright -e PWFILE=/w/.pw \
  -v "$FC_SHOT_NM:/nm:ro" -v "$GUI:/w" -w /w mcr.microsoft.com/playwright:v1.65.2-noble node /w/fc-shot.js "/w/out/$n" "$@"; echo "shot $n rc=$?"; }
settheme() { $R "sed -i 's/^theme=.*/theme=\"$1\"/' /boot/config/plugins/dynamix/dynamix.cfg"; }
for t in black white; do settheme $t; shot "hist-$t" "hist-$t" history; done
settheme "$THEME"; echo "theme restored to $THEME"
mkdir -p "$OUT/shots"; $H 'tar -C ~/fc-test/gui/out -cf - .' | tar -C "$OUT/shots" -xf -
$H 'rm -rf ~/fc-test'
$R 'plugin remove unraid-flux-capacitor.plg' > "$OUT/remove.log" 2>&1; echo "remove rc=$?"
$R "rm -f /tmp/unraid-flux-capacitor.plg /tmp/$PKG /boot/config/plugins-removed/unraid-flux-capacitor.plg; ls /boot/config/plugins/unraid-flux-capacitor 2>&1; pgrep -fa 'scripts/flux-[s]ampler' || echo 'no sampler left'" > "$OUT/after-remove.txt" 2>&1; cat "$OUT/after-remove.txt"
snap > "$OUT/snap-after.txt"
if diff <(awk '{print $NF}' "$OUT/snap-before.txt") <(awk '{print $NF}' "$OUT/snap-after.txt") > "$OUT/snap-diff.txt"; then echo "state after remove = before"; else echo "STATE DIFFERS:"; cat "$OUT/snap-diff.txt"; fi
echo "done $(date -Is)"
