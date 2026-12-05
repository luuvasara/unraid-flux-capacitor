#!/usr/bin/env python3
"""make-vectors.py - print sim.py's worked examples plus a grid of extra cases as JSON (the reference for Econ.php).
sim.py and constants.tsv here are copies of research/power-lens/model/ (2026-12-04); `python3 sim.py test` must pass."""
import json, math, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sim  # noqa: E402

def clean(o):
    if isinstance(o, dict):
        return {k: clean(v) for k, v in o.items()}
    if isinstance(o, (list, tuple)):
        return [clean(v) for v in o]
    if isinstance(o, float) and (math.isinf(o) or math.isnan(o)):
        return "inf" if math.isinf(o) else "nan"
    return o

grid = []
for gap in (10, 20, 31, 45, 52.56, 75, 120, 480, 1440):
    for timer in (15, 30, 60):
        for pi, ps in ((6.64, 1.2), (3.1, 0.3), (3.10, 1.2)):
            grid.append({"args": [gap, timer, pi, ps, 300, 0.2896, 5, 50000, 600000],
                         "out": sim.hdd_pattern(gap, timer, pi, ps, 300, 0.2896, 5, 50000, 600000)})
chains = []
st = sim.PLATFORMS["intel_desktop_modern"]
for blockers, cap in (({"a": "PC2"}, "PC10"), ({"a": "PC2", "b": "PC3"}, "PC10"), ({"a": "PC3", "b": "PC3"}, "PC10"),
                      ({"a": "PC10"}, "PC3"), ({"a": "PC6", "b": "PC8"}, "PC10"), ({}, "PC6"), ({"x": "C0"}, "PC10") if "C0" in st else ({"x": "PC2"}, "PC8")):
    chains.append({"blockers": blockers, "cap": cap, "out": sim.chain(blockers, st, cap)})
print(json.dumps(clean({"examples": sim.examples(verbose=False), "hdd_grid": grid, "chains": chains,
                        "budget_gap_50k_5y": sim.ss_budget_min_gap(50000, 5)}), indent=1, sort_keys=True))
