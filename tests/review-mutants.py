#!/usr/bin/env python3
"""review-mutants.py - the mutation check for tests/review-test.php: for each review finding fixed in 2026.12.11c, revert
the fix in a copy of the tree (tests/.work/rmut-<ID>) and run review-test.php on the copy (FC_REPO). The mutant is caught
when a check tagged [ID] fails. Exit 0 only when every mutant is caught and the unmutated copy passes.
Run from the repo root with python3 -I."""
import json, os, re, shutil, subprocess, sys

P = "src/usr/local/emhttp/plugins/unraid-flux-capacitor"
W = "tests/.work"
COPY = [P, "tests/vm", "tests/flux-run-test.sh", "tests/replay/tools"]

# text mutants: ID -> [(file, the fixed code, the code before the fix)]
TEXT = {
    "F1": [(f"{P}/include/History.php", "if ($err !== null) {", "if (false) {")],
    "F2": [(f"{P}/include/HistoryView.php", "$same = $seen && $spin !== null && $spin['min'] === (int)$r['delay_min'];", "$same = $seen;")],
    "F3": [(f"{P}/include/History.php", "$end = $s['last_ts'] !== null ? min($now, (int)$s['last_ts'] + 60) : $now;", "$end = $now;")],
    "F4": [(f"{P}/include/History.php", "foreach ($out as [$x, $y]) if ($x < $b && $y > $a) return true;", "")],
    "F5": [(f"{P}/include/Engine.php", "if (is_array($a) && (string)($a['dev'] ?? '') !== '' && $dev !== '' && (string)$a['dev'] !== $dev) {", "if (false) {")],
    "F6": [(f"{P}/include/History.php", "{ fclose($h); return self::msrDd($dev); }", "{ fclose($h); return null; }")],
    "F7": [(f"{P}/include/History.php", "if ($p !== null && ($p['id'] ?? '') !== '' && $d['id'] !== '' && $p['id'] !== $d['id']) {", "if (false) {")],
    "F8": [(f"{P}/include/Engine.php", "$k = $sub . ($at ? ' (' . implode(', ', $at) . ')' : '');", "$k = $sub;")],
    "F12": [(f"{P}/include/Engine.php", "if (is_array($eff['swap'] ?? null) && isset($eff['swap']['requires']) && !$this->evalCond($eff['swap']['requires'], $it)) {", "if (false) {")],
    "F13": [(f"{P}/include/History.php", "'applied' => $rc === 0", "'applied' => true")],
    "F14": [("tests/flux-run-test.sh", 'W=$(mktemp -d "${TMPDIR:-/tmp}/fc-run-test.XXXXXX") || { echo "FAIL mktemp: no work dir"; exit 2; }\n[ -n "$W" ] && [ -d "$W" ] || { echo "FAIL mktemp gave no directory"; exit 2; }\n',
             'W=$(mktemp -d "${TMPDIR:-/tmp}/fc-run-test.XXXXXX")\n')],
    "F15": [("tests/vm/vm-history.sh", 'OUT=$PWD/tests/.work/vm-history\n', 'OUT=$PWD/tests/.work/vm-history; rm -rf "$OUT"; mkdir -p "$OUT"\n')],
    "F16": [("tests/vm/vm-test.sh", "exit $((FAILS > 0))", "exit 0")],
    "U2": [(f"{P}/assets/flux.css", ".fc table.fe-t tr:not(.fe-det) > td:first-child { display: none; }", ".fc table.fe-t td:first-child { display: none; }")],
    "U4": [(f"{P}/include/Render.php", " . self::noteTail($g, fn($r) => 'Risk: ' . $r);", ";")],
    "U5": [(f"{P}/include/Render.php", "$o[] = '      Compared: ' . $f['verdict'];", "")],
    "U6": [(f"{P}/include/HistoryView.php", "if (isset($counted[$rec])) continue;", "")],
    "U7": [(f"{P}/include/Engine.php", "if (!preg_match('/^(\\d+(?:\\.\\d+)?):(\\d+(?:\\.\\d+)?)(%?)$/', $tok, $m)) {\n", "if (!preg_match('/^(\\d+(?:\\.\\d+)?):(\\d+(?:\\.\\d+)?)(%?)$/', $tok, $m)) { continue;\n")],
    "U8": [(f"{P}/include/Engine.php", "preg_replace('/^0000:(?=[0-9a-f]{2}:)/i', '', trim($b))", "preg_replace('/^[0-9a-f]{4}:(?=[0-9a-f]{2}:)/i', '', trim($b))")],
    "U9": [(f"{P}/include/History.php", "if ($r !== null && (int)$r[0] !== $lastStart)", "if ($r !== null)")],
    "U10": [(f"{P}/include/History.php", "if (@file_put_contents(\"$f.tmp\", $t) !== strlen($t) || !@rename(\"$f.tmp\", $f)) {", "if (@file_put_contents($f, $t) !== strlen($t)) {")],
    "U15": [(f"{P}/include/Page.php", "=== '') return time() - $t < 60;", "=== '') return true;")],
    "U18": [(f"{P}/include/Wear.php", "if ($prevWin && $prevW < $hi && !$win($hi)) {", "if (false) {")],
    "U19": [(f"{P}/include/Wear.php", "if ($days <= 0) {", "if (false) {")],
    "U24": [(f"{P}/scripts/flux-sampler", "event/stopping", "event/stop")],
    "U25": [("tests/replay/tools/from-collect.py", '"driver": drv0 if m.group(1) == "eth0" else None', '"driver": drv0')],
    "U27": [("tests/vm/fc-shot.js", "const reloaded=p.waitForEvent('framenavigated',{predicate:f=>f===p.mainFrame(),timeout:90000});\n  await p.click('#fc-run');",
             "await p.click('#fc-run');\n  const reloaded=p.waitForEvent('framenavigated',{predicate:f=>f===p.mainFrame(),timeout:90000});")],
    "U28": [("tests/vm/vm-test.sh", "T_INSTALL", "T_X")],
}


