#!/usr/bin/env python3
"""other-mutants.py - the mutation check for tests/other-devices-test.php (2026.12.14a, Other devices on the UPS): each
mutant reverts one part of the change in a copy of the plugin tree (tests/.work/omut-<ID>) and runs the test on the copy
(FC_OTHER_ROOT). The mutant is caught when the test fails. Exit 0 only when every mutant is caught and the unmutated copy
passes. Run from the repo root with python3 -I."""
import os, shutil, subprocess, sys

P = "src/usr/local/emhttp/plugins/unraid-flux-capacitor"
W = "tests/.work"
E, G, L, R = f"{P}/include/Engine.php", f"{P}/include/Page.php", f"{P}/include/LayoutE.php", f"{P}/include/Render.php"
# ID -> (what it reverts, file, the code as fixed, the code of the mutant)
MUT = {
    "nosubtract": ("the server share is the whole reading", E, "$sw = $wall !== null ? max(0.0, $wall - $otherW) : null;", "$sw = $wall;"),
    "psu-from-total": ("the PSU loss uses the UPS total", E, "$d['psu_loss_lo'] = $sw !== null ? $sw * 0.13 : null;", "$d['psu_loss_lo'] = $wall !== null ? $wall * 0.13 : null;"),
    "silent-zero": ("an overshoot is clamped to 0 without a word", E, "if ($other !== [] && $restHi < 0) {", "if (false) {"),
    "no-parts": ("the declared devices get no rows", E, "$parts = array_merge($declared, $parts);", "$parts = $parts;"),
    "wallmeter": ("the entries come off a wall-meter total too", E, "$fromUps = $wall !== null && !is_numeric($f['wall']['watts'] ?? null);", "$fromUps = $wall !== null;"),
    "max-w": ("no upper bound on the watts", E, "if ((float)$w > self::OTHER_MAX_W) {", "if (false) {"),
    "name-chars": ("any character in a name", E, "'/^[\\p{L}\\p{N} ,.()+\\/&#-]{1,'", "'/^.{1,'"),
    "join-sep": ("a name may carry the separators", E, "if (str_contains($a, '|') || str_contains($a, '=')) {", "if (false) {"),
    "outlets": ("metered outlet groups are not read", E, "$d['ups_outlets'] = is_array($u) ?", "$d['ups_outlets'] = false ?"),
    "applies": ("a wall-meter total with nothing saved opens the form (CodeRabbit 14a)", E, "$d['ups_other_applies'] = $fromUps;", "$d['ups_other_applies'] = $wall !== null;"),
    "never-closed": ("the form is never closed", G, "        if ($derived === null) return 'No check result yet.", "        return null;\n        if ($derived === null) return 'No check result yet."),
    "no-live": ("the saved setting waits for the next check", G, "$facts['ups_other'] = (string)FluxHistory::cfg('UPS_OTHER', '');", ";"),
    # the declared name's escaping in LayoutE is not a mutant: the parser refuses < > " ' and the glossary pass re-serializes
    # the page through DOMDocument, so a raw & still reaches the browser as &amp; (equivalent mutant, checked 2026-12-14)
    "exceeds": ("more declared than the UPS reads is treated as a plain overshoot", E, "$d['ups_other_exceeds'] = $other !== [] && $range !== null && $otherW > (float)$range[1];", "$d['ups_other_exceeds'] = false;"),
    "answer-total": ("the answer line gives the UPS total as the server", L, "'This server draws about <b>' . self::h(round((float)$r['server_w']))", "'This server draws about <b>' . self::h(round((float)$r['wall_w']))"),
    "no-est-label": ("the declared rows are not marked as estimates", L, "$chips = '<span class=\"fe-chip fe-chip-est\">Your estimate, not measured</span>';", "$chips = '';"),
    "text-one-line": ("the text output folds the facts into one line", R, "$l[] = sprintf('Other devices on the UPS, declared by you: %s W (your estimate, not a measurement).', FluxEngine::wNum((float)$r['other_w']));", ""),
}


def run(root: str) -> tuple:
    env = dict(os.environ, FC_OTHER_ROOT=os.path.abspath(root))
    p = subprocess.run(["php", "-d", "short_open_tag=1", "tests/other-devices-test.php"], env=env, capture_output=True, text=True)
    return p.returncode, p.stdout + p.stderr


def copy(name: str) -> str:
    d = f"{W}/omut-{name}"
    shutil.rmtree(d, ignore_errors=True)
    shutil.copytree(P, d)
    return d


def main() -> int:
    os.makedirs(W, exist_ok=True)
    bad = 0
    d = copy("none")
    rc, out = run(d)
    if rc == 0:
        print("ok   the unmutated copy passes")
    else:
        print("FAIL the unmutated copy fails:\n" + out[-800:])
        bad += 1
    shutil.rmtree(d, ignore_errors=True)
    for mid, (what, f, fixed, mutant) in MUT.items():
        d = copy(mid)
        p = d + f[len(P):]
        s = open(p, encoding="utf-8").read()
        if s.count(fixed) != 1:
            print(f"FAIL {mid}: the fixed code is not found once in {f} (the mutant is stale)")
            bad += 1
            continue
        open(p, "w", encoding="utf-8").write(s.replace(fixed, mutant, 1))
        rc, out = run(d)
        fails = [l[5:] for l in out.splitlines() if l.startswith("FAIL ")]
        if rc != 0:
            print(f"ok   {mid} ({what}): caught, {len(fails)} check(s) fail" + (f", first: {fails[0][:110]}" if fails else f", rc {rc}: {out.strip()[-160:]}"))
        else:
            print(f"FAIL {mid} ({what}): SURVIVED")
            bad += 1
        shutil.rmtree(d, ignore_errors=True)
    print(f"other-devices mutants: {len(MUT)}, {bad} not caught")
    return 1 if bad else 0


sys.exit(main())
