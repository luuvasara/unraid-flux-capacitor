#!/bin/bash
# run-tests.sh - the whole suite. Runs anywhere with bash, php, python3 and jq (shellcheck and php8.2 when present).
# Exit 0 only when every step passed. Each step prints its own result line.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
P=src/usr/local/emhttp/plugins/unraid-flux-capacitor
W=tests/.work; mkdir -p "$W"
fails=0
step() { local name=$1; shift; echo "== $name"; if "$@"; then echo "PASS $name"; else echo "FAIL $name"; fails=$((fails + 1)); fi; }

lint_shell() {
  local f ok=0
  for f in "$P/scripts/flux-collect" "$P/scripts/flux-run" "$P/event/started" "$P/event/stopping" tests/*.sh build.sh; do bash -n "$f" || ok=1; done
  if command -v shellcheck >/dev/null; then shellcheck -S warning -x "$P/scripts/flux-collect" "$P/scripts/flux-run" "$P/event/started" "$P/event/stopping" tests/*.sh build.sh || ok=1; else echo "shellcheck not installed: skipped"; fi
  return $ok
}
lint_php() {
  local f ok=0 out
  while IFS= read -r -d '' f; do
    out=$(php -d short_open_tag=1 -l "$f" 2>&1) || { echo "$out"; ok=1; }
    if command -v php8.2 >/dev/null; then out=$(php8.2 -n -d short_open_tag=1 -l "$f" 2>&1) || { echo "php8.2: $out"; ok=1; }; fi
  done < <(find "$P" tests \( -name '*.php' -o -name '*.page' \) -print0; printf '%s\0' "$P/scripts/flux-capacitor" "$P/scripts/flux-sampler")
  command -v php8.2 >/dev/null && echo "php 8.2 lint: done" || echo "php8.2 not installed here: 8.2 lint skipped (install it to lint for the oldest supported PHP)"
  return $ok
}
json_valid() {
  local f ok=0
  for f in "$P"/rules/*.json tests/replay/cases/*.json tests/replay/negative/*.json tests/rules/positive.json tests/hosts/*.json tests/hosts/run/*.json tests/sim/vectors.json tests/wear/vectors.json tests/disktalkers/*.json; do
    jq -e . "$f" >/dev/null || { echo "invalid JSON: $f"; ok=1; }
  done
  return $ok
}
rules_match_source() {
  rm -rf "$W/rules"; python3 tools/gen_rules.py "$W/rules" >/dev/null || return 1
  diff -r -x psu-curves.json "$W/rules" "$P/rules" && echo "rules/*.json = tools/gen_rules.py output"
}
sim_port() {
  python3 tests/sim/sim.py test | tail -1 || return 1
  python3 tests/sim/make-vectors.py >"$W/vectors.json" || return 1
  diff -q "$W/vectors.json" tests/sim/vectors.json || { echo "tests/sim/vectors.json is stale"; return 1; }
  php tests/sim-test.php
}
wear_port() {
  python3 -I tests/wear/make-vectors.py >"$W/wear-vectors.json" || return 1
  diff -q "$W/wear-vectors.json" tests/wear/vectors.json || { echo "tests/wear/vectors.json is stale"; return 1; }
  php tests/wear-test.php
}
cli() {
  local out rc
  out=$(php "$P/scripts/flux-capacitor" analyze tests/hosts/example-a.facts.json --text) || return 1
  grep -q 'LIMITING The workload keeps the package awake' <<<"$out" || { echo "example-a text lacks the limiting workload line"; return 1; }
  php "$P/scripts/flux-capacitor" analyze tests/hosts/example-b.facts.json --json | jq -e '.stack.blockers[0].rule == "bios-pkg-limit"' >/dev/null || return 1
  php "$P/scripts/flux-capacitor" analyze tests/replay/cases/P0-01.json >/dev/null || return 1   # a fixture is accepted as input
  echo '{"schema_version":2}' | php "$P/scripts/flux-capacitor" analyze - >/dev/null 2>&1; rc=$?
  [ $rc = 2 ] || { echo "bad schema not refused (rc $rc)"; return 1; }
  echo "cli: text, json, fixture input and bad input behave"
}
scores() {
  local s c
  s=$(php tests/replay/score.php) || return 1; echo "$s" | sed -n '1,6p'
  c=$(php tests/replay/coverage.php) || return 1; echo "$c" | sed -n 1p
  # floors = the scores recorded in STATE.md; a change that lowers them fails the suite
  php tests/replay/score.php --json | jq -e --slurpfile f tests/replay/floor.json \
    '([.rows[] | select(.id | startswith("T-") | not)] as $r | (($r | map(select(.ok)) | length) / ($r | length))) >= $f[0].forum_unweighted' >/dev/null \
    || { echo "forum replay score fell below the floor in tests/replay/floor.json"; return 1; }
  php tests/replay/score.php --json | jq -e '[.negatives[] | select(.ok | not)] | length == 0' >/dev/null || { echo "a negative fixture names a cause"; return 1; }
}
no_writes() {
  # v1 configures nothing: no write to sysfs/procfs/config, no disk or tuning commands anywhere in the package
  local hits
  hits=$(grep -rnE '>\s*/(sys|proc|boot)/|tee\s+/(sys|proc|boot)|\b(setpci|wrmsr|hdparm|smartctl|blkid|sdparm|modprobe|insmod|emcmd|sdspin)\b|nvme (set|get)-feature|ethtool +(-s|--set|-K|-C)|cpupower .*set' --include='*' "$P/scripts" "$P/include" "$P"/*.page \
    | grep -vE '^\S+:[0-9]+:\s*(#|\*|//)|grep -[a-zA-Z]*[qcv]E? |preg_match\(|the APST table is only readable|Tools > System Drivers, find the driver, edit its modprobe options|Unraid keeps the line in /boot/config/modprobe\.d/' || true)
  # the two allowed lines are page prose telling the user where Unraid's own System Drivers page keeps a driver option
  # rules/*.json are data (quotes, regexes, "how to" texts for other tools) and are not executed
  [ -z "$hits" ] && echo "no write or disk command in $P" || { echo "$hits"; return 1; }
}
terms_control() { php tests/terms-test.php --negative; [ $? = 1 ]; }
# controls for the PSU table validation: a mutant that validates by character class only (the 2026.12.07a behaviour) must fail psu-test
psu_control() {
  local m ok=0
  for m in parser form match voltage classrange indicative; do
    rm -rf "$W/psumut-$m"; mkdir -p "$W/psumut-$m"; cp -a "$P/." "$W/psumut-$m/"
    if [ $m = parser ]; then   # the shared parser reports no error: bad pairs vanish silently
      python3 - "$W/psumut-$m/include/Engine.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "public static function parsePsuCurve(string $s): array\n    {\n"
assert k in s; open(p, 'w').write(s.replace(k, k + "        return ['points' => [], 'error' => null];\n", 1))
PY
    elif [ $m = match ]; then   # matching ignores the W suffix handling and the separators: only the exact lower-case text
      python3 - "$W/psumut-$m/include/Engine.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "return [(string)preg_replace('/[^a-z0-9+]/', '', $s), $v];"
assert k in s; open(p, 'w').write(s.replace(k, "return [$s, $v];", 1))
PY
    elif [ $m = voltage ]; then   # the typed voltage is ignored
      python3 - "$W/psumut-$m/include/Engine.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "foreach ([$hint, '230', '115'] as $v) {"
assert k in s; open(p, 'w').write(s.replace(k, "foreach (['230', '115'] as $v) {", 1))
PY
    elif [ $m = classrange ]; then   # a class widens nothing: the lowest and highest curve are not used
      python3 - "$W/psumut-$m/include/Engine.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "if (isset($cv['lo'], $cv['hi'])) {"
assert k in s; open(p, 'w').write(s.replace(k, "if (false) {", 1))
PY
    elif [ $m = indicative ]; then   # the class never says "indicative"
      python3 - "$W/psumut-$m/include/Engine.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "!empty($c['indicative']) ? ' (indicative: fewer than 3)' : ''"
assert k in s; open(p, 'w').write(s.replace(k, "''", 1))
PY
    else   # the form checks the character class only
      python3 - "$W/psumut-$m/include/Page.php" <<'PY' || return 1
import sys; p = sys.argv[1]; s = open(p).read(); k = "$e = FluxEngine::parsePsuCurve($curve)['error'];"
assert k in s; open(p, 'w').write(s.replace(k, "$e = null;", 1))
PY
    fi
    if FC_PSU_ROOT="$W/psumut-$m" php tests/psu-test.php >"$W/psumut-$m.out" 2>&1; then echo "MUTANT $m SURVIVED"; ok=1; else echo "mutant $m caught ($(grep -c '^FAIL' "$W/psumut-$m.out") checks failed)"; fi
  done
  return $ok
}
# controls for the parity labelling: a mutant that labels parity2 as disk29, one that drops the explanation and one that shows the raw
# section name in the table must each be caught by tests/parity-test.php
parity_control() {
  local m ok=0
  for m in disk29 nonote rawname; do
    rm -rf "$W/parmut-$m"; mkdir -p "$W/parmut-$m"; cp -a "$P/." "$W/parmut-$m/"
    python3 - "$W/parmut-$m/include" "$m" <<'PY' || return 1
import sys; d, m = sys.argv[1], sys.argv[2]
def sub(f, a, b):
    s = open(f'{d}/{f}').read(); assert a in s, (f, a); open(f'{d}/{f}', 'w').write(s.replace(a, b, 1))
if m == 'disk29': sub('Engine.php', "return $name === 'parity2' ? 'parity 2' : $name;", "return $name === 'parity2' ? 'disk29' : $name;")
elif m == 'nonote': sub('HistoryView.php', "        if (!$par) return '';", "        return '';")
else: sub('HistoryView.php', "'<tr><td>' . self::h(FluxEngine::diskLabel((string)$d['name'])) . '</td>", "'<tr><td>' . self::h($d['name']) . '</td>")
PY
    if FC_PARITY_ROOT="$W/parmut-$m" php -d short_open_tag=1 tests/parity-test.php >"$W/parmut-$m.out" 2>&1; then echo "MUTANT $m SURVIVED"; ok=1; else echo "mutant $m caught ($(grep -c '^FAIL' "$W/parmut-$m.out") checks failed)"; fi
  done
  return $ok
}
# control for no_writes: the pattern must catch a planted write
no_writes_control() { grep -qE '>\s*/(sys|proc|boot)/' <<<'echo 1 > /sys/bus/pci/devices/x/link/l1_aspm' && echo "control: a planted sysfs write is caught"; }

# the Plugins page and the Settings page read this picture; the store reads icon.png at the repository root
icon_wired() {
  local HERE=. I
  I=$HERE/src/usr/local/emhttp/plugins/unraid-flux-capacitor/images/flux-capacitor.png
  [ -s "$I" ] && grep -q 'icon="flux-capacitor.png"' "$HERE/unraid-flux-capacitor.plg" && grep -q '^Icon="flux-capacitor.png"' "$HERE/src/usr/local/emhttp/plugins/unraid-flux-capacitor/FluxCapacitor.page" && [ -s "$HERE/icon.png" ] && grep -q '/main/icon.png<' "$HERE/plugins/unraid-flux-capacitor.xml" \
    && echo "icon wired into the .plg, the page and the template"
}

step "shell lint" lint_shell
step "php lint (8.x and 8.2)" lint_php
step "JSON files" json_valid
step "rules match their source" rules_match_source
step "sim.py port (vectors from sim.py)" sim_port
step "lspci parser on real captures + collector robustness" bash tests/parser-test.sh
step "rules: positive fires, negatives silent" php tests/rules/rule-test.php
step "example server stacks (metric 3)" php tests/host-stack-test.php
step "collector-run stacks (metric 3)" php tests/run-stack-test.php
step "optional PSU refinement (with, without, wrong-model control)" php tests/psu-test.php
step "PSU table validation, model matching and class fallback: mutants must be caught" psu_control
step "parity disks: labelled from disks.ini, explained once, write method read (example data)" php tests/parity-test.php
step "parity labelling: mutants (parity2 as disk29, no explanation, raw name) must be caught" parity_control
step "page: auto-start, progress, taken line" php tests/page-test.php
step "automatic checks: delay, postpone, give up (fake clock)" bash tests/flux-run-test.sh
step "terms: every term explained where shown" php tests/terms-test.php
step "terms control: stripped buttons must fail" terms_control
step "slots: place, slot map, test move (Intel, AMD, none)" php tests/slot-test.php
step "SATA hot-plug ports with DriveMap names" php tests/sata-ext-test.php
step "text: page links, units, command fixes, verdicts, words" php tests/text-lint-test.php
step "result layout: waterfall, cause table, keyed on rule ids" php tests/layout-test.php
step "spin-down vs wear: model.py port (vectors from model.py)" wear_port
step "background history: 15 days on a fake clock, writes only RAM + flash snapshot" php tests/history-test.php
step "Disk Talkers: who wakes each disk (VM captures: fresh, stale, absent, blocked, malformed, unknown shapes; DriveMap)" php tests/disktalkers-test.php
step "spin-down settings from Unraid (Never, own delays, pools, flash fallback) + Disk Talkers per disk (Woke it / Awake time / Busy with)" php tests/spindown-test.php
step "review findings (2026.12.11c): one check and a control each" php tests/review-test.php
step "review findings: each fix reverted in a copy fails its own check" python3 -I tests/review-mutants.py
step "truth audit (2026-12-11): one check and a control per item" php tests/truth-test.php
step "truth audit: each fix reverted in a copy fails its own check" python3 -I tests/truth-mutants.py
step "a NAS board's own SATA controller (AS6706T): on-board, the maker's update route, no move or replace (2026.12.12b)" php tests/onboard-test.php
step "other devices on the UPS (2026.12.14a): parser, server share, overshoot, closed form, page (example data)" php -d short_open_tag=1 tests/other-devices-test.php
step "who switched ASPM off (2026.12.20a): firmware keeps control vs one root port's setting; worth lines agree; part change only where the readings say so" php tests/aspm-port-test.php
step "who switched ASPM off: each part reverted in a copy must fail the test" python3 -I tests/aspm-port-mutants.py
step "other devices on the UPS: each part reverted in a copy must fail the test" python3 -I tests/other-mutants.py
step "icon wired into the .plg, the page and the template" icon_wired
step "CLI" cli
step "replay score + catalog coverage" scores
step "no write paths" no_writes
step "no-write check can fail" no_writes_control
echo; [ $fails = 0 ] && echo "ALL PASSED" || echo "FAILED: $fails step(s)"
exit $(( fails > 0 ))
