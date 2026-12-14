#!/usr/bin/env python3
"""Power Lens scoring calculator (research prototype) + spin-down vs wear model.

Written: 2026-12-04 (sim.py). Copied and extended as spin-vs-wear/model.py: 2026-12-05.
The spin-vs-wear part (section "Spin-down vs wear, in money") reads drive profiles
from drives.tsv and access gaps from a JSON file (format: see load_gaps()).
  python3 model.py wear-table                 # break-even table for REPORT.md
  python3 model.py gaps --file sample.json --drive ironwolfpro24 --timer 30
  python3 model.py test                       # all sim.py tests + spin-vs-wear tests
Companion to scoring-model.md and constants.tsv in the same directory.
Every default below is a row in constants.tsv; `python3 sim.py test` checks
that the two agree, runs the worked examples as assertions, and runs the
negative controls (cases that must yield zero saving / zero cycles).

Usage:
  python3 sim.py examples        # print the worked examples from scoring-model.md
  python3 sim.py test            # assertions + negative controls (exit 1 on failure)
  python3 sim.py hdd --gap 45 --timer 30 [--p-idle 6.64 --p-standby 1.2 --spinup-j 300
                     --price 0.29 --years 5 --ss-rating 50000 --lu-rating 600000]
  python3 sim.py chain --blockers "hba:PC2,nic:PC3" --platform intel_desktop_modern

Standard library only (Unraid ships Python 3 only via plugins; keep it portable).
"""
from __future__ import annotations

import argparse
import csv
import math
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))

# ----------------------------------------------------------------------------
# Defaults. Each key is a `name` row in constants.tsv (checked by `test`).
# ----------------------------------------------------------------------------
C = {
    # HDD, Seagate IronWolf Pro 24-32TB product manual 207967700 Rev B (May 2025)
    "hdd_ironwolfpro24_idle_a_w": 6.64,
    "hdd_ironwolfpro24_idle_b_w": 4.08,
    "hdd_ironwolfpro24_idle_c_w": 3.10,
    "hdd_ironwolfpro24_standby_w": 1.20,
    "hdd_ironwolfpro24_standby_to_ready_s": 30.0,
    "hdd_ironwolfpro24_start_12v_peak_a": 2.01,
    "hdd_ironwolfpro24_start_5v_peak_a": 0.853,
    # WD Red Plus 4TB (WD40EFPX) product brief March 2025
    "hdd_wdredplus4_idle_w": 3.1,
    "hdd_wdredplus4_standby_w": 0.3,
    # Ultrastar DC HC570 22TB (WD white paper Oct 2023)
    "hdd_hc570_idle_a_w": 5.7,
    "hdd_hc570_standby_z_w": 1.3,
    "hdd_hc570_standby_exit_s": 15.0,
    # Ratings
    "hdd_lu_rating_nas": 600000,
    "hdd_lu_rating_desktop": 300000,
    "hdd_ss_rating_typical": 50000,
    # Spin-up energy (extra joules over staying idle for the same seconds)
    "hdd_spinup_extra_j_measured_2008": 37.0,
    "hdd_spinup_extra_j_default": 300.0,
    "hdd_spinup_extra_j_upper": 640.0,
    # PSU, Corsair RM750 (Tom's Hardware review, 20-80 W tests, 115 V)
    "psu_rm750_eff_19_5w": 0.80103,
    "psu_rm750_eff_40w": 0.85039,
    "psu_rm750_eff_59w": 0.86615,
    "psu_rm750_eff_80w": 0.86791,
    "psu_rm750x_eff_20w_claimed": 0.67,
    # HBA
    "hba_lsi9300_8i_nominal_w": 13.0,
    # Price
    "price_eur_kwh_eu_2025s2": 0.2896,
    # NVMe (Linux nvme core defaults)
    "nvme_default_ps_max_latency_us": 100000,
}

# Package C-state order (deeper = higher index). "C0" = never idles.
PKG_ORDER = ["C0", "PC2", "PC3", "PC6", "PC7", "PC8", "PC9", "PC10"]

# Wall-power at each deepest-reachable package state for one example machine
# class. THESE ARE ONE MEASURED MACHINE'S NUMBERS, NOT A LAW: the plugin must
# measure its own machine (or let the user enter wall-meter readings). Values
# are filled from prior-art/excerpts/community-cstate-watts.tsv; see
# scoring-model.md section 3 for the source row of each.
PLATFORMS = {
    # Intel 12th-14th gen desktop, near-empty box. PC8 = 9.5 W (Gadient-class
    # builds 7-9.5 W); PC2 = PC8 + 12.5 (Gadient: "roughly 12-14w extra ... in C2
    # instead of ~C8"); PC3 = PC8 + 8.5 (Dan: "about 7-9 watts more draw than
    # c8"); PC6 = PC8 + 0.6 (LinuxLover755: "between c6 and c8 difference is
    # about 0.6w"); PC10 = PC8 (no same-machine C8->C10 saving found; one
    # counter-example where C10 cost MORE). All INFERENCE assembled from
    # different machines -- an example, not a constant.
    "intel_desktop_modern": {"PC2": 22.0, "PC3": 18.0, "PC6": 10.1, "PC8": 9.5, "PC10": 9.5},
}


# ----------------------------------------------------------------------------
# HDD spin-down economics
# ----------------------------------------------------------------------------
def spinup_break_even_s(p_idle_w: float, p_standby_w: float, e_extra_j: float) -> float:
    """Seconds of standby needed to pay back one spin-up's extra energy."""
    dp = p_idle_w - p_standby_w
    if dp <= 0:
        return math.inf
    return e_extra_j / dp


