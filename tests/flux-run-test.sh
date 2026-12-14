#!/bin/bash
# flux-run-test.sh - scripts/flux-run with a fake clock (no real waiting) and fixture files: the delay from the cfg file,
# the postponement while a parity check / rebuild or the mover runs (retry every 30 min, give up after 24 h), what the
# result's "taken" record says, a superseded plan, the install run skipped when a check ran meanwhile, and a stale
# mover.pid (dead process) that must not postpone. Controls: the busy fixtures do postpone; an idle fixture does not.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
RUN=$PWD/src/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-run
# the work dir must exist before anything removes paths under it: an empty $W would make "rm -rf $W/root $W/run" remove
# /root and /run (F14, reproduced with TMPDIR=/nonexistent)
W=$(mktemp -d "${TMPDIR:-/tmp}/fc-run-test.XXXXXX") || { echo "FAIL mktemp: no work dir"; exit 2; }
[ -n "$W" ] && [ -d "$W" ] || { echo "FAIL mktemp gave no directory"; exit 2; }
trap 'rm -rf "$W"; [ -n "${SLEEPER:-}" ] && kill "$SLEEPER" 2>/dev/null' EXIT
fails=0
ok() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: got '$2', want '$3'"; fails=$((fails + 1)); fi; }
# a collector stand-in: prints a facts document (flux-run only moves it into place)
cat >"$W/collect" <<'C'
#!/bin/bash
echo '{"schema_version":1,"window_s":30}'
C
chmod 755 "$W/collect"
setup() {   # fresh root and run dir; $1 = var.ini body
  rm -rf "$W/root" "$W/run"; mkdir -p "$W/root/var/local/emhttp" "$W/root/var/run" "$W/root/boot/config/plugins/unraid-flux-capacitor" "$W/run"
  printf '%s\n' "$1" >"$W/root/var/local/emhttp/var.ini"
  echo 1000000 >"$W/clock"
}
kv() { sed -n "s/^$2=//p" "$W/run/$1" 2>/dev/null; }
go() { FLUX_TEST_ROOT="$W/root" FLUX_RUN_DIR="$W/run" FLUX_COLLECT="$W/collect" FLUX_FAKE_CLOCK="$W/clock" FLUX_ON_NAP="${ON_NAP:-}" bash "$RUN" "$@"; }

# 1. Run a check: at once, record says manual
setup 'mdResyncPos="0"'; ON_NAP="" go --reason manual; ok "manual: exit 0" "$?" 0
ok "manual: facts written" "$(cat "$W/run/facts.json")" '{"schema_version":1,"window_s":30}'
ok "manual: reason" "$(kv last-run reason)" manual
ok "manual: clock did not move" "$(cat "$W/clock")" 1000000

# 2. after the array started: 3 h by default, no maintenance -> runs at +3 h, not postponed
setup 'mdResyncPos="0"'; ON_NAP="" go --reason started
ok "started: ran 3 h later" "$(cat "$W/clock")" $((1000000 + 3 * 3600))
ok "started: delay_h" "$(kv last-run delay_h)" 3
ok "started: postponed_s" "$(kv last-run postponed_s)" 0
ok "started: plan file removed" "$([ -e "$W/run/scheduled" ] && echo 0 || echo 1)" 1

# 3. the cfg sets 6 h
setup 'mdResyncPos="0"'; echo 'AUTO_CHECK_DELAY_H="6"' >"$W/root/boot/config/plugins/unraid-flux-capacitor/unraid-flux-capacitor.cfg"
ON_NAP="" go --reason started; ok "cfg 6 h: ran 6 h later" "$(cat "$W/clock")" $((1000000 + 6 * 3600))
ok "cfg 6 h: delay_h" "$(kv last-run delay_h)" 6