def drop_when(r):   # F9: every fix listed whatever the cause
    for x in r["fix_via"]:
        x.pop("when", None)


def f10(r):
    r["fix_via"][0]["how"] = "remove the pool and unplug the drives"
    r["risk"] = "recoverable"


def f11(r):
    r["condition"] = {"fact": "item.by", "op": "re", "value": "btrfs|monitor"}


def strip_cond(pred):   # remove the condition parts pred() matches, anywhere in the tree
    def walk(c):
        if isinstance(c, dict):
            return {k: (walk(v) if k != "all" else [walk(x) for x in v if not pred(x)]) for k, v in c.items()}
        if isinstance(c, list):
            return [walk(x) for x in c]
        return c
    return lambda r: r.update(condition=walk(r["condition"]))


def u20(r):
    for x in r["fix_via"]:
        x["how"] = x["how"].replace("with internal drives that stay in place (not a swap bay you use)", "with internal drives")


RULE = {   # ID -> (rule id, change)
    "F9": ("system-share-array", drop_when),
    "F10": ("empty-pool", f10),
    "F11": ("waker-btrfs-monitor", f11),
    "U12": ("igc-link-up", strip_cond(lambda x: x == {"not": {"fact": "item.d.link_down", "op": "truthy"}})),
    "U13": ("realtek-l1-off", strip_cond(lambda x: x == {"fact": "item.d.aspm_state", "op": "eq", "value": "l1_off"})),
    "U14": ("forced-aspm-risk", strip_cond(lambda x: x == {"fact": "item.d.aer_logged", "op": "truthy"})),
    "U20": ("sata-lpm-hotplug", u20),
}


def copy(mid):
    d = f"{W}/rmut-{mid}"
    shutil.rmtree(d, ignore_errors=True)
    for c in COPY:
        if os.path.isdir(c):
            shutil.copytree(c, f"{d}/{c}", symlinks=True)
        else:
            os.makedirs(os.path.dirname(f"{d}/{c}"), exist_ok=True)
            shutil.copy2(c, f"{d}/{c}")
    return d


def run(d):
    r = subprocess.run(["php", "tests/review-test.php"], env=dict(os.environ, FC_REPO=os.path.abspath(d)), capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


def main():
    bad = 0
    d = copy("none")
    rc, out = run(d)
    if rc != 0:
        print(f"FAIL the unmutated copy does not pass:\n{out}")
        return 1
    print("ok   control: the unmutated copy passes")
    for mid in sorted(set(TEXT) | set(RULE), key=lambda k: (k[0], int(k[1:]))):
        d = copy(mid)
        if mid in TEXT:
            for f, new, old in TEXT[mid]:
                p = f"{d}/{f}"
                s = open(p, encoding="utf-8").read()
                if s.count(new) < 1:
                    print(f"FAIL {mid}: the fixed code is not in {f} (the mutant is stale): {new[:80]!r}")
                    bad += 1
                    break
                open(p, "w", encoding="utf-8").write(s.replace(new, old))
            else:
                pass
        if mid in RULE:
            rid, fn = RULE[mid]
            hit = False
            for f in sorted(os.listdir(f"{d}/{P}/rules")):
                p = f"{d}/{P}/rules/{f}"
                j = json.load(open(p, encoding="utf-8"))
                if not isinstance(j, list):
                    continue
                for r in j:
                    if r.get("id") == rid:
                        before = json.dumps(r, sort_keys=True)
                        fn(r)
                        hit = json.dumps(r, sort_keys=True) != before
                        json.dump(j, open(p, "w", encoding="utf-8"), indent=1)
            if not hit:
                print(f"FAIL {mid}: rule {rid} not found or not changed (the mutant is stale)")
                bad += 1
                continue
        rc, out = run(d)
        tagged = [l for l in out.splitlines() if l.startswith(f"FAIL [{mid}]")]
        other = sorted({m for m in re.findall(r"^FAIL \[([A-Z]\d+)\]", out, re.M)} - {mid})
        if rc != 0 and tagged:
            print(f"ok   {mid} reverted: {len(tagged)} [{mid}] check(s) fail" + (f" (also {', '.join(other)})" if other else ""))
        else:
            print(f"FAIL {mid} reverted, but no [{mid}] check failed (rc {rc})" + (f"; failed: {', '.join(other)}" if other else ""))
            bad += 1
        shutil.rmtree(d, ignore_errors=True)
    shutil.rmtree(f"{W}/rmut-none", ignore_errors=True)
    print(f"review mutants: {len(set(TEXT) | set(RULE))}, {bad} not caught")
    return 1 if bad else 0


sys.exit(main())