def hdd_cycle(gap_min: float, timer_min: float, p_idle_w: float, p_standby_w: float,
              e_extra_j: float) -> dict:
    """One access gap: last access at t=0, next access at t=gap.

    The drive spins down at t=timer if gap > timer. Returns the energy saved
    (Wh, positive = spin-down saved energy) relative to never spinning down.
    """
    if gap_min <= timer_min:
        return {"spun_down": False, "standby_min": 0.0, "saved_wh": 0.0}
    standby_min = gap_min - timer_min
    saved_wh = (p_idle_w - p_standby_w) * standby_min / 60.0 - e_extra_j / 3600.0
    return {"spun_down": True, "standby_min": standby_min, "saved_wh": saved_wh}


def hdd_pattern(gap_min: float, timer_min: float, p_idle_w: float, p_standby_w: float,
                e_extra_j: float, price_kwh: float, years: float,
                ss_rating: float, lu_rating: float, drives: int = 1) -> dict:
    """A repeating access gap (worst case: the waker is periodic)."""
    cyc = hdd_cycle(gap_min, timer_min, p_idle_w, p_standby_w, e_extra_j)
    gaps_per_day = 1440.0 / gap_min
    spins_per_day = gaps_per_day if cyc["spun_down"] else 0.0
    kwh_day = cyc["saved_wh"] * gaps_per_day / 1000.0 if cyc["spun_down"] else 0.0
    kwh_year = kwh_day * 365.0
    spins_year = spins_per_day * 365.0
    out = {
        "spun_down": cyc["spun_down"],
        "standby_fraction": (cyc["standby_min"] / gap_min) if cyc["spun_down"] else 0.0,
        "spins_per_day": spins_per_day,
        "spins_per_year": spins_year,
        "kwh_per_day": kwh_day * drives,
        "kwh_per_year": kwh_year * drives,
        "money_per_year": kwh_year * price_kwh * drives,
        "ss_rating_used_pct": 100.0 * spins_year * years / ss_rating if ss_rating else math.nan,
        "lu_rating_used_pct": 100.0 * spins_year * years / lu_rating if lu_rating else math.nan,
        "years_to_ss_rating": (ss_rating / spins_year) if spins_year else math.inf,
        "break_even_standby_s": spinup_break_even_s(p_idle_w, p_standby_w, e_extra_j),
    }
    return out


def ss_budget_min_gap(ss_rating: float, years: float) -> float:
    """Shortest periodic gap (minutes) that stays inside a start/stop rating over `years`."""
    per_day = ss_rating / (years * 365.0)
    return 1440.0 / per_day


# ----------------------------------------------------------------------------
# Package C-state chain (non-additive blockers)
# ----------------------------------------------------------------------------
def _idx(state: str) -> int:
    return PKG_ORDER.index(state)


def _power_at(state_w: dict, state: str) -> float:
    """Power at `state`; a state not measured falls back to the nearest
    shallower measured state (conservative: never invents a saving)."""
    i = _idx(state)
    while i >= 0:
        s = PKG_ORDER[i]
        if s in state_w:
            return state_w[s]
        i -= 1
    raise ValueError(f"no measured power at or above {state}")


def chain(blockers: dict, state_w: dict, platform_cap: str = "PC10") -> dict:
    """blockers: name -> deepest package state that blocker still allows.

    The reachable state is the shallowest cap (min over blockers and the
    platform cap). Fixing one blocker helps only if it is the strict minimum.
    Returns current state, power, per-blocker marginal saving, and the fix-set
    needed for each deeper state.
    """
    caps = dict(blockers)
    caps["_platform"] = platform_cap

    def reach(cs: dict) -> str:
        return min(cs.values(), key=_idx)

    now = reach(caps)
    p_now = _power_at(state_w, now)
    marginal = {}
    for name in blockers:
        rest = {k: v for k, v in caps.items() if k != name}
        s = reach(rest)
        marginal[name] = {"reach_if_fixed_alone": s,
                          "saving_w": round(p_now - _power_at(state_w, s), 3)}
    ladder = []
    for target in PKG_ORDER[_idx(now) + 1: _idx(platform_cap) + 1]:
        if target not in state_w:
            continue
        need = sorted(n for n, cap in blockers.items() if _idx(cap) < _idx(target))
        ladder.append({"target": target, "fix_set": need,
                       "saving_w": round(p_now - _power_at(state_w, target), 3)})
    return {"state": now, "power_w": p_now, "marginal": marginal, "ladder": ladder}


# ----------------------------------------------------------------------------
# PSU and payback
# ----------------------------------------------------------------------------
def wall_w(dc_w: float, eff_points: list[tuple[float, float]]) -> float:
    """AC wall power for a DC load, linear interpolation of measured efficiency."""
    pts = sorted(eff_points)
    if dc_w <= pts[0][0]:
        eff = pts[0][1]  # below lowest test point: hold (optimistic, flagged in model)
    elif dc_w >= pts[-1][0]:
        eff = pts[-1][1]
    else:
        for (x0, e0), (x1, e1) in zip(pts, pts[1:]):
            if x0 <= dc_w <= x1:
                eff = e0 + (e1 - e0) * (dc_w - x0) / (x1 - x0)
                break
    return dc_w / eff


def annual(w: float, price_kwh: float) -> tuple[float, float]:
    kwh = w * 8760.0 / 1000.0
    return kwh, kwh * price_kwh


