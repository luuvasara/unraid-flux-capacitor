#!/usr/bin/env python3
"""aspm-port-mutants.py - the mutation check for tests/aspm-port-test.php (2026.12.20a: who switched ASPM off). Each mutant
reverts one part of the change in a copy of the repo's plugin tree (tests/.work/amut-<ID>/src/...) and runs the test on the
copy (FC_REPO). The mutant is caught when the test fails. Exit 0 only when every mutant is caught and the unmutated copy
passes. Run from the repo root with python3 -I."""
import json, os, shutil, subprocess, sys

P = "src/usr/local/emhttp/plugins/unraid-flux-capacitor"
W = "tests/.work"
E, L, R = f"{P}/include/Engine.php", f"{P}/include/LayoutE.php", f"{P}/rules/30-pcie.json"


def rule(rid, change):
    """a mutant of one rule in the generated JSON"""
    def f(text):
        rules = json.loads(text)
        hit = [r for r in rules if r["id"] == rid]
        assert len(hit) == 1, rid
        change(hit[0])
        return json.dumps(rules, indent=1)
    return f


def drop_port_split(r):   # the rule no longer steps aside for "device offers L1, port reports none"
    before = len(r["condition"]["all"])
    r["condition"]["all"] = [c for c in r["condition"]["all"] if "item.d.parent_no_l1" not in json.dumps(c)]
    assert len(r["condition"]["all"]) == before - 1


def states_back(r):       # the hardware rule covers "offers L1, link off" again
    c = [x for x in r["condition"]["all"] if x.get("fact") == "item.d.aspm_state"]
    assert len(c) == 1 and c[0]["value"] == ["no_l1_hw"]
    c[0]["value"] = ["no_l1_hw", "l1_off"]


def hw_fix(r):
    r["fix_via"] = [{"tool": "hardware", "how": "physical change; no software setting does this"}]


# ID -> (what it reverts, file, the code as fixed | a function on the file text, the code of the mutant)
MUT = {
    "ports-as-withheld": ("root ports without ASPM count as the firmware keeping control (F1)", E,
                          "$d['firmware_owns_aspm'] = $fadt || $d['os_no_aspm_control'];", "$d['firmware_owns_aspm'] = $fadt || $d['bios_hides_aspm'] || $d['os_no_aspm_control'];"),
    "line-unread": ("the kernel's \"OS doesn't have ASPM control\" line in the kept boot lines is not read (F1 control)", E,
                    "|| (bool)preg_grep(\"/OS doesn't have ASPM control/\", $fwLines);", ";"),
    "control-always-os": ("control is called \"os\" without the _OSC grant (F1)", E, "(($fw['os_controls_pcie'] ?? null) === true ? 'os' : 'unread')", "'os'"),
    "floor-counted": ("a finding with nothing left is counted among \"fixing all N together\" (F2)", E, "if ($floor && empty($b['nothing_left'])) {", "$tied = count($same);\n                if (false) {"),
    "saves-now": ("Saves now ignores a shared floor (F2)", L, "if (!empty($f['worth']['floor_shared'])) {", "if (false) {"),
    "onboard-nothing-left": ("the on-board controller behind a port without ASPM is \"nothing to do\" again (F2)", R, rule("sata-onboard-no-l1-current", drop_port_split), None),
    "nvme-hw-states": ("the NVMe hardware rule covers \"offers L1, link off\" again (F3)", R, rule("nvme-no-l1", states_back), None),
    "nvme-port-hw-fix": ("the NVMe port finding offers only a part change (F3)", R, rule("nvme-port-aspm-off", hw_fix), None),
    "switch-as-root": ("a switch port above the device is treated as its root port (review)", E, "$viaRoot = $pbdf === null || $pbdf === $root;", "$viaRoot = true;"),
    "root-flag": ("every port above a device counts as a root port for the fix (review)", E, "$x['d']['parent_is_root'] = $pbdf !== null && $pbdf === $root;", "$x['d']['parent_is_root'] = true;"),
    "cap-unread-offers": ("a LnkCap that was not read is called \"offers L1\" (review)", E, "$x['d']['l1_offer_note'] = $l1cap === true ?", "$x['d']['l1_offer_note'] = true ?"),
    "no-array-step": ("the on-board fix has no array step (review)", R, rule("sata-onboard-port-aspm-off", lambda r: r["fix_via"][0].update(how=r["fix_via"][0]["how"].replace("first set Settings > Disk Settings > Enable auto start to No, so the array stays stopped after the reboot. Then, ", ""))), None),
    "nvme-l1-off-hw-fix": ("\"both ends offer L1\" offers only a part change (F3)", R, rule("nvme-l1-off", hw_fix), None),
}


def run(root: str) -> tuple:
    env = dict(os.environ, FC_REPO=os.path.abspath(root))
    p = subprocess.run(["php", "tests/aspm-port-test.php"], env=env, capture_output=True, text=True)
    return p.returncode, p.stdout + p.stderr


def copy(name: str) -> str:
    d = f"{W}/amut-{os.getpid()}-{name}"   # per run: two runs at once keep their own copies
    shutil.rmtree(d, ignore_errors=True)
    shutil.copytree(P, f"{d}/{P}")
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
        p = f"{d}/{f}"
        s = open(p, encoding="utf-8").read()
        if callable(fixed):
            new = fixed(s)
        elif s.count(fixed) != 1:
            print(f"FAIL {mid}: the fixed code is not found once in {f} (the mutant is stale)")
            bad += 1
            continue
        else:
            new = s.replace(fixed, mutant, 1)
        open(p, "w", encoding="utf-8").write(new)
        rc, out = run(d)
        fails = [l[5:] for l in out.splitlines() if l.startswith("FAIL ")]
        if rc == 1 and fails:
            print(f"ok   {mid} ({what}): caught, {len(fails)} check(s) fail, first: {fails[0][:110]}")
        elif rc != 0:   # a crash is not a caught mutant: the test did not judge it
            print(f"FAIL {mid} ({what}): the test did not run to its end, rc {rc}: {out.strip()[-200:]}")
            bad += 1
        else:
            print(f"FAIL {mid} ({what}): SURVIVED")
            bad += 1
        shutil.rmtree(d, ignore_errors=True)
    print(f"aspm-port mutants: {len(MUT)}, {bad} not caught")
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main())