# 4. a parity check that ends 1 h after the planned time: postponed in 30 min steps, the record says what it waited for
setup 'mdResyncPos="12345"
mdResyncAction="check P"'
cat >"$W/onnap" <<N
#!/bin/bash
[ "\$(cat "$W/clock")" -ge $((1000000 + 4 * 3600)) ] && printf 'mdResyncPos="0"\n' >"$W/root/var/local/emhttp/var.ini"
exit 0
N
chmod 755 "$W/onnap"; ON_NAP=$W/onnap go --reason started
ok "parity check: ran when it ended (+4 h)" "$(cat "$W/clock")" $((1000000 + 4 * 3600))
ok "parity check: postponed 1 h" "$(kv last-run postponed_s)" 3600
ok "parity check: waited for" "$(kv last-run waited)" "a parity check"

# 5. a parity sync that never ends: given up 24 h after the planned time, no result, the skip is recorded
setup 'mdResyncPos="5"
mdResyncAction="recon P"'
ON_NAP="" go --reason started
ok "endless sync: no result" "$([ -e "$W/run/facts.json" ] && echo 0 || echo 1)" 1
ok "endless sync: skip recorded" "$(kv auto-skipped waited)" "a parity sync"
ok "endless sync: gave up at +3 h +24 h" "$(kv auto-skipped epoch)" $((1000000 + 27 * 3600))

# 6. the mover (a live process in mover.pid) and a disk rebuild together
sleep 600 & SLEEPER=$!
setup 'mdResyncPos="9"
mdResyncAction="recon D5"'
echo "$SLEEPER" >"$W/root/var/run/mover.pid"
cat >"$W/onnap2" <<N
#!/bin/bash
[ "\$(cat "$W/clock")" -ge $((1000000 + 3 * 3600 + 1800)) ] && { printf 'mdResyncPos="0"\n' >"$W/root/var/local/emhttp/var.ini"; rm -f "$W/root/var/run/mover.pid"; }
exit 0
N
chmod 755 "$W/onnap2"; ON_NAP=$W/onnap2 go --reason started
ok "rebuild + mover: waited for both" "$(kv last-run waited)" "a disk rebuild and the mover"
ok "rebuild + mover: postponed 30 min" "$(kv last-run postponed_s)" 1800

# 7. a stale mover.pid (no such process) does not postpone; control: the same file with a live pid does (case 6)
setup 'mdResyncPos="0"'; echo 4194999 >"$W/root/var/run/mover.pid"
kill -0 4194999 2>/dev/null && echo "note: pid 4194999 exists here, case 7 is not meaningful"
ON_NAP="" go --reason started; ok "stale mover.pid: not postponed" "$(kv last-run postponed_s)" 0
kill "$SLEEPER" 2>/dev/null; SLEEPER=

# 8. a later array start supersedes the plan: the first runner exits without a result
setup 'mdResyncPos="0"'
cat >"$W/onnap3" <<N
#!/bin/bash
echo "999999 0" >"$W/run/scheduled"
N
chmod 755 "$W/onnap3"; ON_NAP=$W/onnap3 go --reason started
ok "superseded: no result" "$([ -e "$W/run/facts.json" ] && echo 0 || echo 1)" 1

# 9. the install run is skipped when a check ran during its delay (control: it runs when none did)
setup 'mdResyncPos="0"'
cat >"$W/onnap4" <<N
#!/bin/bash
echo '{"schema_version":1,"window_s":10,"by":"page"}' >"$W/run/facts.json"; touch -d @\$(cat "$W/clock") "$W/run/facts.json"
N
chmod 755 "$W/onnap4"; ON_NAP=$W/onnap4 go --reason install --delay 20
ok "install: skipped after a page check" "$(grep -c '"by":"page"' "$W/run/facts.json")" 1
setup 'mdResyncPos="0"'; ON_NAP="" go --reason install --delay 20
ok "install control: runs when no check ran" "$(kv last-run reason)" install

# 10. bad input refused
go --window 5 >/dev/null 2>&1; ok "window 5 refused" "$?" 2
go --reason nightly >/dev/null 2>&1; ok "unknown reason refused" "$?" 2
echo "flux-run: $fails failure(s)"; exit $(( fails > 0 ))