def payback_years(cost: float, saving_w: float, price_kwh: float) -> float:
    _, money = annual(saving_w, price_kwh)
    return cost / money if money > 0 else math.inf


# ----------------------------------------------------------------------------
# Priority score (see scoring-model.md section 6)
# ----------------------------------------------------------------------------
# The plugin (v1) applies nothing: each effort class names WHERE the user makes
# the change with an existing tool (scoring-model.md section 6).
EFFORT = {
    "unraid_setting": 1.0,        # webGUI setting, e.g. Settings > Disk Settings spin-down delay
    "existing_plugin": 1.5,       # Tips and Tweaks / autotweak / Dynamix plugin toggle
    "boot_param_or_go": 2.0,      # syslinux append (pcie_aspm=, nvme_core.*) or /boot/config/go line
    "bios_change": 3.0,           # firmware setup: ASPM, C-states, onboard device off
    "hardware_swap": 5.0,         # card / PSU / slot move (plus purchase cost)
}
RISK = {"none": 0.0, "recoverable": 0.15, "link_or_device_drop": 0.4, "data_path": 0.7}


def priority(saving_w: float, price_kwh: float, p_applies: float, effort: str,
             risk: str, cost: float = 0.0, horizon_years: float = 5.0) -> dict:
    """Expected net value over the horizon, discounted by effort and risk.

    value = (P(success) * annual money * horizon - cost) * (1 - risk)
    score = value / effort_weight
    """
    _, money = annual(saving_w, price_kwh)
    value = (p_applies * money * horizon_years - cost) * (1.0 - RISK[risk])
    return {"annual_money": money, "value_horizon": value,
            "score": value / EFFORT[effort],
            "payback_years": payback_years(cost, saving_w * p_applies, price_kwh) if cost else 0.0}


# ----------------------------------------------------------------------------
# Examples + tests
# ----------------------------------------------------------------------------
def examples(verbose: bool = True) -> dict:
    res = {}
    price = C["price_eur_kwh_eu_2025s2"]
    iw = (C["hdd_ironwolfpro24_idle_a_w"], C["hdd_ironwolfpro24_standby_w"])
    e = C["hdd_spinup_extra_j_default"]

    # E1: break-even standby time
    res["E1_break_even_s"] = {
        "measured_2008_37J": spinup_break_even_s(*iw, C["hdd_spinup_extra_j_measured_2008"]),
        "default_300J": spinup_break_even_s(*iw, e),
        "upper_640J": spinup_break_even_s(*iw, C["hdd_spinup_extra_j_upper"]),
    }
    # E2: 30-min timer, access every 45 min (spun down 15 of every 45 min)
    res["E2_30_45_idleA"] = hdd_pattern(45, 30, *iw, e, price, 5,
                                         C["hdd_ss_rating_typical"], C["hdd_lu_rating_nas"])
    # E2b: same but the counterfactual idle is EPC Idle_C (heads unloaded, low rpm)
    res["E2_30_45_idleC"] = hdd_pattern(45, 30, C["hdd_ironwolfpro24_idle_c_w"],
                                         C["hdd_ironwolfpro24_standby_w"], e, price, 5,
                                         C["hdd_ss_rating_typical"], C["hdd_lu_rating_nas"])
    # E3: reading B: woken 45 min AFTER spin-down (gap = 30 + 45 = 75 min)
    res["E3_30_then_45_down"] = hdd_pattern(75, 30, *iw, e, price, 5,
                                            C["hdd_ss_rating_typical"], C["hdd_lu_rating_nas"])
    # E4: waker removed: one access every 8 h
    res["E4_fixed_waker_8h"] = hdd_pattern(480, 30, *iw, e, price, 5,
                                           C["hdd_ss_rating_typical"], C["hdd_lu_rating_nas"])
    # E5: start/stop budget: shortest periodic gap that keeps 50k within 5 years
    res["E5_min_gap_for_50k_5y_min"] = ss_budget_min_gap(C["hdd_ss_rating_typical"], 5)
    # E6: package chain, HBA caps PC2, NIC caps PC3
    st = PLATFORMS["intel_desktop_modern"]
    res["E6_chain"] = chain({"hba_no_aspm": "PC2", "realtek_l1_off": "PC3"}, st)
    # E7: PSU low-load: 20 W DC on RM750 (80.1%) vs a 67% unit
    rm750 = [(19.51, C["psu_rm750_eff_19_5w"]), (39.96, C["psu_rm750_eff_40w"]),
             (59.447, C["psu_rm750_eff_59w"]), (79.841, C["psu_rm750_eff_80w"])]
    good = wall_w(20, rm750)
    bad = 20 / C["psu_rm750x_eff_20w_claimed"]
    res["E7_psu"] = {"wall_good_w": good, "wall_bad_w": bad, "delta_w": bad - good,
                     "kwh_year": annual(bad - good, price)[0],
                     "money_year": annual(bad - good, price)[1],
                     "payback_100eur_years": payback_years(100, bad - good, price)}
    # E8: HBA swap: remove a 13 W HBA + unblock PC2 -> PC8 (chain), new card ~2 W (assumed)
    chain_gain = _power_at(st, "PC2") - _power_at(st, "PC8")
    hba_gain = C["hba_lsi9300_8i_nominal_w"] - 2.0
    total = chain_gain + hba_gain
    res["E8_hba_swap"] = {"chain_gain_w": chain_gain, "card_gain_w": hba_gain,
                          "total_w": total, "money_year": annual(total, price)[1],
                          "payback_40eur_years": payback_years(40, total, price),
                          "priority": priority(total, price, 0.8, "hardware_swap",
                                               "link_or_device_drop", cost=40)}
    if verbose:
        _print(res)
    return res


