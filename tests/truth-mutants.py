#!/usr/bin/env python3
"""truth-mutants.py - the mutation check for the 2026.12.11d truth-audit fixes: each mutant reverts one fix in a copy of the
tree (tests/.work/tmut-<ID>) and runs the test that guards it on the copy: tests/truth-test.php (FC_REPO) for the PHP side,
tests/parser-test.sh for the collector. A truth-test mutant is caught when a check tagged with its item ([T5], [M13], ...)
fails; a collector mutant when the parser test fails on the line named in COLLECT. Exit 0 only when every mutant is caught
and the unmutated copy passes both. Run from the repo root with python3 -I."""
import json, os, re, shutil, subprocess, sys

P = "src/usr/local/emhttp/plugins/unraid-flux-capacitor"
W = "tests/.work"
COPY = [P, "tests/truth", "tests/truth-test.php", "tests/hosts", "tests/parser-test.sh", "tests/collector-root", "tests/captures"]
H, E, V = f"{P}/include/History.php", f"{P}/include/Engine.php", f"{P}/include/HistoryView.php"
C = f"{P}/scripts/flux-collect"

# ID -> (item tag the truth test must fail, [(file, the fixed code, the code before the fix)])
TEXT = {
    "T5-gaps": ("T5", [(H, "$out = self::merge(array_merge(self::holes($w[0], $w[1]), $rs), $w[0], $w[1]);", "$out = self::holes($w[0], $w[1]);")]),
    "T5-ups": ("T5", [(H, "foreach ($rs as [$x, $y]) if ((int)$t >= $x && (int)$t < $y) continue 2;", "")]),
    "T5-live": ("T5", [(H, "if ($rs['running']) {", "if (false) {")]),
    "T5-elapsed": ("T5", [(H, "$wall = isset($x[7]) && ctype_digit(trim($x[7])) && (int)trim($x[7]) >= $len ? (int)trim($x[7]) : $len;", "$wall = $len;")]),
    "T5-export": ("T5", [(H, "'holes' => self::merge(array_merge(self::holes($w[0], $w[1]), $rs), $w[0], $w[1])]", "'holes' => self::holes($w[0], $w[1])]")]),
    "T5-note": ("T5", [(V, "if (($s['resync_s'] ?? 0) > 0) {", "if (false) {")]),
    "M10": ("M10", [(H, "if ($s['last_ts'] !== null && intdiv($now, 60) === intdiv((int)$s['last_ts'], 60)) {", "if (false) {")]),
    "T7-template": ("T7", [(f"{P}/rules/50-disks.json", '"seen by {item.source}: {item.seen}"', '"seen by {item.source}: {item.by} ({item.kind}) on {item.disk}, every {item.period_min} min; path {item.path}"', "all")]),
    "T7-share": ("T7", [(E, "if ($path === null || !preg_match('#^/mnt/[^/]+/([^/]+)#', $path, $m)) return null;\n        return $m[1];",
                         "if ($path === null || !preg_match('#^/mnt/[^/]+/([^/]+)#', $path, $m)) return null;\n        return $path;")]),
    "T7-group": ("T7", [(E, "$more = array_map(fn($k, $n) => $n > 1 ? \"$k, $n times\" : $k, array_keys($more), array_values($more));",
                         "$more = array_merge(...array_map(fn($k, $n) => array_fill(0, $n, $k), array_keys($more), array_values($more)));")]),
    "T7-disk": ("T7", [(E, "$disk !== '' && !str_contains($sub, $disk) ? 'on ' . $disk : ''", "''")]),
    "T8-members": ("T8", [(E, "|| (!is_numeric($m['fsSize'] ?? null) && $headOf(", "|| (false && $headOf(")]),
    "T8-longest": ("T8", [(E, "&& ($best === null || strlen($h) > strlen($best))", "&& $best === null")]),
    "T8-awake": ("T8", [(E, "$awake = array_values(array_filter($mem, fn($m) => (string)($m['spundown'] ?? '') !== '1'));", "$awake = $mem;")]),
    "T13-bus": ("T13", [(E, "if ($hit === null) {\n            $have = [];", "if (false) {\n            $have = [];")]),
    "M9": ("M9", [(E, "$row['device'] = implode('; ', $in);\n                $byDev[$j] = $i;", "$row['device'] = implode('; ', $in);\n                $byDev[$j] = $i;\n                break;")]),
    "T13-empty": ("T13", [(f"{P}/include/Page.php", "=== 0 || ($r['kind'] ?? '') === 'kernel' ? 'empty'", "=== 0 ? 'empty'")]),
    "T13-label": ("T13", [(f"{P}/include/Page.php", "(($r['kind'] ?? '') === 'kernel' ? 'kernel slot ' . $r['slot'] : $r['slot'])", "$r['slot']")]),
    "T13-models": ("T13", [(E, "($read ? 'watts of the example drive: '", "(false ? 'watts of the example drive: '")]),
    "T13-kwh": ("T13", [(E, "(FluxEcon::kwhIsDefault() ? FluxEcon::KWH_SOURCE : 'your setting')", "(FluxEcon::kwhIsDefault() ? 'EU average, Eurostat 2026-05-05' : 'your setting')")]),
    "T13-history-model": ("T13", [(H, "$model = self::model($dev);", "$model = trim((string)@file_get_contents(\"$R/sys/block/$dev/device/model\"));")]),
    "M11": ("M11", [(E, "return $v === [] ? 'none' : implode(", "return implode(")]),
    "M12": ("M12", [(E, "if ($k['d']['spinning'] === false && !(is_int($r) && is_int($w) && $r + $w > 0)) {", "if (false) {")]),
    "M12-table": ("M12", [(f"{P}/include/LayoutE.php", "$r['verdict'] === 'standby' ? 'spins down already' : self::eurYear", "self::eurYear")]),
    "M13": ("M13", [(E, "$d['sata_nodrive_count'] = count($nd);", "$d['sata_nodrive_count'] = 0;")]),
    "M13-note": ("M13", [(f"{P}/rules/40-sata.json", "ports {d.sata_nodrive_ports}; a drive the kernel detached: {d.sata_detached}; these are not part of the readings above", "not counted in the readings above; a detached drive that is still in its bay can still draw power")]),
    "M13-wording": ("M13", [(f"{P}/rules/40-sata.json", "If you removed the drive, nothing to do; if not, check its cable and power.", "These drives draw power that is not counted.")]),
}

