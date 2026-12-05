#!/usr/bin/env python3
"""make-vectors.py - the reference for include/Wear.php: model.py's spin-down vs wear functions on a grid, as JSON.
model.py here is a copy of research/power-lens/spin-vs-wear/ (commit a729976, 2026-12-05), whose `python3 -I model.py test`
passes there ("OK: 0 failure(s)"). drives.tsv holds the datasheet power of six drives with prices set to capacity x 45.5 per
TB, the plugin's example default. Only the functions the plugin ports are called."""
import json, math, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import model  # noqa: E402


def clean(o):
    if isinstance(o, dict):
        return {k: clean(v) for k, v in o.items()}
    if isinstance(o, (list, tuple)):
        return [clean(v) for v in o]
    if isinstance(o, float):
        if math.isinf(o):
            return "inf"
        return round(o, 9)
    return o


drives = model.load_drives(os.path.join(os.path.dirname(os.path.abspath(__file__)), "drives.tsv"))
P = model.DEFAULT_P
out = {"gaps": [], "energy": [], "wear": [], "break_even": [], "per_wake": []}
# gaps from accesses: none, one, bursts, out-of-window accesses
for acc, ws, we in (([], 0, 86400), ([3600], 0, 86400), ([60, 120, 180, 7200, 7260, 50000], 0, 86400),
                    ([-5, 10, 90000], 0, 86400), ([600 * i for i in range(1, 100)], 0, 86400 * 2)):
    out["gaps"].append({"accesses": acc, "window_start": ws, "window_end": we, "out": clean(model.gaps_from_accesses(acc, ws, we))})
# energy and wakes for gap sets x timers x drives
for gs in ({"window_days": 1, "gaps_min": [1, 1, 1, 30, 240, 600], "tail_min": 100},
           {"window_days": 14, "gaps_min": [1440 / 3] * 42, "tail_min": 0},
           {"window_days": 2, "gaps_min": [], "tail_min": 2880}):
    for t in (15, 30, 60, 240):
        for k in ("wdredplus4", "ironwolfpro24"):
            d = drives[k]
            out["energy"].append({"g": gs, "timer": t, "drive": k,
                                  "out": clean(model.energy_and_wakes(gs, t, d["p_idle_w"], d["p_standby_w"], d["spinup_extra_j"]))})
# wear cost per year
for sc in ("a_linear_lu", "b_idema", "c_none"):
    for k, d in drives.items():
        for w in (0, 365, 3650, 36500):
            out["wear"].append({"scenario": sc, "drive": k, "wakes_per_year": w, "out": clean(model.wear_cost_per_year(sc, w, d, P))})
# break-even wakes/day and per-wake standby
for k, d in drives.items():
    for t in (15.0, 60.0):
        for pk in (0.16, 0.2896):
            for sc in ("a_linear_lu", "b_idema", "c_none"):
                out["break_even"].append({"drive": k, "timer": t, "price": pk, "scenario": sc,
                                          "out": clean(model.break_even_wakes_per_day(d, t, pk, sc, P))})
            for sc in ("a_linear_lu", "b_idema", "c_none"):
                out["per_wake"].append({"drive": k, "price": pk, "scenario": sc,
                                        "out": clean(model.per_wake_break_even_standby_min(d, pk, model.cost_per_wake(sc, d, P)))})
out["drives"] = clean(drives)
print(json.dumps(out, indent=1, sort_keys=True))