# ----------------------------------------------------------------------------
# Spin-down vs wear, in money (added 2026-12-05, spin-vs-wear/REPORT.md)
# ----------------------------------------------------------------------------
# Wear scenarios, kept apart on purpose (labels as in REPORT.md):
#   a_linear_ss  MODEL on RATED: each start/stop consumes price/ss_rating (NAS
#                drives state none: 50,000 is borrowed and flagged).
#   a_linear_lu  MODEL on RATED: each spin-down consumes price/lu_rating (the
#                load/unload rating every NAS drive does state; a spin-down
#                unloads the heads once).
#   a_cliff      MODEL on RATED: no cost until ss_rating is reached inside the
#                service life; then the drive is retired that much earlier.
#   b_idema      MODEL on an IDEMA R2-98 EXAMPLE adder (not field data): 300
#                start/stops a month add 0.15 %/1000 POH = 1.314 %/yr AFR,
#                taken as linear: 0.00365 (fraction) per 1000 starts/yr.
#   c_none       "no measurable effect" (no field study measures one): 0.
# Energy side is the same in all scenarios (sim.py hdd_cycle physics).

DRIVES_TSV = os.path.join(HERE, "drives.tsv")
SCENARIOS = ("a_linear_ss", "a_linear_lu", "a_cliff", "b_idema", "c_none")
# IDEMA R2-98 section 3.3 (https://idema.org/wp-content/downloads/1024.pdf):
# "a start/stop rate of 300 per month would add 0.15 to the failure rate in the
# 13 mo.-EODL interval" (unit %/K-POH). 0.15 %/1000 h x 8.76 = 1.314 %/yr at
# 3600 starts/yr -> 0.01314 / 3.6 per 1000 starts/yr. Linear in the start
# rate is an ASSUMPTION (only the example point is stated).
IDEMA_AFR_PER_1K_STARTS_YR = 0.0015 * 8.76 / 3.6
DEFAULT_P = {"service_years": 5.0, "replacement_extra_eur": 0.0}


def load_drives(path: str = DRIVES_TSV) -> dict:
    """drives.tsv -> {key: profile}. Numeric columns parsed; blanks -> None."""
    num = ("price_eur", "capacity_tb", "p_idle_w", "p_idle_epc_w", "p_standby_w",
           "spinup_extra_j", "ss_rating", "lu_rating")
    out = {}
    with open(path, newline="") as fh:
        for r in csv.DictReader((ln for ln in fh if not ln.startswith("#")), delimiter="\t"):
            d = dict(r)
            for k in num:
                v = (d.get(k) or "").strip()
                d[k] = float(v) if v not in ("", "NA", "not stated") else None
            out[d["key"]] = d
    return out


def gaps_from_accesses(accesses: list[float], window_start: float, window_end: float,
                       holes: list | None = None) -> dict:
    """Wake-causing access times (epoch s, any order) inside a sampling window ->
    gaps in minutes. The head (window_start -> first access) is DROPPED: the
    drive's state before the window is unknown. The tail (last access ->
    window_end) is kept as `tail_min`: it can give standby time but no wake.
    No accesses at all -> the whole window is the tail.
    `holes` = [[a, b], ...] stretches with no sample (the sampler was not
    running): a gap that spans one is dropped (unknown, neither idle nor a
    wake), window_days is the window minus the holes, and the tail starts after
    the last hole that ends after the last access."""
    hs = sorted((max(a, window_start), min(b, window_end)) for a, b in (holes or []))
    hs = [(a, b) for a, b in hs if b > a]
    ts = sorted(t for t in accesses if window_start <= t <= window_end)
    days = max(0.0, (window_end - window_start) - sum(b - a for a, b in hs)) / 86400.0
    if not ts:
        return {"window_days": days, "gaps_min": [], "tail_min": days * 1440.0}
    gaps = [(b - a) / 60.0 for a, b in zip(ts, ts[1:]) if not any(x < b and y > a for x, y in hs)]
    tail_from = ts[-1]
    for x, y in hs:
        if y > tail_from:
            tail_from = y
    return {"window_days": days, "gaps_min": gaps, "tail_min": (window_end - tail_from) / 60.0}


def load_gaps(path: str) -> dict:
    """JSON input, either form (the 14-day sampler should emit form 1):
    1) {"window_start": epoch, "window_end": epoch, "accesses": [epoch, ...]}
    2) {"window_days": 14, "gaps_min": [..], "tail_min": 0}
    `accesses` = I/O that reaches the platters (would wake a spun-down disk),
    NOT reads served from RAM cache."""
    import json
    with open(path) as fh:
        j = json.load(fh)
    if "accesses" in j:
        return gaps_from_accesses(j["accesses"], j["window_start"], j["window_end"], j.get("holes"))
    return {"window_days": float(j["window_days"]), "gaps_min": list(j["gaps_min"]),
            "tail_min": float(j.get("tail_min", 0.0))}


def periodic_gaps(wakes_per_day: float, days: float = 14.0) -> dict:
    """Synthetic: an access every 1440/W minutes (the worst case for wear)."""
    g = 1440.0 / wakes_per_day
    n = int(round(days * wakes_per_day))
    return {"window_days": days, "gaps_min": [g] * n, "tail_min": 0.0}