# ID -> (the parser-test line that must fail, [(file, fixed, old)])
COLLECT = {
    "C-governor": (r"FAIL fixture root: \.cpuidle\.governor", [(C, "[ -n \"$g\" ] || g=$(rd \"$R/sys/devices/system/cpu/cpuidle/current_governor_ro\"); printf '%s' \"$g\"",
                                                                   "printf '%s%s' \"$(rd \"$R/sys/devices/system/cpu/cpuidle/current_governor_ro\")\" \"$g\"")]),
    "C-model": (r"FAIL fixture root: \[\.block\.sde\.model", [(C, "\"$(js \"$(model_of \"$b\")\")\"", "\"$(js \"$(rd \"$b/device/model\" | tr -s ' ' | sed 's/ $//')\")\"")]),
    "C-model-prefix": (r"FAIL fixture root: \[\.block\.sde\.model", [(C, "[ \"${u#\"$m\"}\" != \"$u\" ]", "true")]),
    "C-nodrive-used": (r"FAIL fixture root: \.sata_nodrive", [(C, "case $ATA_USED in *\" $n \"*) continue ;; esac", "")]),
    "C-nodrive-speed": (r"FAIL fixture root: \.sata_nodrive", [(C, "case $spd in ''|'<unknown>') continue ;; esac", "")]),
    "C-nodrive-pmp": (r"FAIL fixture root: \.sata_nodrive", [(C, "case $n in *[!0-9]*|'') continue ;; esac", "")]),
    "C-share": (r"FAIL (fixture root: \[\.unspin|a user folder or file name)", [(C, "(sh == \"\" ? \"null\" : esc(sh))", "esc($7)")]),
}


def copy(mid):
    d = f"{W}/tmut-{mid}"
    shutil.rmtree(d, ignore_errors=True)
    for c in COPY:
        if os.path.isdir(c):
            shutil.copytree(c, f"{d}/{c}", symlinks=True)
        else:
            os.makedirs(os.path.dirname(f"{d}/{c}"), exist_ok=True)
            shutil.copy2(c, f"{d}/{c}")
    return d


def truth(d):
    r = subprocess.run(["php", "tests/truth-test.php"], env=dict(os.environ, FC_REPO=os.path.abspath(d)), capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


def parser(d):
    r = subprocess.run(["bash", f"{d}/tests/parser-test.sh"], capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


def mutate(d, mid, edits):
    for f, new, old, *every in edits:   # "all": the fixed code is repeated (one template in several rules), revert each
        p = f"{d}/{f}"
        s = open(p, encoding="utf-8").read()
        if s.count(new) < 1 or (s.count(new) > 1 and not every):
            print(f"FAIL {mid}: the fixed code is in {f} {s.count(new)} times, not once (the mutant is stale): {new[:80]!r}")
            return False
        open(p, "w", encoding="utf-8").write(s.replace(new, old))
    return True


def main():
    bad = 0
    d = copy("none")
    for name, fn in (("truth-test", truth), ("parser-test", parser)):
        rc, out = fn(d)
        if rc != 0:
            print(f"FAIL the unmutated copy does not pass {name}:\n{out}")
            return 1
    print("ok   control: the unmutated copy passes truth-test and parser-test")
    for mid, (tag, edits) in TEXT.items():
        d = copy(mid)
        if not mutate(d, mid, edits):
            bad += 1
            continue
        rc, out = truth(d)
        hit = [l for l in out.splitlines() if l.startswith(f"FAIL [{tag}]")]
        if rc != 0 and hit:
            print(f"ok   {mid} reverted: {len(hit)} [{tag}] check(s) fail, ex. {hit[0][5:110]}")
        else:
            print(f"FAIL {mid} reverted, but no [{tag}] check failed (rc {rc})" + ("" if rc == 0 else ":\n" + out[-600:]))
            bad += 1
        shutil.rmtree(d, ignore_errors=True)
    for mid, (pat, edits) in COLLECT.items():
        d = copy(mid)
        if not mutate(d, mid, edits):
            bad += 1
            continue
        rc, out = parser(d)
        hit = [l for l in out.splitlines() if re.search(pat, l)]
        if rc != 0 and hit:
            print(f"ok   {mid} reverted: {hit[0][:110]}")
        else:
            print(f"FAIL {mid} reverted, but the parser test did not fail on /{pat}/ (rc {rc})")
            bad += 1
        shutil.rmtree(d, ignore_errors=True)
    shutil.rmtree(f"{W}/tmut-none", ignore_errors=True)
    n = len(TEXT) + len(COLLECT)
    print(f"{'FAILED' if bad else 'OK'}: truth mutants, {n - bad} of {n} caught")
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main())