def busy_then_quiet_gaps(wakes_per_day: float, active_h: float = 2.0, days: float = 14.0,
                         burst_gap_min: float = 2.0, include_burst: bool = True) -> dict:
    """Synthetic 'home NAS' day: `active_h` hours of dense access (gaps of
    burst_gap_min, below any timer, so they never spin the drive down), and the
    remaining quiet hours split by evenly spaced stray accesses (scanner, cron,
    media-library scan) at `wakes_per_day` on average. Fractional rates are
    kept: round(wakes_per_day x days) quiet gaps of (24 - active_h) h / rate."""
    quiet_min = (24.0 - active_h) * 60.0
    n_burst = int(active_h * 60.0 / burst_gap_min * days) if include_burst else 0
    n_quiet = max(int(round(wakes_per_day * days)), 1)
    gaps = [burst_gap_min] * n_burst + [quiet_min * days / n_quiet] * n_quiet
    return {"window_days": days, "gaps_min": gaps, "tail_min": 0.0}


def energy_and_wakes(g: dict, timer_min: float, p_idle_w: float, p_standby_w: float,
                     e_extra_j: float) -> dict:
    """Per-year spin-downs (= wakes) and Wh saved vs never spinning down."""
    from collections import Counter
    wakes = 0
    wh = 0.0
    standby_min = 0.0
    for gap, n in Counter(g["gaps_min"]).items():  # identical gaps computed once
        c = hdd_cycle(gap, timer_min, p_idle_w, p_standby_w, e_extra_j)
        if c["spun_down"]:
            wakes += n
            wh += c["saved_wh"] * n
            standby_min += c["standby_min"] * n
    tail = g.get("tail_min", 0.0)
    if tail > timer_min:  # spun down at the end of the window, not yet woken
        standby_min += tail - timer_min
        wh += (p_idle_w - p_standby_w) * (tail - timer_min) / 60.0  # spin-up not yet paid
    if g["window_days"] <= 0:  # no observed time yet: nothing to scale
        return {"wakes_per_year": 0.0, "wakes_per_day": 0.0, "kwh_saved_per_year": 0.0, "standby_h_per_day": 0.0}
    scale = 365.0 / g["window_days"]
    return {"wakes_per_year": wakes * scale, "wakes_per_day": wakes / g["window_days"],
            "kwh_saved_per_year": wh * scale / 1000.0,
            "standby_h_per_day": standby_min / 60.0 / g["window_days"]}


def wear_cost_per_year(scenario: str, wakes_per_year: float, drive: dict, p: dict) -> float:
    """EUR/year of wear for one drive. `p` holds scenario parameters:
    service_years, b_afr_per_1k_cycles_yr (absolute fraction), replacement_extra_eur."""
    price = drive["price_eur"]
    if wakes_per_year <= 0 or scenario == "c_none":
        return 0.0
    ss = drive.get("ss_rating") or p.get("ss_rating_fallback", C["hdd_ss_rating_typical"])
    if scenario == "a_linear_ss":
        return wakes_per_year * price / ss
    if scenario == "a_linear_lu":
        return wakes_per_year * price / drive["lu_rating"]
    if scenario == "a_cliff":
        life = p["service_years"]
        years_to_rating = ss / wakes_per_year
        if years_to_rating >= life:
            return 0.0
        return price / years_to_rating - price / life
    if scenario == "b_idema":
        extra_afr = p.get("b_afr_per_1k_cycles_yr", IDEMA_AFR_PER_1K_STARTS_YR) * wakes_per_year / 1000.0
        return min(extra_afr, 1.0) * (price + p.get("replacement_extra_eur", 0.0))
    raise ValueError(scenario)


def verdict(g: dict, drive: dict, timer_min: float, price_kwh: float, scenario: str,
            p: dict, epc: bool = False) -> dict:
    """Net EUR/year of spinning down (positive = spin-down wins)."""
    p_idle = drive["p_idle_epc_w"] if (epc and drive.get("p_idle_epc_w")) else drive["p_idle_w"]
    ew = energy_and_wakes(g, timer_min, p_idle, drive["p_standby_w"],
                          drive.get("spinup_extra_j") or C["hdd_spinup_extra_j_default"])
    energy_eur = ew["kwh_saved_per_year"] * price_kwh
    wear_eur = wear_cost_per_year(scenario, ew["wakes_per_year"], drive, p)
    return {**ew, "energy_eur_per_year": energy_eur, "wear_eur_per_year": wear_eur,
            "net_eur_per_year": energy_eur - wear_eur,
            "spin_down_wins": energy_eur - wear_eur > 0}


BE_DAYS = 3650.0  # long synthetic window: wake-rate resolution 1/3650 per day


def break_even_wakes_per_day(drive: dict, timer_min: float, price_kwh: float, scenario: str,
                             p: dict, active_h: float = 2.0, epc: bool = False,
                             hi: float = 400.0) -> float:
    """Wakes/day (busy_then_quiet pattern) at which net = 0. Returns inf if
    spin-down wins at every count up to `hi`, 0 if it never wins.
    Net is not monotone near the top (more wakes = less standby), so scan."""
    prev_w, prev_win = None, None
    w = 0.05
    while w <= hi:
        win = verdict(busy_then_quiet_gaps(w, active_h, days=BE_DAYS, include_burst=False),
                      drive, timer_min, price_kwh, scenario, p, epc)["net_eur_per_year"] > 0
        if prev_win is None and not win:
            return 0.0
        if prev_win and not win:
            lo_w, hi_w = prev_w, w
            for _ in range(40):
                mid = (lo_w + hi_w) / 2
                m = verdict(busy_then_quiet_gaps(mid, active_h, days=BE_DAYS, include_burst=False),
                            drive, timer_min, price_kwh, scenario, p, epc)["net_eur_per_year"] > 0
                lo_w, hi_w = (mid, hi_w) if m else (lo_w, mid)
            return lo_w
        prev_w, prev_win = w, win
        w = w * 1.05 if w > 1 else w + 0.05
    # the steps rarely land on `hi` itself: when the last sample won but `hi` loses, the break-even lies between them
    def _wins(x):
        return verdict(busy_then_quiet_gaps(x, active_h, days=BE_DAYS, include_burst=False),
                       drive, timer_min, price_kwh, scenario, p, epc)["net_eur_per_year"] > 0
    if prev_win and prev_w < hi and not _wins(hi):
        lo_w, hi_w = prev_w, hi
        for _ in range(40):
            mid = (lo_w + hi_w) / 2
            lo_w, hi_w = (mid, hi_w) if _wins(mid) else (lo_w, mid)
        return lo_w
    return math.inf


def per_wake_break_even_standby_min(drive: dict, price_kwh: float, scenario_cost_per_wake: float,
                                    epc: bool = False) -> float:
    """Closed form: a spin-down pays iff its standby lasts longer than this
    (minutes). = (wear EUR + spin-up energy EUR) / (dP x price), per wake."""
    p_idle = drive["p_idle_epc_w"] if (epc and drive.get("p_idle_epc_w")) else drive["p_idle_w"]
    dp = p_idle - drive["p_standby_w"]
    if dp <= 0:
        return math.inf
    e_j = drive.get("spinup_extra_j") or C["hdd_spinup_extra_j_default"]
    eur_per_wh = price_kwh / 1000.0
    return 60.0 * (scenario_cost_per_wake / eur_per_wh + e_j / 3600.0) / dp





def cost_per_wake(scenario: str, drive: dict, p: dict | None = None,
                  wakes_per_year: float = 730.0) -> float:
    """EUR of wear per spin-down at a given rate (a_cliff is rate-dependent)."""
    p = p or DEFAULT_P
    if wakes_per_year <= 0:
        return 0.0
    return wear_cost_per_year(scenario, wakes_per_year, drive, p) / wakes_per_year


def wear_table(drives: dict, price_list=(0.16, 0.2896), timers=(15.0, 30.0),
               wake_points=(2.0, 40.0), active_h: float = 2.0, p: dict | None = None) -> list[dict]:
    """Rows: drive x counterfactual idle x electricity price x timer x scenario."""
    p = p or DEFAULT_P
    rows = []
    for key, d in drives.items():
        modes = [("idle", False)] + ([("lowpower_idle", True)] if d.get("p_idle_epc_w") else [])
        for mode, epc in modes:
            for pk in price_list:
                for t in timers:
                    for sc in SCENARIOS:
                        r = {"drive": key, "counterfactual": mode, "eur_kwh": pk, "timer_min": t,
                             "scenario": sc, "ss_borrowed": d.get("ss_rating") is None}
                        for w in wake_points:
                            v = verdict(busy_then_quiet_gaps(w, active_h), d, t, pk, sc, p, epc)
                            r[f"energy_eur_{w:g}"] = v["energy_eur_per_year"]
                            r[f"wear_eur_{w:g}"] = v["wear_eur_per_year"]
                            r[f"net_eur_{w:g}"] = v["net_eur_per_year"]
                        r["break_even_wakes_day"] = break_even_wakes_per_day(d, t, pk, sc, p, active_h, epc)
                        rows.append(r)
    return rows


def write_wear_table(path: str, rows: list[dict]) -> None:
    cols = list(rows[0].keys())
    with open(path, "w", newline="") as fh:
        fh.write("# Written: 2026-12-05 by model.py wear-table. EUR per drive per year; net > 0 = spin-down wins.\n")
        fh.write("# Pattern: busy_then_quiet_gaps (2 h dense use, the rest split evenly by N stray wakes).\n")
        fh.write("\t".join(cols) + "\n")
        for r in rows:
            fh.write("\t".join(f"{r[c]:.4g}" if isinstance(r[c], float) else str(r[c]) for c in cols) + "\n")



def _print(obj, indent=0):
    pad = "  " * indent
    for k, v in obj.items():
        if isinstance(v, dict):
            print(f"{pad}{k}:")
            _print(v, indent + 1)
        elif isinstance(v, float):
            print(f"{pad}{k}: {v:.4g}")
        else:
            print(f"{pad}{k}: {v}")


def check_constants_tsv() -> list[str]:
    path = os.path.join(HERE, "..", "model", "constants.tsv")
    errs = []
    with open(path, newline="") as fh:
        rows = {r["name"]: r for r in csv.DictReader(fh, delimiter="\t")}
    for k, v in C.items():
        if k not in rows:
            errs.append(f"constant {k} missing from constants.tsv")
        elif not math.isclose(float(rows[k]["value"]), float(v), rel_tol=1e-6):
            errs.append(f"constant {k}: sim={v} tsv={rows[k]['value']}")
    return errs



def wear_tests() -> list[str]:
    f = []

    def ok(cond, msg):
        if not cond:
            f.append(msg)

    drives = load_drives()
    iw = drives["ironwolfpro24"]
    P = DEFAULT_P
    ok(len(drives) >= 8, "drives.tsv should load 8 drives")
    ok(iw["ss_rating"] is None and drives["hc580_24"]["ss_rating"] == 50000,
       "ss_rating: blank for NAS drives, 50k for HC580")
    # POS-W1 hand computation: 2 wakes/day periodic, T=30: standby 690 min per wake
    # 730 x (5.44 W x 690/60 h - 300/3600 Wh) = 45,608 Wh/yr
    ew = energy_and_wakes(periodic_gaps(2, 14), 30, 6.64, 1.20, 300)
    ok(abs(ew["wakes_per_year"] - 730) < 1e-6, "POS-W1 wakes/yr 730")
    ok(abs(ew["kwh_saved_per_year"] - 45.608) < 0.01, f"POS-W1 kWh {ew['kwh_saved_per_year']:.3f} != 45.608")
    # POS-W2 linear rating cost: 730 x 1230.73 / 50,000 = 17.969 EUR
    ok(abs(wear_cost_per_year("a_linear_ss", 730, iw, P) - 17.969) < 0.01, "POS-W2 a_linear_ss")
    ok(abs(wear_cost_per_year("a_linear_lu", 730, iw, P) - 1.4974) < 0.01, "POS-W3 a_linear_lu")
    # POS-W4 IDEMA example point: 3600 starts/yr -> +1.314 % AFR x price
    ok(abs(wear_cost_per_year("b_idema", 3600, iw, P) - 0.01314 * 1230.73) < 0.01, "POS-W4 b_idema")
    # POS-W5 a_cliff: 27.4/day x 5 y = 50k exactly -> 0; 40/day -> > 0
    ok(wear_cost_per_year("a_cliff", 50000 / 5, iw, P) == 0.0, "POS-W5 cliff at budget = 0")
    ok(wear_cost_per_year("a_cliff", 40 * 365, iw, P) > 0, "POS-W5 cliff above budget > 0")
    # POS-W6 the break-even solver brackets a sign change
    be = break_even_wakes_per_day(iw, 15, 0.2896, "a_linear_ss", P)
    ok(0 < be < 400, f"POS-W6 break-even finite, got {be}")
    lo = verdict(busy_then_quiet_gaps(be * 0.95, days=3650), iw, 15, 0.2896, "a_linear_ss", P)["net_eur_per_year"]
    hi = verdict(busy_then_quiet_gaps(be * 1.05, days=3650), iw, 15, 0.2896, "a_linear_ss", P)["net_eur_per_year"]
    ok(lo > 0 > hi, f"POS-W6 net must flip sign around break-even ({lo:.3f}, {hi:.3f})")
    # POS-W7 dearer drive -> lower break-even (same power)
    dear = dict(iw, price_eur=iw["price_eur"] * 2)
    ok(break_even_wakes_per_day(dear, 15, 0.2896, "a_linear_ss", P) < be, "POS-W7 dearer drive, lower break-even")
    # POS-W9 burst gaps (below the timer) must not change anything
    a1 = energy_and_wakes(busy_then_quiet_gaps(3, days=28), 15, 6.64, 1.2, 300)
    a2 = energy_and_wakes(busy_then_quiet_gaps(3, days=28, include_burst=False), 15, 6.64, 1.2, 300)
    ok(a1 == a2, "POS-W9 burst gaps must be inert")
    # POS-W8 sampler input: 3 accesses 2 h apart in a 1-day window
    g = gaps_from_accesses([3600, 3600 + 7200, 3600 + 14400], 0, 86400)
    ok(g["gaps_min"] == [120.0, 120.0] and abs(g["tail_min"] - (86400 - 18000) / 60) < 1e-9,
       "POS-W8 gaps_from_accesses")

    # ---- negative controls: must be zero / no-op ----
    none = gaps_from_accesses([], 0, 14 * 86400)
    for sc in SCENARIOS:
        v = verdict(none, iw, 15, 0.2896, sc, P)
        ok(v["wakes_per_year"] == 0 and v["wear_eur_per_year"] == 0, f"NEG-W1 no accesses -> 0 wakes, 0 wear ({sc})")
    one = gaps_from_accesses([500], 0, 14 * 86400)
    ok(energy_and_wakes(one, 15, 6.64, 1.2, 300)["wakes_per_year"] == 0, "NEG-W2 single access -> 0 wakes")
    short = periodic_gaps(96, 14)  # every 15 min
    v = verdict(short, iw, 30, 0.2896, "a_linear_ss", P)
    ok(v["wakes_per_year"] == 0 and v["energy_eur_per_year"] == 0, "NEG-W3 timer > every gap -> nothing")
    ok(wear_cost_per_year("c_none", 1e6, iw, P) == 0, "NEG-W4 c_none -> 0 wear")
    flat = dict(iw, p_idle_w=1.20)
    ok(break_even_wakes_per_day(flat, 15, 0.2896, "c_none", P) == 0.0, "NEG-W5 no power gap -> never wins")
    free = dict(iw, price_eur=0.0)
    ok(all(wear_cost_per_year(sc, 5000, free, P) == 0 for sc in SCENARIOS), "NEG-W6 free drive -> 0 wear")
    ok(per_wake_break_even_standby_min(flat, 0.2896, 0.0) == math.inf, "NEG-W7 dP=0 -> infinite standby needed")
    return f


def test() -> int:
    fails = []

    def ok(cond, msg):
        if not cond:
            fails.append(msg)

    fails += check_constants_tsv()
    r = examples(verbose=False)
    # Worked example values quoted in scoring-model.md (keep in sync)
    e2 = r["E2_30_45_idleA"]
    ok(abs(e2["spins_per_day"] - 32.0) < 1e-9, "E2 spins/day should be 32")
    ok(abs(e2["spins_per_year"] - 11680.0) < 1e-6, "E2 spins/year should be 11680")
    ok(abs(e2["kwh_per_year"] - 14.91) < 0.01, f"E2 kWh/yr {e2['kwh_per_year']:.3f} != ~14.91")
    ok(abs(e2["years_to_ss_rating"] - 4.28) < 0.01, "E2 years to 50k should be ~4.28")
    ok(abs(r["E5_min_gap_for_50k_5y_min"] - 52.56) < 0.01, "E5 min gap ~52.56 min")
    ok(r["E6_chain"]["marginal"]["realtek_l1_off"]["saving_w"] == 0.0,
       "fixing the non-limiting NIC alone must save 0 W")
    ok(r["E6_chain"]["marginal"]["hba_no_aspm"]["saving_w"] == 4.0,
       "fixing only the HBA moves PC2->PC3 = 4 W in the example table")

    # ---- Negative controls: these MUST come out as zero / no-op ----
    n1 = hdd_pattern(20, 30, 6.64, 1.2, 300, 0.29, 5, 50000, 600000)
    ok(n1["spins_per_year"] == 0 and n1["kwh_per_year"] == 0,
       "NEG1: gap shorter than timer must give 0 spins and 0 kWh")
    n2 = chain({"a": "PC10"}, PLATFORMS["intel_desktop_modern"], platform_cap="PC3")
    ok(n2["marginal"]["a"]["saving_w"] == 0.0 and n2["state"] == "PC3",
       "NEG2: a blocker deeper than the platform cap must save 0 W")
    n3 = hdd_cycle(30.0 + 300 / 5.44 / 60 * 0.999, 30, 6.64, 1.2, 300)
    ok(n3["saved_wh"] < 0, "NEG3: standby shorter than break-even must be a net LOSS")
    # Positive control for the chain: removing the only blocker must save > 0
    p1 = chain({"a": "PC2"}, PLATFORMS["intel_desktop_modern"])
    ok(p1["marginal"]["a"]["saving_w"] > 0, "POS1: sole blocker must have a saving")


    # ---- spin-vs-wear tests (2026-12-05) ----
    fails += wear_tests()
    for f in fails:
        print("FAIL:", f)
    print(f"{'OK' if not fails else 'FAILED'}: {len(fails)} failure(s)")
    return 1 if fails else 0


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    sub.add_parser("examples")
    sub.add_parser("test")
    h = sub.add_parser("hdd")
    h.add_argument("--gap", type=float, required=True, help="minutes between accesses")
    h.add_argument("--timer", type=float, required=True, help="spin-down timer, minutes")
    h.add_argument("--p-idle", type=float, default=C["hdd_ironwolfpro24_idle_a_w"])
    h.add_argument("--p-standby", type=float, default=C["hdd_ironwolfpro24_standby_w"])
    h.add_argument("--spinup-j", type=float, default=C["hdd_spinup_extra_j_default"])
    h.add_argument("--price", type=float, default=C["price_eur_kwh_eu_2025s2"])
    h.add_argument("--years", type=float, default=5)
    h.add_argument("--ss-rating", type=float, default=C["hdd_ss_rating_typical"])
    h.add_argument("--lu-rating", type=float, default=C["hdd_lu_rating_nas"])
    h.add_argument("--drives", type=int, default=1)
    wt_ = sub.add_parser("wear-table")
    wt_.add_argument("--out", default=os.path.join(HERE, "wear-table.tsv"))
    gp = sub.add_parser("gaps")
    gp.add_argument("--file", required=True, help="JSON from the sampler (see load_gaps)")
    gp.add_argument("--drive", default="ironwolfpro24")
    gp.add_argument("--timer", type=float, default=15.0)
    gp.add_argument("--eur-kwh", type=float, default=C["price_eur_kwh_eu_2025s2"])
    gp.add_argument("--lowpower-idle", action="store_true")
    c = sub.add_parser("chain")
    c.add_argument("--blockers", required=True, help="name:STATE,name:STATE")
    c.add_argument("--platform", default="intel_desktop_modern", choices=sorted(PLATFORMS))
    c.add_argument("--cap", default="PC10")
    a = ap.parse_args(argv)
    if a.cmd == "examples":
        examples()
        return 0
    if a.cmd == "test":
        return test()
    if a.cmd == "hdd":
        _print(hdd_pattern(a.gap, a.timer, a.p_idle, a.p_standby, a.spinup_j, a.price,
                           a.years, a.ss_rating, a.lu_rating, a.drives))
        return 0
    if a.cmd == "wear-table":
        rows = wear_table(load_drives())
        write_wear_table(a.out, rows)
        print(f"wrote {len(rows)} rows to {a.out}")
        return 0
    if a.cmd == "gaps":
        d = load_drives()[a.drive]
        g = load_gaps(a.file)
        for sc in SCENARIOS:
            print(sc)
            _print(verdict(g, d, a.timer, a.eur_kwh, sc, DEFAULT_P, a.lowpower_idle), 1)
        return 0
    if a.cmd == "chain":
        b = dict(x.split(":") for x in a.blockers.split(","))
        r = chain(b, PLATFORMS[a.platform], a.cap)
        _print({k: v for k, v in r.items() if k != "ladder"})
        for step in r["ladder"]:
            print(f"  -> {step['target']}: fix {step['fix_set'] or 'nothing'} saves {step['saving_w']} W")
        return 0
    return 2


if __name__ == "__main__":
    sys.exit(main())
