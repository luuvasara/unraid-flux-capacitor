#!/usr/bin/env python3
"""rules-src: the authoring source of rules/*.json (run: python3 tools/gen_rules.py src/usr/local/emhttp/plugins/unraid-flux-capacitor/rules).
The shipped rules are the JSON files; tests/run-tests.sh checks that they match this source. Sources come from gen_sources.py
(copied from research/power-lens/causes/catalog.md and powertop-thread.md with their [SRC]/[INF] marks)."""
import json, os, sys
sys.path.insert(0, os.path.dirname(__file__))
from gen_sources import SRC
OUT = sys.argv[1]
def S(*k): return [SRC[x] for x in k]
def fact(p, op, v=None):
    d = {"fact": p, "op": op}
    if v is not None: d["value"] = v
    return d
def ALL(*c): return {"all": list(c)}
def ANY(*c): return {"any": list(c)}
def NOT(c): return {"not": c}
def cnt(lst, where, op="ge", v=1): return {"count": {"in": lst, "where": where}, "op": op, "value": v}
HW = {"tool": "hardware", "how": "physical change; no software setting does this"}
BIOS = lambda how: {"tool": "BIOS", "how": how}
UNR = lambda how: {"tool": "Unraid setting", "how": how}
AT = lambda how: {"tool": "autotweak", "how": how}
TT = lambda how: {"tool": "Tips and Tweaks", "how": how}
def APPLY(cmd, verify, expect, undo, gain, persist="script"):
    """a command fix: the command with this server's values ({item...}), how to keep it, check it and undo it"""
    return {"cmd": cmd, "verify": verify, "expect": expect, "undo": undo, "gain": gain, "persist": persist}
SYSDRV_APPLY = APPLY("options r8125 aspm=1", "grep aspm /proc/net/r8125/{item.d.iface}/debug/driver_var; lspci -vv -s {item.bdf} | grep LnkCtl:",
  "aspm 0x1, and LnkCtl showing ASPM L1 Enabled", "clear the r8125 modprobe options on the same page, save, reboot",
  "PC3 to PC6 or deeper in the posted case (a Raptor Lake B760); how much it saves here depends on the blockers listed above it", persist="sysdrivers")
SYSDRV = {"tool": "Unraid: Tools > System Drivers", "how": "find r8125, open its modprobe options, enter `options r8125 aspm=1`, save (Unraid writes /boot/config/modprobe.d/r8125.conf), then reboot. Check it with lspci -vv: the NIC's LnkCtl should then show ASPM L1 Enabled. The driver's aspm value cannot be read back (there is no /sys/module/r8125/parameters/aspm; the driver's own value is shown under How to apply).", "apply": SYSDRV_APPLY}
ASPMH = {"tool": "ASPM Helper", "how": "per-link ASPM with a test and revert (Apps)"}
UNSPIN = {"tool": "Unspin", "how": "shows which program, container, VM or SMB client woke each disk (Apps)"}
DEVS = "d.endpoints"
def dev(kind_in, states=None):
    c = [fact("item.d.kind", "in", kind_in)]
    if states: c.append(fact("item.d.aspm_state", "in", states))
    return c
LNK = ["LnkCap: ASPM {item.aspm_cap} | LnkCtl: ASPM {item.aspm_ctl} | driver {item.driver} | root port {item.root_port} ({item.lanes} lanes), {item.d.parent_link}",
       "Where: {item.d.location}; {item.d.attach}",
       "In Tools > System Devices: {item.d.sysdev}"]
# firmware keeps ASPM control from Linux: the FADT boot line, or the kernel's "OS doesn't have ASPM control" (Engine::derive).
# Root ports that report "ASPM not supported" are a different case since 2026.12.20a (F125): the port rules below
FW_OWNS = fact("d.firmware_owns_aspm", "truthy")
NOT_FADT = NOT(FW_OWNS)
# the device offers L1 (its LnkCap) and the root port above it reports none: the port's own ASPM setting in the firmware
# setup. Measured 2026-12-19: that setting changed from Disabled to L1, and the same port read LnkCap "ASPM L1" instead of
# "ASPM not supported", LnkCtl "ASPM L1 Enabled" on the port and its device. "Physical change" (HW) is kept for links where
# the readings show that the device or the port cannot do L1
PORT_OFF = ALL(fact("item.d.aspm_state", "eq", "l1_off"), fact("item.d.parent_no_l1", "truthy"))
PORT_ROOT = fact("item.d.parent_is_root", "truthy")
PORT_WHY = ("L1 needs both ends of the link. {item.d.l1_offer_note} The port directly above it ({item.d.parent_desc}) reports LnkCap {item.d.parent_aspm_cap}, "
            "so the kernel leaves L1 off on this link. {d.aspm_control_note} {item.d.parent_port_note}")
PORT_EX = ("measured 2026-12-19 on an Intel chipset board: one root port's ASPM setting changed from Disabled to L1 in the firmware setup; after the reboot that port read LnkCap 'ASPM L1' "
           "instead of 'ASPM not supported', and LnkCtl 'ASPM L1 Enabled' on the port and on its device. The other ports stayed as they were.")
def PORT_FIX(after="", before=""):
    """the root port's own setting where the port above the device is a root port; a switch or bridge port has none"""
    return [dict(BIOS(before + "where the setup has an ASPM setting for each PCIe root port (on Intel boards often Chipset or PCH-IO Configuration > PCI Express Configuration > PCI Express Root Port N): "
                      "note its value for the port of this device ({item.root_port}; the slot table names it), set it to L1 or Auto, save, reboot, then check again: LnkCtl of the port and the device should read 'ASPM L1 Enabled'. "
                      "Undo: set it back to the value it had." + after), when=PORT_ROOT),
            {"tool": "hardware", "how": "the port above this device belongs to a PCIe switch or bridge that offers no L1: a slot or socket wired straight to a root port, or a card whose own ports offer L1", "when": NOT(PORT_ROOT)}]
PORT_SRC = ["k_aspm_both", "k_osc_aspm"]
# a controller on the board of a unit a kit enclosure profile recognises (an Asustor AS6706T's ASM1166 carries all its
# bays): no card to move, switch off or replace (Engine::onboardControllers, collector "enclosures"; 2026.12.12b)
ONB = fact("item.d.onboard", "truthy")
FWCUR = fact("item.d.fw_current", "truthy")   # the unit already runs the newest BIOS its maker's route gives
R = {}
def rule(file, **r):
    R.setdefault(file, []).append(r)

# ---------------------------------------------------------------- 10 platform / BIOS / workload
rule("10-platform.json", id="bios-pkg-limit", catalog=["B2"], layer="bios",
  question="Why does the package never go deeper than this?",
  inputs=["pkg_cstates.pkg_cst_limit_raw"],
  condition=fact("d.pkg.limit_idx", "lt", 5),
  title="The BIOS limits the package to {d.pkg.limit_state}",
  evidence=["MSR 0xE2 (package C-state limit) bits 3:0 = {pkg_cstates.pkg_cst_limit_raw} -> {d.pkg.limit_state}; locked: {pkg_cstates.pkg_cst_locked}",
            "measured deepest package state in the window: {d.pkg.deepest}"],
  effect={"kind": "pkg_cap", "cap_fact": "d.pkg.limit_state", "text": "no package state deeper than {d.pkg.limit_state}, whatever the devices do"},
  confidence="high",
  explanation={"reason": "The firmware writes a package C-state limit into the CPU at boot. The CPU never goes deeper, so every device or setting below this line saves nothing until the limit is raised.",
               "example": "Limit 0 (C0/C1): cores idle in C10 but the package never sleeps; a board's 'Package C State Limit: Auto' often means this (mgutt)."},
  sources=S("b2", "b2_sdm"), fix_via=[BIOS("CPU configuration: Package C State Limit = C10 (or the deepest offered); 'Auto' often means limited")],
  risk="recoverable", effort="bios_change")

rule("10-platform.json", id="workload-holds-package", catalog=["X7"], layer="workload",
  question="Why does the package stay in C0 although the cores are mostly idle?",
  inputs=["pkg_cstates.residency_pct", "interrupts.total_per_s"],
  condition=ALL(fact("d.pkg.deepest", "eq", "C0"), NOT(fact("d.pkg.limit_state", "eq", "C0")),
                fact("interrupts.total_per_s", "ge", 3000)),
  verdict='{d.irq_verdict}', title="The workload keeps the package awake: {interrupts.total_per_s} interrupts per second", table="d.irq_table",
  evidence=["package residency in the window: none deeper than C0 (MSR counters)",
            "{d.irq_gap}",
            "cores asked for C6 or deeper {d.core_deep_pct} % of the time (OS view): idle cores alone do not let the package sleep",
            "containers running: {containers}"],
  effect={"kind": "pkg_cap", "cap": "C0", "text": "the package needs every core idle at the same moment; a steady stream of wake-ups never gives it that"},
  confidence="high",
  explanation={"reason": "A package C-state needs all cores idle together for long enough. Network traffic, timers and busy containers wake some core thousands of times a second, so the package never gets a quiet moment. Hardware fixes below this line save 0 W while this workload runs.",
               "example": "A seeding torrent client over a VPN tunnel: about 23,000 timer and 22,000 NIC interrupts per second, cores 90 % idle, package 0 % in any C-state."},
  sources=S("x7", "x7_sth", "pitfall_core"), fix_via=[{"tool": "the workload", "how": "stop, move or schedule the busy container/VM; nothing to configure if the work is wanted"}],
  discriminating_test="stop the busiest containers for 10 minutes and collect again: if the package reaches PC2 or deeper, the workload was the cap",
  risk="none", effort="workload_change")

rule("10-platform.json", id="workload-residue", catalog=["X7"], layer="workload", named=False,
  question="Will the package sleep once the cap above is gone?",
  condition=ALL(fact("d.pkg.limit_state", "eq", "C0"), fact("interrupts.total_per_s", "ge", 3000)),
  verdict='{d.irq_verdict}', title="Busy workload behind the BIOS limit: {interrupts.total_per_s} interrupts per second",
  evidence=["{d.irq_gap}", "containers: {containers}; VMs: {vms}"], table="d.irq_table",
  effect={"kind": "cpu_busy", "text": "even with the BIOS limit raised, package residency will be partial while this runs"},
  confidence="medium",
  explanation={"reason": "The BIOS limit hides how much the workload itself would allow.", "example": "a QEMU guest driving 8,000 timer interrupts per second"},
  sources=S("x7"), fix_via=[{"tool": "the workload", "how": "none needed if the work is wanted"}], risk="none")

rule("10-platform.json", id="vm-running", catalog=["X7", "G3"], layer="workload",
  question="Does a running VM cost idle power?",
  condition=ALL(cnt("vms", {"fact": "item.value", "op": "known"}), ANY(fact("d.pkg.shallow", "truthy"), fact("d.pkg.measured", "falsy"))),
  title="Running VMs: {vms}",
  evidence=["VMs running: {vms}", "deepest package state: {d.pkg.deepest}"],
  effect={"kind": "cpu_busy", "watts": [4, 20], "text": "a running VM keeps cores and its virtual devices busy; Windows guests most"},
  confidence="medium",
  explanation={"reason": "A guest has its own timers and polled virtual devices (USB tablet, xHCI). Users measured 4-14 W for a Home Assistant VM against the same thing in Docker, and 20 W for a Windows VM.",
               "example": "Windows VM stopped: 95 W -> 75 W; HA VM vs Docker HA: 30-36 W -> 20-22 W."},
  sources=S("vm_pt"), fix_via=[{"tool": "VM Manager", "how": "stop the VM when unused, or move the service into a container"}], risk="none", effort="unraid_setting")

rule("10-platform.json", id="wakeup-rate-high", catalog=["X7"], layer="workload", named=False,
  question="Is the idle wake-up rate unusually high?",
  condition=ALL(fact("interrupts.total_per_s", "ge", 500), fact("interrupts.total_per_s", "lt", 3000), fact("d.pkg.shallow", "truthy")),
  verdict='{d.irq_verdict}', title="{interrupts.total_per_s} interrupts per second at idle",
  evidence=["{d.irq_gap}"], table="d.irq_table",
  effect={"kind": "cpu_busy", "watts": [1, 3], "text": "frequent wake-ups shorten every idle period"},
  confidence="low",
  explanation={"reason": "Reported baselines on one small box: Unraid 195-531 wake-ups/s, Debian 29/s, TrueNAS 126/s, with 1.6 W more at the wall on Unraid. Unresolved upstream.",
               "example": "Odroid H4+: Unraid 4.5 W vs Debian 2.9 W."},
  sources=S("t29"), fix_via=[{"tool": "none", "how": "no setting known; report upstream"}], risk="none")

rule("10-platform.json", id="governor-performance", catalog=["C2"], layer="cpu",
  question="Is my governor/turbo costing idle watts?",
  condition=ANY(fact("cpufreq.governor", "eq", "performance"), fact("cpufreq.epp", "eq", "performance"), fact("cpufreq.driver", "eq", "acpi-cpufreq")),
  title="CPU frequency policy: driver {cpufreq.driver}, governor {cpufreq.governor}, EPP {cpufreq.epp}",
  evidence=["scaling_driver {cpufreq.driver}, governor {cpufreq.governor}, energy_performance_preference {cpufreq.epp}, no_turbo {cpufreq.no_turbo}"],
  effect={"kind": "cpu_busy", "watts": [0, 10], "text": "clocks and voltage stay higher while cores work; at true idle the effect is small and disputed"},
  confidence="medium",
  explanation={"reason": "The performance policy holds high clocks; acpi-cpufreq on AMD lacks the amd-pstate driver's finer control. Users report large drops with powersave, others none at idle (contradiction C-6).",
               "example": "'turning off turbo on my 10700 cut my power draw in half' vs 'they don't affect power draw under idle conditions'."},
  sources=S("c2", "c2_counter"), fix_via=[UNR("Settings > Power Mode (Unraid 7): Best power efficiency"), TT("CPU governor"), AT("governor / turbo")],
  risk="none", effort="unraid_setting")

rule("10-platform.json", id="idle-states-disabled", catalog=["X6"], layer="cpu",
  question="Are idle states disabled by firmware or a boot parameter?",
  condition=ANY(cnt("cpuidle.states", ALL(fact("item.disabled_cpus", "gt", 0), fact("item.name", "re", "^C([6-9]|10)"))),
                fact("host.cmdline", "re", "(intel_idle\\.max_cstate|processor\\.max_cstate)=[0-3]\\b"), fact("cpuidle.intel_idle_max_cstate", "lt", 3)),
  title="Deep core idle states are switched off",
  evidence=["cmdline: {host.cmdline}", "intel_idle max_cstate: {cpuidle.intel_idle_max_cstate}"],
  effect={"kind": "pkg_cap", "cap": "PC2", "text": "cores cannot request C6 or deeper, so the package cannot go deep either"},
  confidence="medium",
  explanation={"reason": "A boot parameter or the firmware disabled the deep core states. The package follows the shallowest core.", "example": "intel_idle.max_cstate=1 in the syslinux append line"},
  sources=S("x6"), fix_via=[{"tool": "Main > Flash > Syslinux configuration", "how": "remove max_cstate parameters"}, BIOS("enable C-states")], risk="recoverable", effort="boot_param_or_go")

rule("10-platform.json", id="amd-no-counters", catalog=["X14"], layer="measurement", named=False,
  question="Can the package state be measured on this CPU?",
  condition=fact("d.is_amd", "truthy"),
  title="AMD CPU: package C-states cannot be measured",
  evidence=["CPU: {cpu.model}"],
  effect={"kind": "guard", "text": "only core idle (C1/C2) and RAPL package watts are readable"},
  confidence="high",
  explanation={"reason": "AMD documents no package C-state residency counters for Linux; Flux Capacitor falls back to package watts and wall watts.", "example": "cpuidle shows only C1 and C2 (=CC6)."},
  sources=S("b4"), fix_via=[], risk="none")

rule("10-platform.json", id="amd-chiplet-floor", catalog=["X11"], layer="platform",
  question="Is my CPU platform the floor?",
  condition=ALL(fact("d.is_amd", "truthy"), fact("cpu.model", "re", "Ryzen.*\\b(3[6-9]|5[6-9]|7[6-9]|9[0-9])\\d\\dX?3?D?\\b"), fact("cpu.model", "nre", "\\d{4}G")),
  title="Chiplet Ryzen: higher idle floor than a monolithic APU",
  evidence=["CPU: {cpu.model}"],
  effect={"kind": "device_draw", "watts": [10, 30], "text": "the I/O die keeps a floor of 20-30 W package at idle on chiplet parts (reports)"},
  confidence="medium",
  explanation={"reason": "Chiplet Ryzen CPUs have a separate I/O die that does not idle as deep as a monolithic APU.", "example": "chiplet -> 5650G APU: 90-95 W -> 60-65 W at the wall (two changes at once)"},
  sources=S("c2"), fix_via=[HW], risk="none", effort="hardware_swap")

# ---------------------------------------------------------------- 20 firmware / ASPM ownership
rule("20-firmware.json", id="bios-owns-aspm", catalog=["B1", "B3"], layer="bios",
  question="Why is ASPM off everywhere?",
  condition=ALL(FW_OWNS, cnt(DEVS, fact("item.d.aspm_state", "in", ["l1_off", "no_l1_hw"]), "ge", 1)),
  title="The firmware keeps ASPM to itself and left the links off",
  evidence=["{d.firmware_aspm_evidence}", "links capable of L1 but off: see the devices below"],
  effect={"kind": "pkg_cap", "cap": "PC3", "text": "with links held in L0 the package stays at PC2/PC3"},
  confidence="high",
  explanation={"reason": "Linux may change ASPM only when the firmware lets it. When the FADT says ASPM is unsupported, or the firmware keeps control of the PCIe features (_OSC), Linux leaves every link as the firmware set it and cannot turn ASPM on; policy writes fail. The kernel lines in the evidence show that this is the case here. The FADT line alone says nothing about savings (it appears on working boxes too); the LnkCtl values of the devices do.",
               "example": "every NVMe and the NIC at 'ASPM Disabled' although LnkCap lists L1."},
  sources=S("b3_fadt", "k_osc_aspm", "k_osc_retain", "b1", "b1b", "fadt_pitfall"), fix_via=[BIOS("PCIe / chipset: enable ASPM (PEG, PCH, DMI) and 'Native ASPM'; ASRock hides some as 'Low Power S0 Idle Capability'")],
  risk="recoverable", effort="bios_change")

rule("20-firmware.json", id="acpi-idle-fallback", catalog=["B4", "X14"], layer="measurement",
  question="powertop shows only C3 / C3_ACPI: is that real?",
  condition=ALL(fact("d.acpi_fallback", "truthy"), fact("d.is_intel", "truthy")),
  title="Idle states come from ACPI tables (intel_idle does not know this CPU)",
  evidence=["cpuidle driver: {cpuidle.driver}; state names end in _ACPI"],
  effect={"kind": "measurement_trap", "text": "the state names undercount what the hardware reaches; package residency comes from the MSR counters instead"},
  confidence="high",
  explanation={"reason": "On CPUs intel_idle has no table for, the kernel uses the ACPI _CST list; 'C3_ACPI' can be a deeper hardware state. powertop then shows only C1-C3. It is a display artefact, not a cap.",
               "example": "Raptor/Arrow Lake: powertop shows C3, the package still reaches C8-C10."},
  sources=S("b4", "b4b"), fix_via=[{"tool": "none", "how": "nothing to fix; read the package counters"}], risk="none")

# ---------------------------------------------------------------- 30 PCIe devices
def devrule(id, cat, kinds, states, cap, conf, title, eff, reason, example, src, fixes, risk, effort, extra=None, draw=None, question=None, named=True, swap=None, nothing_left=False):
    c = dev(kinds, states)
    if extra: c += extra
    r = dict(id=id, catalog=cat, layer="pcie", question=question or "Which device keeps my package out of deep C-states?",
             foreach=DEVS, condition=ALL(*c), title=title, subject="{item.d.label}", evidence=list(LNK),
             effect={"kind": "pkg_cap", "cap": cap, "text": eff}, confidence=conf,
             explanation={"reason": reason, "example": example}, sources=S(*src), fix_via=fixes, risk=risk, effort=effort)
    if draw: r["effect"]["device_draw_w"] = draw
    if swap: r["effect"]["swap"] = swap
    if not named: r["named"] = False
    if effort is None: del r["effort"]   # nothing to change (ex. a reading to take first)
    if nothing_left: r["nothing_left"] = True   # no fix is left at all: the worth line says so instead of a saving
    rule("30-pcie.json", **r)

devrule("hba-no-l1", ["P3", "C1"], ["hba"], ["no_l1_hw", "l1_off"], "PC2", "high",
  "{item.d.label}: storage controller without ASPM L1",
  "a SAS/RAID controller that never enters L1 holds the package at PC2 or shallower; it also draws 8-13 W itself",
  "LSI/Broadcom SAS2008/2308/3008-class HBAs report no L1 (LnkCap 'not supported' or L0s only). This is hardware: do not try to 'enable' it, forcing ASPM on HBAs has disabled array disks. Some platforms still reach deep states with one (counter-examples): the measured package state decides.",
  "LSI card removed: C2/40 W -> C7/13 W; HBA -> ASM1166: about 111 W -> 95 W.",
  ["hba1", "hba2", "hba_blog", "hba_counter"],
  # F12 (2026-12-11): a SATA card replaces an HBA only when every drive on it is SATA and they fit on its 6 ports; SAS drives
  # and SAS expander backplanes need the HBA. The vendor of each drive behind it says which (Engine::hbaDisks)
  [HW, {"tool": "hardware", "how": "onboard SATA or an ASM1166 card on a chipset slot instead of the HBA ({item.d.hba_disks_text})", "when": fact("item.d.hba_swap_ok", "truthy")},
   {"tool": "hardware", "how": "check before replacing it: SAS drives and SAS expander backplanes work only on a SAS HBA, and an ASM1166-class card has 6 ports. Here: {item.d.hba_disks_text}", "when": NOT(fact("item.d.hba_swap_ok", "truthy"))}],
  "data_path", "hardware_swap", draw=[8, 13], question="Is my LSI HBA costing 10-27 W?",
  # case sheet T4: 9207-8i 9.8 W nominal (Broadcom user guide 5.5) vs an ASM1166-class card 1-1.5 W (catalog P4)
  swap={"cost_eur": 40, "saving_w": [5, 8], "by": "an ASM1166-class SATA card (about 40 EUR, 1-1.5 W) on a chipset slot", "requires": fact("item.d.hba_swap_ok", "truthy")})
devrule("hba-unknown-aspm", ["P3", "C1"], ["hba"], ["unknown"], "PC2", "medium",
  "{item.d.label}: SAS/RAID controller (link state not read)",
  "SAS HBAs of this class usually report no L1 and hold the package at PC2",
  "The link state was not available, but posted lspci output for LSI SAS2008/2308/3008 cards shows no L1 in nearly every case. Confirm with the LnkCap line.",
  "LSI card removed: C2/40 W -> C7/13 W.", ["hba1", "hba2", "hba_counter"], [HW], "data_path", "hardware_swap", draw=[8, 13],
  question="Is my LSI HBA costing 10-27 W?")
devrule("realtek-l1-off", ["P2"], ["nic_realtek"], ["l1_off", "no_l1_hw"], "PC3", "high",
  "{item.d.label}: Realtek NIC with ASPM off",
  "the NIC's link stays in L0, holding the package at PC3",
  "The in-kernel r8169 driver disables L1 on most Realtek chips on purpose (stability), and the out-of-tree r8125 builds often ship with aspm=0. Capable hardware (LnkCap L1) with LnkCtl Disabled is a driver or BIOS policy, so it can be changed; risk: some users lost throughput (up to 5x) after forcing it.",
  "RTL8125B PCIe card removed: about 35 W -> 25 W, C2 -> C6; `options r8125 aspm=1`: C3 -> C6.",
  ["rtl1", "rtl2", "rtl_kernel", "rtl_pt", "rtl_aspm1"],
  [{"tool": "Unraid: Tools > System Drivers", "how": "for the out-of-tree r8125/r8168 drivers: `options r8125 aspm=1` (or r8168) in the driver's modprobe options, saved to /boot/config/modprobe.d/, then reboot"}, ASPMH, BIOS("Native ASPM on"), HW],
  "recoverable", "boot_param_or_go", question="Is my Realtek NIC blocking C-states?",
  extra=[NOT_FADT, NOT(fact("item.d.parent_no_l1", "truthy")),
         # the r8125 rules below take an l1_off link with the plugin or aspm=1; a link without L1 in hardware stays here (U13)
         NOT(ALL(fact("item.d.aspm_state", "eq", "l1_off"), fact("item.driver", "eq", "r8125"), ANY(fact("d.r8125_plugin", "truthy"), fact("d.r8125_aspm1", "truthy"))))])
R8125 = ["rtl_aspm1", "r8125_mk", "r8125_def", "r8125_probe", "r8125_param", "sysdrv"]
devrule("realtek-r8125-aspm0", ["P2"], ["nic_realtek"], ["l1_off"], "PC3", "high",
  "{item.d.label}: the r8125 driver switched ASPM off",
  "the NIC's link stays in L0, holding the package at PC3",
  "The NIC can sleep (LnkCap offers L1), but its driver turned that off. The r8125 driver from the Realtek driver plugin is built with CONFIG_ASPM = n, so its aspm option defaults to 0, and with aspm=0 the driver switches L0s, L1 and clock power management off for its link when it loads. No r8125 option with aspm=1 was found in /boot/config/modprobe.d/r8125.conf. The plugin itself has no setting for this; Unraid's System Drivers page sets driver options. The root port above the NIC (its BIOS setting) must allow ASPM too: if its LnkCtl also says Disabled, enable ASPM for that port in the BIOS as well.",
  "`options r8125 aspm=1`: a Raptor Lake B760 went from C3 to C6.",
  R8125, [SYSDRV, BIOS("allow ASPM on the PCIe root port the NIC hangs on (often 'PCH PCIe ASPM' / 'Native ASPM')")],
  "recoverable", "boot_param_or_go", question="Is my Realtek NIC blocking C-states?",
  extra=[NOT_FADT, fact("item.driver", "eq", "r8125"), fact("d.r8125_plugin", "truthy"), NOT(fact("d.r8125_aspm1", "truthy")), NOT(fact("item.d.parent_no_l1", "truthy"))])
devrule("realtek-r8125-aspm1-still-off", ["P2"], ["nic_realtek"], ["l1_off"], "PC3", "medium",
  "{item.d.label}: aspm=1 is set for r8125, the link still has ASPM off",
  "the NIC's link stays in L0, holding the package at PC3",
  "/boot/config/modprobe.d/r8125.conf sets aspm=1, yet LnkCtl still shows ASPM Disabled. Either the server has not been rebooted since the option was saved (the driver reads it when it loads), or the root port above the NIC does not allow ASPM: its LnkCtl is in the evidence line. A root port with ASPM Disabled is set by the BIOS.",
  "`options r8125 aspm=1`: a Raptor Lake B760 went from C3 to C6.",
  R8125, [{"tool": "reboot", "how": "if the option was saved since the last boot"}, BIOS("allow ASPM on the PCIe root port the NIC hangs on (often 'PCH PCIe ASPM' / 'Native ASPM')")],
  "recoverable", "bios_change", question="Is my Realtek NIC blocking C-states?",
  extra=[NOT_FADT, fact("item.driver", "eq", "r8125"), fact("d.r8125_aspm1", "truthy"), NOT(fact("item.d.parent_no_l1", "truthy"))])
devrule("realtek-port-no-aspm", ["P2"], ["nic_realtek"], ["l1_off"], "PC3", "high",
  "{item.d.label}: the port above it offers no ASPM L1, so the NIC's link cannot sleep",
  "the NIC's link stays in L0, holding the package at PC3",
  PORT_WHY + " The NIC driver's aspm option comes after the port: with the port at 'not supported' it changes nothing, so it is not suggested here. Note: the r8126 and r8127 drivers keep L0s off even with aspm=1.",
  PORT_EX,
  ["rtl1"] + PORT_SRC, PORT_FIX(" Where the setup has no such setting, a BIOS update may bring one; a NIC on another port comes after that."),
  "recoverable", "bios_change", question="Is my Realtek NIC blocking C-states?",
  extra=[NOT_FADT, fact("item.d.parent_no_l1", "truthy")])   # all l1_off states of a Realtek NIC behind such a port, as before
devrule("realtek-behind-fadt", ["P2"], ["nic_realtek"], ["l1_off", "no_l1_hw"], "PC3", "medium",
  "{item.d.label}: Realtek NIC with ASPM off (also needs the BIOS change above)",
  "the NIC's link stays in L0",
  "The firmware has not handed ASPM control to Linux (see the evidence in the first finding: the FADT flag or the kernel's 'OS doesn't have ASPM control' line). Then no driver can enable it, and the r8125 aspm option would change nothing. Once the BIOS hands ASPM to the OS, check again: the port must offer ASPM, and only then does the driver's own default matter.",
  "r8125 logs 'can't disable ASPM; OS doesn't have ASPM control'.", ["rtl1", "rtl_kernel", "rtl_aspm1"],
  [BIOS("hand ASPM to the OS (often 'Native ASPM' on, or a BIOS update); until then the r8125 aspm option changes nothing, so it is not suggested")], "recoverable", "boot_param_or_go",
  extra=[FW_OWNS], question="Is my Realtek NIC blocking C-states?")
devrule("realtek-unknown", ["P2"], ["nic_realtek"], ["unknown"], "PC3", "medium",
  "{item.d.label}: Realtek NIC (link state not read)",
  "Realtek NICs are the most reported package blocker on Unraid",
  "About 60 posts in the powertop thread name a Realtek NIC; most show ASPM off or ineffective. Read its LnkCtl line to confirm.",
  "Realtek NIC disabled: 30 W -> 18 W C8.", ["rtl_pt", "rtl2"], [{"tool": "lspci", "how": "read the NIC's and its port's LnkCap/LnkCtl lines first (Tools > System Devices lists the address); the next check then says which fix applies"}, HW],
  "recoverable", "boot_param_or_go", extra=[fact("d.pkg.shallow", "truthy")], question="Is my Realtek NIC blocking C-states?")
devrule("realtek-enabled-shallow", ["P2"], ["nic_realtek"], ["l1_on"], "PC6", "low",
  "{item.d.label}: Realtek NIC reports ASPM enabled, package still shallow",
  "lspci 'ASPM Enabled' on a Realtek NIC does not prove it lets the package go deep",
  "Several users had LnkCtl 'L1 Enabled' on the Realtek NIC and still stayed at C3/C6 until the NIC was disabled or the vendor driver changed.",
  "enabled yet C3/C6 (powertop thread p28, p36).", ["rtl_enabled_lies"], [{"tool": "BIOS", "how": "disable the NIC for one test boot (if another NIC exists) and compare"}],
  "recoverable", "bios_change", extra=[fact("d.pkg.shallow", "truthy")], named=False)
devrule("igc-link-up", ["P2"], ["nic_igc"], None, "PC6", "medium",
  "{item.d.label}: Intel I225/I226 (igc)",
  "with the cable plugged in, I225/I226 NICs hold the package at C3-C6 on many boards",
  "Several threads show C3 with link up and C10 with the cable pulled, on every OS. No fix is known; runtime PM on igc also hung systems before kernel 6.11.",
  "cable plugged 12 W C3 vs unplugged 5 W C10; I226-V card vs onboard I219: +4-6 W.", ["igc1", "igc_pm"],
  [HW, {"tool": "none", "how": "unresolved upstream; an onboard I219 or a different NIC"}], "recoverable", "hardware_swap", question="Is my NIC blocking C-states?",
  extra=[NOT(fact("item.d.link_down", "truthy"))])   # U12: a port with no cable (operstate down) is the C10 case, not a blocker
devrule("sata-card-no-l1", ["P4", "P1"], ["sata_card"], ["no_l1_hw", "l1_off"], "PC3", "high",
  "{item.d.label}: add-on SATA controller without ASPM",
  "the controller's link stays in L0, holding the package at PC3",
  "ASM1061/1062 and JMB58x report 'ASPM not supported' or come up Disabled; ASM1166 needs firmware 211108 or later. Moving disks to the onboard ports and disabling the card in the BIOS removes it.",
  "third-party SATA disabled -> 'hit C6 for the first time'; JMB582 -> ASM1166: 55 W -> 45-47 W.", ["p1", "p4", "p4_jmb"],
  [BIOS("disable the third-party SATA controller once its disks moved"), {"tool": "vendor firmware", "how": "ASM1166 firmware update"}, HW], "data_path", "hardware_swap",
  question="Is my SATA card the limiter / safe for LPM?", extra=[NOT(ONB)])
devrule("sata-card-jmb-unknown", ["P4"], ["sata_card"], ["unknown"], "PC3", "medium",
  "{item.d.label}: add-on SATA controller (link state not read)",
  "JMicron and older ASMedia controllers hold the package at C3 in nearly every report",
  "Read its LnkCap/LnkCtl to confirm; ASM1166 with current firmware is the exception.", "JMB585 card: package C3; ASM1166: C8 (same board).",
  ["p4_jmb", "p4"], [HW], "data_path", "hardware_swap", extra=[fact("item.d.vendor", "in", ["197b", "1b21"]), NOT(ONB)])
# the same controllers soldered on a NAS board (user report 2026-12-12: the AS6706T's ASM1166 was called an add-on card
# with "move the disks, disable it in the BIOS" and "ASM1166 firmware update"). The finding stays; the fixes are the maker's
devrule("sata-onboard-no-l1", ["P4", "P1"], ["sata_card"], ["no_l1_hw", "l1_off"], "PC3", "high",
  "{item.d.label}: on-board SATA controller of the {item.d.onboard_unit} without ASPM",
  "the controller's link stays in L0, holding the package at PC3",
  "This controller is part of the board of the {item.d.onboard_unit} and carries its {item.d.onboard_bays} drive bays. The unit has no other SATA ports to move the drives to, and switching the controller off or replacing it would take every bay away, so neither is suggested. Its link does not use ASPM L1 (the LnkCap and LnkCtl line above: not offered, or offered and off), which holds the package at PC3. The update route named here is the maker's own (Fix via); whether that update changes the controller's own firmware is for the maker to say.",
  "JMB585 +8 W vs ASM1166 +2 W for 4 drives on the chipset slot (C3 vs C8).", ["p4", "p4_jmb", "asustor_bios"],
  [{"tool": "vendor firmware", "how": "{item.d.fw_route}"}, {"tool": "none", "how": "no hardware change: the controller carries every drive bay of the unit"}],
  "data_path", "vendor_firmware", question="Is my NAS's own SATA controller the limiter / safe for LPM?", extra=[ONB, NOT(FWCUR), NOT(PORT_OFF)])
# the controller offers L1 and its root port reports none: the port's ASPM setting in the unit's firmware setup, whatever the
# BIOS version (F125: this link was called "nothing to do on this unit" next to "fixing all 4 together moves the package")
devrule("sata-onboard-port-aspm-off", ["P4", "P1"], ["sata_card"], ["l1_off"], "PC3", "high",
  "{item.d.label}: on-board SATA controller of the {item.d.onboard_unit}; the port above it offers no ASPM L1",
  "the controller's link stays in L0, holding the package at PC3",
  "This controller is part of the board of the {item.d.onboard_unit} and carries its {item.d.onboard_bays} drive bays, so it stays where it is. " + PORT_WHY
  + " Every drive bay hangs on this link, so the change is checked with the array stopped (see the fix).",
  PORT_EX, ["p4"] + PORT_SRC,
  PORT_FIX(before="first set Settings > Disk Settings > Enable auto start to No, so the array stays stopped after the reboot. Then, ",
           after=" With the array still stopped, check that Main lists every drive and that the system log shows no link or AER errors for the controller. If a drive is missing or errors show, set the port back before starting the array. Afterwards set Enable auto start back to what it was."),
  "data_path", "bios_change", question="Is my NAS's own SATA controller the limiter / safe for LPM?", extra=[ONB, PORT_OFF])
# the same controller when the unit already runs the newest BIOS the maker's route gives (DMI bios_version, 2026.12.12c): no update
# to offer, so nothing to change; the finding stays so the cap is explained (worth: nothing to do)
devrule("sata-onboard-no-l1-current", ["P4", "P1"], ["sata_card"], ["no_l1_hw", "l1_off"], "PC3", "high",
  "{item.d.label}: on-board SATA controller of the {item.d.onboard_unit} without ASPM",
  "the controller's link stays in L0, holding the package at PC3",
  "This controller is part of the board of the {item.d.onboard_unit} and carries its {item.d.onboard_bays} drive bays. The unit has no other SATA ports to move the drives to, and switching the controller off or replacing it would take every bay away, so neither is suggested. Its link does not use ASPM L1 (the LnkCap and LnkCtl line above: not offered, or offered and off), which holds the package at PC3. The maker's update has nothing left to give: {item.d.fw_note}.",
  "JMB585 +8 W vs ASM1166 +2 W for 4 drives on the chipset slot (C3 vs C8).", ["p4", "p4_jmb", "asustor_bios"],
  [{"tool": "none", "how": "no hardware change: the controller carries every drive bay of the unit"}],
  "none", None, question="Is my NAS's own SATA controller the limiter / safe for LPM?", extra=[ONB, FWCUR, NOT(PORT_OFF)], nothing_left=True)
devrule("sata-onboard-unknown", ["P4"], ["sata_card"], ["unknown"], "PC3", "medium",
  "{item.d.label}: on-board SATA controller of the {item.d.onboard_unit} (link state not read)",
  "JMicron and older ASMedia controllers hold the package at C3 in nearly every report",
  "The link state was not read. This controller is part of the board of the {item.d.onboard_unit} and carries its drive bays, so it cannot be moved or replaced. An ASM1166 whose firmware offers L1 is the exception among these controllers; its LnkCap/LnkCtl lines say which case this is.",
  "JMB585 card: package C3; ASM1166: C8 (same board).", ["p4_jmb", "p4"],
  [{"tool": "lspci", "how": "read the controller's LnkCap and LnkCtl lines (lspci -vv -s {item.bdf}); the next check then says whether its link has L1"}],
  "none", None, extra=[fact("item.d.vendor", "in", ["197b", "1b21"]), ONB], question="Is my NAS's own SATA controller the limiter / safe for LPM?")
devrule("cpu-lanes-no-l1", ["C3", "X3"], ["nvme", "gpu", "gpu_nvidia", "sata_card", "hba", "nic", "nic_10g", "nic_realtek", "nic_igc", "other", "multimedia"], ["no_l1_hw", "l1_off", "unknown"], "PC2", "high",
  "{item.d.label}: on CPU PCIe lanes",
  "a device on the CPU's own PCIe lanes that is not in L1 holds the package at PC2-PC3 on Intel 12th-14th gen desktops",
  "The device is wired straight to the CPU (see Where above), not through the chipset. On Intel 12th-14th gen desktops the CPU's own PCIe ports (the x16 slot and usually the first M.2 socket) gate the package more strictly than chipset ports: a device there without L1 holds it at PC2, and Multi-VC on those ports caps it at PC2 as well. Moving the device to a chipset-attached slot or M.2 socket is the fix users confirmed; the board manual's block diagram shows which ones are.",
  "CPU-lane NVMe added: 17 W -> 25-29 W C2; NVMe moved to a chipset M.2 slot: C10.", ["c3a", "c3b", "c3_pt", "x3"],
  [{"tool": "hardware", "how": "{item.d.move}"}, BIOS("Multi-VC off, where offered")],
  "recoverable", "hardware_swap", extra=[fact("item.d.cpu_lanes", "truthy"), NOT(ONB)], question="Is a card/NVMe in a CPU-attached slot capping me?")
# the same for a controller on a NAS board (kit enclosure profile): it cannot be moved, so the reason, the fixes and the effort
# leave the move out (CodeRabbit 2026-12-12 on c55804b: the shared reason still said moving was the fix)
devrule("cpu-lanes-onboard", ["C3", "X3"], ["sata_card", "hba", "nic", "nic_10g", "nic_realtek", "nic_igc", "other"], ["no_l1_hw", "l1_off", "unknown"], "PC2", "high",
  "{item.d.label}: on CPU PCIe lanes, part of the board of the {item.d.onboard_unit}",
  "a device on the CPU's own PCIe lanes that is not in L1 holds the package at PC2-PC3 on Intel 12th-14th gen desktops",
  "The controller is wired straight to the CPU (see Where above) and is part of the board of the {item.d.onboard_unit}, so it cannot be moved to a chipset port. On Intel 12th-14th gen desktops the CPU's own PCIe ports gate the package more strictly than chipset ports: a device there without L1 holds it at PC2, and Multi-VC on those ports caps it at PC2 as well. Multi-VC off in the BIOS, where the board offers it, is the setting left to try.",
  "CPU-lane NVMe added: 17 W -> 25-29 W C2; NVMe moved to a chipset M.2 slot: C10.", ["c3a", "c3b", "c3_pt", "x3"],
  [BIOS("Multi-VC off, where offered"), {"tool": "none", "how": "{item.d.move}"}],
  "recoverable", "bios_change", extra=[fact("item.d.cpu_lanes", "truthy"), ONB], question="Is a card/NVMe in a CPU-attached slot capping me?")
devrule("cpu-lanes-shallow", ["C3", "X3"], ["nvme", "gpu", "gpu_nvidia", "sata_card", "hba", "nic", "nic_10g", "other"], ["l1_on"], "PC3", "medium",
  "{item.d.label}: on CPU PCIe lanes while the package stays shallow",
  "even with L1 on, CPU-attached devices hold the package at C3-C6 on some boards",
  "Reports show CPU-slot devices with ASPM enabled still capping the package (Multi-VC, L1 substates off on CPU ports). Not universal: other boards reach C10 with a CPU-slot SSD.",
  "ASM1166 in the CPU x16 slot: C3; same card in a chipset slot: C6.", ["x3", "c3a"], [{"tool": "hardware", "how": "{item.d.move}"}],
  "recoverable", "hardware_swap", extra=[fact("item.d.cpu_lanes", "truthy"), fact("d.pkg.shallow", "truthy"), NOT(ONB)])
# three readings, three answers (F125): the drive's own LnkCap has no L1 = the drive (a part change); the drive offers L1 and
# its root port reports none = the port's firmware setting; both offer L1 and the link is off = a setting or policy
devrule("nvme-no-l1", ["P5", "X2"], ["nvme"], ["no_l1_hw"], "PC3", "high",
  "{item.d.label}: NVMe drive without ASPM L1",
  "the drive's link stays in L0, holding the package at PC3",
  "The drive's own LnkCap lists no L1 (see the evidence line), so no setting can switch it on for this link. Some NVMe controllers lack working ASPM; the model decides. Swapping the drive is the confirmed fix in the threads.",
  "Lexar/no-name NVMe -> Samsung 970 Evo Plus: C2 -> C10; KC3000 -> 990 Pro: 5-7 W.", ["x2"], [HW], "recoverable", "hardware_swap",
  extra=[NOT_FADT, NOT(fact("item.d.cpu_lanes", "truthy"))], question="Is my NVMe blocking deep states (ASPM/APST)?")
devrule("nvme-port-aspm-off", ["P5", "X2"], ["nvme"], ["l1_off"], "PC3", "high",
  "{item.d.label}: NVMe drive behind a port that offers no ASPM L1",
  "the drive's link stays in L0, holding the package at PC3",
  PORT_WHY, PORT_EX, PORT_SRC,
  PORT_FIX(" Where the setup has no such setting, a BIOS update may bring one; another M.2 socket or slot comes after that."),
  "recoverable", "bios_change", extra=[NOT_FADT, NOT(fact("item.d.cpu_lanes", "truthy")), PORT_OFF], question="Is my NVMe blocking deep states (ASPM/APST)?")
devrule("nvme-l1-off", ["P5", "X2"], ["nvme"], ["l1_off"], "PC3", "high",
  "{item.d.label}: NVMe drive with ASPM L1 switched off on its link",
  "the drive's link stays in L0, holding the package at PC3",
  "LnkCtl shows ASPM Disabled on this link, and neither end rules L1 out (LnkCap of the drive: {item.aspm_cap}; of the port above it, {item.d.parent_desc}: {item.d.parent_aspm_cap}). A value shown as unknown could not be read: read it with lspci -vv before changing anything. With the kernel's default ASPM policy a link stays the way the firmware left it, so this is a firmware setting or a policy and it can change. {d.aspm_control_note}",
  "every NVMe and the NIC at 'ASPM Disabled' although LnkCap lists L1.", ["k_aspm_both", "gad_c1"],
  [BIOS("ASPM for the port or slot of this drive ({item.root_port}): note its value, set L1 or Auto, save, reboot, check LnkCtl again. Undo: set it back to the value it had"), ASPMH],
  "recoverable", "bios_change", extra=[NOT_FADT, NOT(fact("item.d.cpu_lanes", "truthy")), NOT(PORT_OFF)], question="Is my NVMe blocking deep states (ASPM/APST)?")
devrule("nic10g-no-l1", ["P6"], ["nic_10g"], ["no_l1_hw", "l1_off", "unknown"], "PC3", "medium",
  "{item.d.label}: 10G NIC",
  "10G NICs without working ASPM hold the package at C3, and draw 5-10 W themselves",
  "Aquantia and older Intel 10G cards report no L1 or need firmware; an active 10G link 'never allows sleep states' (mgutt).",
  "X710 with ASPM: -4 W; Aquantia: C3 only.", ["p6"], [HW], "recoverable", "hardware_swap", extra=[NOT_FADT, NOT(fact("item.d.cpu_lanes", "truthy"))],
  draw=[5, 10], question="Does my 10G NIC/link cap C-states?")
devrule("other-no-l1", ["P1", "C1"], ["nic", "usb_ctrl", "wifi", "other", "gpu", "multimedia", "bmc"], ["no_l1_hw", "l1_off"], "PC3", "medium",
  "{item.d.label}: link without ASPM L1",
  "this link stays in L0 and holds the package at PC3",
  "Every PCIe endpoint must allow L1 for the chipset to sleep. LnkCap without L1 is the hardware; LnkCap with L1 but LnkCtl Disabled is a driver or BIOS policy and can change.",
  "ASM1061 'ASPM not supported' disabled in BIOS: first time C6.", ["p1", "gad_c1"], [ASPMH, BIOS("ASPM for this slot / Native ASPM"), HW],
  "recoverable", "bios_change", extra=[NOT_FADT, NOT(fact("item.d.cpu_lanes", "truthy"))], question="Which link has ASPM off, and can it be turned on?")
devrule("multimedia-card", ["P8"], ["multimedia"], None, "PC3", "medium",
  "{item.d.label}: TV tuner / capture card",
  "tuner and capture cards rarely idle; about 5-10 W plus a package cap",
  "Old PCIe 1.1 tuners 'still take ~5W' even with ASPM forced.", "TBS DVB card: about 10 W while recording.", ["p1"], [HW],
  "none", "hardware_swap", draw=[5, 10], question="Does my tuner/capture card never idle?")
devrule("bmc-present", ["X5"], ["bmc"], None, "PC10", "medium",
  "{item.d.label}: BMC / IPMI",
  "a BMC draws 4-8 W whatever the host does",
  "The BMC runs its own processor all the time.", "'IPMI (BMC) which draw around 4-5W'; 'it takes another 7 to 8 Watts'.", ["x5"],
  [{"tool": "none", "how": "inherent to the board"}], "none", "hardware_swap", draw=[4, 8], question="How much does my BMC/IPMI cost?")

rule("30-pcie.json", id="vfio-gpu", catalog=["G2", "G1"], layer="gpu", question="Does a GPU bound to VFIO cost idle power?",
  foreach=DEVS, condition=ALL(fact("item.d.kind", "in", ["gpu", "gpu_nvidia"]), fact("item.driver", "eq", "vfio-pci")),
  title="{item.d.label} is bound to vfio-pci (no driver manages its power)", subject="{item.d.label}", evidence=["driver: {item.driver}; runtime PM: {item.runtime_control}/{item.runtime_status}"],
  effect={"kind": "device_draw", "watts": [20, 60], "text": "with no driver loaded the card never drops to its idle power state"},
  confidence="medium",
  explanation={"reason": "vfio-pci holds the card for a VM; while no VM runs, nothing puts it into a low-power state.", "example": "RX 6800 VFIO-bound: about 100 W; with amdgpu loaded: about 40 W."},
  sources=S("vfio"), fix_via=[{"tool": "VM Manager / Tools > System Devices", "how": "unbind when unused, or keep a VM using it running"}], risk="none", effort="unraid_setting")
rule("30-pcie.json", id="nvidia-p0", catalog=["G1"], layer="gpu", question="Is my NVIDIA GPU stuck in P0?",
  condition=ANY(fact("gpu.nvidia_pstate", "eq", "P0"), ALL(fact("gpu.nvidia_driver_loaded", "truthy"), fact("gpu.nvidia_persistenced_running", "falsy"))),
  title="NVIDIA GPU may idle in P0 (nvidia-persistenced not running)",
  evidence=["nvidia driver loaded: {gpu.nvidia_driver_loaded}; nvidia-persistenced running: {gpu.nvidia_persistenced_running}; posted state: {gpu.nvidia_pstate}"],
  effect={"kind": "device_draw", "watts": [8, 24], "text": "a headless card left in P0 draws 12-24 W more than in P8"},
  confidence="medium",
  explanation={"reason": "Without a persistent client the driver re-initialises the card and leaves it in P0 between uses.", "example": "P2000: 'P0 to P8 and 20W --> 8W' after nvidia-persistenced."},
  sources=S("g1"), fix_via=[{"tool": "User Scripts", "how": "run nvidia-persistenced at array start (ich777's advice)",
    "apply": APPLY("nvidia-persistenced", "nvidia-smi --query-gpu=pstate,power.draw --format=csv", "P8 and a lower power.draw after a minute idle", "kill $(pidof nvidia-persistenced)",
                   "8-24 W for a card left in P0 (posted: a P2000 went from 20 W to 8 W)")}], risk="none", effort="boot_param_or_go")
rule("30-pcie.json", id="forced-aspm-risk", catalog=["P7"], layer="risk", question="Did forcing ASPM break my HBA/NIC?",
  # U14 (2026-12-11): the AER lines must name the storage controller itself (a NIC's AER says nothing about an HBA), and
  # a link reset must be on a SATA port that has a drive; the global counts alone are not enough
  condition=ANY(ALL(fact("syslog_counts.aer", "gt", 0), cnt(DEVS, ALL(fact("item.d.kind", "in", ["hba", "sata_card"]), fact("item.d.aspm_state", "eq", "l1_on"), fact("item.d.aer_logged", "truthy")))),
                ALL(fact("d.hard_reset_drive_ports", "gt", 0), cnt("d.sata", fact("item.policy", "in", ["med_power_with_dipm", "min_power", "medium_power"])))),
  title="Link errors with power saving on a storage path",
  evidence=["AER corrected/uncorrected lines: {syslog_counts.aer}, from: {d.aer_devices}; 'hard resetting link': {syslog_counts.hard_resetting_link}, on SATA ports with a drive: {d.hard_reset_drive_ports_text}"],
  effect={"kind": "risk", "text": "power saving on a storage link that logs errors can drop disks from the array"},
  confidence="medium",
  explanation={"reason": "Forced ASPM or SATA LPM on HBAs and cheap SATA controllers has disabled array disks. Errors already in the log raise the risk class before anything else is suggested.", "example": "'so many array errors it disabled 2 of my disks'"},
  sources=S("p7", "p4"), fix_via=[{"tool": "the tool that forced it", "how": "undo in ASPM Helper / autotweak / go file"}], risk="data_path", effort="existing_plugin")

# ---------------------------------------------------------------- 40 SATA
rule("40-sata.json", id="sata-lpm-off", catalog=["X1"], layer="sata", question="Is SATA link power management off?",
  condition=ALL(cnt("d.sata", ALL(fact("item.policy", "in", ["max_performance", "keep_firmware_settings"]), fact("item.d.controller_kind", "in", ["sata_onboard"]), fact("item.usb", "falsy"))),
                NOT(fact("d.pkg.limit_state", "in", ["C0", "PC2", "PC3"]))),
  title="SATA link power management is off on onboard SATA ports",
  evidence=["policies: {d.sata_policies}", "autotweak SATA_LINK_PM: {writers.autotweak.sata_link_pm} (installed: {writers.autotweak.installed}); Unraid's kernel default is keep_firmware_settings (CONFIG_SATA_MOBILE_LPM_POLICY=0)", "{d.sata_writer}"],
  effect={"kind": "pkg_cap", "cap": "PC6", "text": "an active SATA link keeps the chipset awake: package PC6 instead of PC8-PC10"},
  confidence="medium",
  explanation={"reason": "The kernel keeps the firmware's setting unless something writes the policy; with links at max_performance the chipset cannot reach its deepest state. Ports that report 'not supported' or are empty are noise. Ports a BIOS flags as hot-plug refuse the write.",
               "example": "two SATA hosts with HDDs set to med_power_with_dipm: 17 W C6 -> 12 W C10."},
  sources=S("x1", "x1_doc", "gad_c1"), fix_via=[AT("SATA link power management = med_power_with_dipm (it skips unsupported ports)"), BIOS("Aggressive LPM Support on")],
  risk="recoverable", effort="existing_plugin")
rule("40-sata.json", id="sata-lpm-hotplug", catalog=["P4", "X1", "C4"], layer="sata", question="Why does the SATA LPM write fail?",
  condition=fact("d.sata_ext_actionable", "gt", 0),
  title="{d.sata_ext_actionable} SATA ports with a drive are flagged external/hot-plug, so their links never sleep",
  evidence=["{d.sata_ext_text}"], table="d.sata_ext_table",
  effect={"kind": "pkg_cap", "cap": "PC6", "text": "the kernel does not enable link power management on ports marked external, so those links stay awake"},
  confidence="medium",
  explanation={"reason": "When the firmware or the controller marks a SATA port hot-plug capable or external (eSATA), the Linux AHCI driver leaves link power management off on it, because the AHCI specification lists a conflict between LPM and noticing a drive being pulled. The boot log shows such a port with 'lpm-pol N ext', and a later write of a power policy is refused. For an internal drive that stays in place, the hot-plug flag only costs power. The table lists each flagged port with its drive and controller.",
               "example": "Onboard SATA with Hot Plug on for every port in the BIOS: all links at max_performance; Hot Plug off for the internal drives: the links sleep and the package goes deeper."},
  sources=S("k_ahci_ext", "k_ahci_mark", "k_lpm_pol", "k_lpm_store", "k_mask_ext", "t35"),
  fix_via=[BIOS("onboard ports: switch 'Hot Plug' (or 'External SATA') off for each port with an internal drive. Undo: switch it on again. Without it a drive can still be changed with the server off"),
           {"tool": "Main > Flash > Syslinux configuration", "how": "for an add-in card's ports, or the bays of a NAS board's own controller, with internal drives that stay in place (not a swap bay you use): the boot parameter ahci.mask_port_ext=<PCI address>=<port mask> tells the driver to ignore the flag (see the kernel source in Sources). Undo: remove the parameter and reboot"}],
  risk="recoverable", effort="bios_change")
# M13 (2026-12-11): a link up without a drive in use is said, neutrally and without watts: a detached drive may have been
# taken out on purpose, and an enclosure bridge also answers on an empty bay
rule("40-sata.json", id="sata-link-no-drive", catalog=["C4"], layer="sata", question="Which SATA ports have a link but no drive in use?",
  condition=fact("d.sata_nodrive_count", "gt", 0),
  title="{d.sata_nodrive_count} SATA ports have a link but no drive in use",
  evidence=["ports: {d.sata_nodrive_ports}", "a drive the kernel detached on: {d.sata_detached}"],
  effect={"kind": "info", "text": "ports {d.sata_nodrive_ports}; a drive the kernel detached: {d.sata_detached}; these are not part of the readings above"},
  confidence="medium",
  explanation={"reason": "The kernel keeps a link up when something answers on the port: a drive it detached (its syslog says 'detaching' and names the model) or an enclosure's own bridge on an empty bay. If you removed the drive, nothing to do; if not, check its cable and power.",
               "example": "4 drives detached in a 16-bay enclosure after 'model number mismatch' lines, 3 empty bays answered by the enclosure's bridge: 7 ports with a link and no drive."},
  sources=S("k_same_dev", "k_detach"), fix_via=[{"tool": "none", "how": "if you removed the drive, nothing to do; if not, check its cable and power, then Main shows it again"}], risk="none")
rule("40-sata.json", id="sata-hotplug-enclosure", catalog=["C4"], layer="sata", question="Why does the SATA LPM write fail?",
  condition=ALL(fact("d.sata_ext_expected", "gt", 0)),
  title="{d.sata_ext_expected} enclosure SATA ports are flagged hot-plug: expected, no action",
  evidence=["ports of a SATA controller card that serves an external enclosure (several SATA controllers behind one PCIe switch)"], table="d.sata_ext_table",
  effect={"kind": "info", "text": "their links stay awake; that is the price of an enclosure that takes drives in and out"},
  confidence="medium",
  explanation={"reason": "An enclosure's ports are meant for drives that come and go, so the hot-plug flag is right there. The kernel then leaves link power management off on them. Nothing to change: the drives' own spin-down is where an enclosure saves power.",
               "example": "A 16-bay JBOD on a host card with four 4-port SATA controllers: every port 'lpm-pol 1 ext'."},
  sources=S("k_ahci_ext", "k_lpm_pol"), fix_via=[{"tool": "none", "how": "no action"}], risk="none")

# ---------------------------------------------------------------- 50 disks
rule("50-disks.json", id="spindown-never", catalog=["S1"], layer="disks", question="Why does this disk never spin down?",
  condition=ALL(fact("unraid.spindown_delay_default", "eq", 0), fact("d.hdd_count", "gt", 0)),
  title="Spin-down is set to Never: {d.hdd_count} hard disks spin all the time",
  evidence=["Settings > Disk Settings: default spin down delay = Never (spindownDelay=0)", "spin-ups in the syslog: {syslog_counts.spinning_up}; spin-downs: {syslog_counts.spinning_down}: there are no wake events to attribute"],
  effect={"kind": "disk_never_sleeps", "text": "each spinning 3.5-inch HDD draws 3-7 W instead of 0.3-1.2 W in standby"},
  confidence="high",
  explanation={"reason": "With 'Never', Unraid sends no spin-down, so the question is not who wakes the disks but which ones could sleep. The quiet ones (no I/O in the window) are priced below.",
               "example": "'it was set to never and I have now changed this to 15 mins'."},
  sources=S("s1", "s1_blog"), fix_via=[UNR("Settings > Disk Settings > Default spin down delay (and per disk on Main > Disk N)")], risk="none", effort="unraid_setting")
rule("50-disks.json", id="spindown-never-per-disk", catalog=["S1"], layer="disks", question="Why does this disk never spin down?",
  foreach="d.hdds", condition=fact("item.d.override", "eq", 0),
  title="{item.name}: spin-down set to Never for this disk only", subject="{item.name}",
  evidence=["/boot/config/disk.cfg diskSpindownDelay.{item.d.slot}=0 (the default is {unraid.spindown_delay_default} min)"],
  effect={"kind": "disk_never_sleeps", "text": "this disk never spins down"},
  confidence="high",
  explanation={"reason": "A per-disk override wins over the default. A SMART test can leave 'Never' behind.", "example": "'Somehow it was set to never. Changed it to Default and it immediately spun down.'"},
  sources=S("s1"), fix_via=[UNR("Main > Disk N > Spin down delay = Use default")], risk="none", effort="unraid_setting")
rule("50-disks.json", id="reconstruct-write", catalog=["S3"], layer="disks", question="Why do ALL disks wake on one write?",
  condition=fact("unraid.md_write_method", "in", ["1", "reconstruct"]),
  title="Reconstruct write (\"turbo write\") is on",
  evidence=["md_write_method = {unraid.md_write_method} (1 = reconstruct write)"],
  effect={"kind": "disk_wake", "text": "any write to the array reads every data disk and spins all of them up"},
  confidence="high",
  explanation={"reason": "Reconstruct write computes parity from all data disks instead of read-modify-write, so one write wakes the whole array. Faster writes, more spin-ups.",
               "example": "'one drive shows a write, all others show a similar read, and of course a parity write along with it' every ~15 s."},
  sources=S("s3"), fix_via=[UNR("Settings > Disk Settings > Tunable (md_write_method) = Auto or read/modify/write"), {"tool": "Auto Turbo Write Mode plugin", "how": "only when all disks already spin"}], risk="none", effort="unraid_setting")
rule("50-disks.json", id="system-share-array", catalog=["S2", "A8"], layer="disks", question="Is appdata/docker.img/system on the array keeping disks up?",
  condition=ANY(fact("unraid.shares.system.use_cache", "in", ["no", "yes"]), fact("unraid.shares.appdata.use_cache", "in", ["no", "yes"]),
                fact("unraid.docker_image", "re", "^/mnt/disk[0-9]+/"), fact("unraid.libvirt_image", "re", "^/mnt/disk[0-9]+/")),
  title="Container or VM data can live on array disks",
  evidence=["system share: use cache = {unraid.shares.system.use_cache} (pool {unraid.shares.system.pool}); appdata: {unraid.shares.appdata.use_cache}; domains: {unraid.shares.domains.use_cache}",
            "docker image: {unraid.docker_image}; libvirt image: {unraid.libvirt_image}"],
  effect={"kind": "disk_never_sleeps", "text": "a running container writes its image/appdata constantly; the disk holding it (and parity) never sleeps"},
  confidence="high",
  explanation={"reason": "'no' keeps the share on the array; 'yes' writes to the pool first and the mover then moves it to the array. Either way the docker image or appdata ends up on an array disk.",
               "example": "'Your system share is on disk1 ... your dockers are going to keep parity and disk1 spinning'."},
  sources=S("s2", "s2b"),
  # F9 (2026-12-11): the mover moves share files, it does not change a path set in Settings: each branch gets its own fix
  fix_via=[dict(UNR("Shares > system / appdata: primary storage = the pool, secondary = none (older: cache 'prefer' / 'only'), then run the mover with Docker and VMs stopped"),
                when=ANY(fact("unraid.shares.system.use_cache", "in", ["no", "yes"]), fact("unraid.shares.appdata.use_cache", "in", ["no", "yes"]))),
           {"tool": "Settings > Docker / Settings > VM Manager", "how": "the image path names an array disk (docker: {unraid.docker_image}; libvirt: {unraid.libvirt_image}), so the mover does not touch it. Stop Docker (and VMs), copy the file to a pool path and check the copy, set that path in Settings > Docker > Docker vDisk location (or Settings > VM Manager > Libvirt storage location), start the service, and delete the old file only once it runs from the new one",
            "when": ANY(fact("unraid.docker_image", "re", "^/mnt/disk[0-9]+/"), fact("unraid.libvirt_image", "re", "^/mnt/disk[0-9]+/"))}],
  risk="data_path", effort="unraid_setting")
rule("50-disks.json", id="read-smart-effect", catalog=["X14"], layer="measurement", question="Does 'read SMART' in the log mean SMART woke the disk?",
  condition=fact("syslog_counts.read_smart", "gt", 0),
  title="'read SMART' log lines ({syslog_counts.read_smart}) are an effect of a spin-up, not its cause",
  evidence=["syslog: {syslog_counts.read_smart} 'read SMART' lines"],
  effect={"kind": "guard", "text": "Unraid reads SMART right after it sees a disk spin up; something else woke the disk"},
  confidence="high", named=False,
  explanation={"reason": "emhttpd logs 'read SMART /dev/sdX' after detecting that a spun-down disk is up again. The reader that caused the spin-up is the thing to find.", "example": "'the smart messages are misleading. it's not the cause'."},
  sources=S("s4_effect"), fix_via=[UNSPIN], risk="none")
rule("50-disks.json", id="smart-poller-container", catalog=["S4", "A9"], layer="disks", question="Is a SMART/temperature poller waking disks?",
  condition=ALL(fact("containers", "contains_re", "scrutiny|netdata|telegraf|hddtemp|dash-?dot|glances|smartctl|prometheus-node|diskover|homeassistant|home-assistant"),
                ANY(fact("unraid.spindown_delay_default", "gt", 0), fact("unraid.spindown_delay_default", "missing"))),
  title="A container that polls disks is running: {d.pollers}",
  evidence=["containers: {d.pollers}"],
  effect={"kind": "disk_wake", "text": "a SMART or temperature poll that does not check standby first spins the disk up"},
  confidence="medium",
  explanation={"reason": "Scrutiny, netdata, telegraf/hddtemp, dash-dot (privileged) and the Home Assistant Unraid integration were each found waking disks; File Activity cannot see them (no file is opened).",
               "example": "'Scrutiny app will keep them spun up as it is testing the devices. Turning it off helped'."},
  sources=S("s4_scrutiny", "s4_netdata", "s4_poll"), fix_via=[{"tool": "the poller's settings", "how": "skip if in standby, longer interval, or exclude array disks"}, UNSPIN],
  discriminating_test="stop the container for a day and compare the spin-up count", risk="none", effort="unraid_setting")
# T7 (2026-12-11): {item.seen} = by (kind) on disk, share S, every N min only when known (Engine::wakerSeen); never a file path
def waker(id, cat, by_re, kind_re, title, reason, example, src, fixes, q):
    rule("50-disks.json", id=id, catalog=cat, layer="wakers", question=q, foreach="d.wakers",
      condition=ANY(fact("item.by", "re", by_re), fact("item.kind", "re", kind_re)) if kind_re else fact("item.by", "re", by_re),
      title=title, subject="{item.by}", evidence=["seen by {item.source}: {item.seen}"],
      effect={"kind": "disk_wake", "text": "wakes {item.disk}"}, confidence="high",
      explanation={"reason": reason, "example": example}, sources=S(*src), fix_via=fixes, risk="none", effort="unraid_setting")
waker("waker-torrent", ["A1"], "qbittorrent|deluge|transmission|rtorrent|rutorrent|bitmagnet|qbit", None, "{item.by} reads seeded files on {item.disk}",
  "A seeding client reads whichever disk holds the torrent's files whenever a peer asks.", "'if there are files on that disk that Qbittorrent is trying to seed, of course it's going to spin up that drive'",
  ["a1"], [{"tool": "Mover Tuning", "how": "keep the seeding set on the pool (ignore list)"}, UNSPIN], "Is qBittorrent/Deluge waking my disk?")
waker("waker-plex", ["A5"], "plex", None, "{item.by} opens media on {item.disk}", "Plex scheduled tasks (media analysis, thumbnails) read files on the array at fixed times.",
  "files opened 'exactly every 6 hours'", ["a5", "s2b"], [{"tool": "Plex settings", "how": "Scheduled Tasks and library thumbnail options; appdata on the pool"}], "Is Plex scanning/analysing on the array?")
waker("waker-arr", ["A6"], "sonarr|radarr|lidarr|bazarr|readarr|huntarr|prowlarr|whisparr", None, "{item.by} refreshes files on {item.disk}", "The *arr apps' scheduled refresh reads media files.",
  "'there is one that refreshes files on daily basis, this is the one that triggers reads'", ["a6"], [{"tool": "the app's Tasks settings", "how": "lengthen or disable the refresh task"}], "Is an *arr app refreshing files?")
waker("waker-mediaserver", ["X9", "A7"], "jellyfin|emby|nextcloud|immich|photoprism|syncthing", None, "{item.by} touches {item.disk}", "Media servers and indexers keep a database or scan files; on the array that disk never sleeps.",
  "'Jellyfin has database activity every ~30 seconds'", ["x9"], [UNR("Shares > appdata primary storage = pool")], "Is a media server DB heartbeat waking disks?")
waker("waker-smb", ["A2", "A3"], "smbd|explorer|windows|macos|finder", "smb", "SMB client {item.by} wakes {item.disk}", "A PC's Explorer, Quick Access pin or File History opens the share and reads the disk under it.",
  "'Windows added some of the sub folders of that share to my quick links'", ["a2"], [{"tool": "the client", "how": "remove the pinned folder / stop File History; Folder Caching for listings"}], "Is a PC waking disks?")
waker("waker-nfs-player", ["A4"], "zidoo|kodi|shield|player|nfs", "nfs", "Network player {item.by} wakes {item.disk}", "A media player with access to the share polls it even in standby.",
  "'With its access to the NFS shares deleted, problem goes away'", ["a4"], [{"tool": "share export settings", "how": "restrict the client"}], "Is a media player waking disks?")
waker("waker-poller", ["S4", "A9"], "scrutiny|netdata|telegraf|hddtemp|smartctl|dash|homeassistant|home assistant|snmp|autofan|unraid-api", None, "{item.by} polls {item.disk}", "A SMART/temperature poller sends commands to the disk without checking standby.",
  "'Scrutiny app will keep them spun up'", ["s4_scrutiny", "s4_poll"], [{"tool": "the poller's settings", "how": "skip if in standby"}], "Is a SMART/temperature poller waking disks?")
# F11 (2026-12-11): the causal claim needs the command itself ('btrfs filesystem show'); a name with "monitor" in it (an uptime
# monitor container) is not this. Never "remove the pool": a pool can hold data, the UUID is what is stale
BTRFS_SHOW = r"\bbtrfs\s+(filesystem|fi)\s+show\b"
waker("waker-btrfs-monitor", ["S6"], BTRFS_SHOW, None, "{item.by} (Dynamix monitor) wakes {item.disk}", "A stale pool UUID makes the minute monitor run 'btrfs filesystem show <uuid>', which scans every disk.",
  "spun down after 15 min, up again within the minute", ["s6"], [UNR("Main: look for a pool whose UUID no longer exists (a pool that was removed or re-created) and correct it; never remove a pool that holds data")], "Is Dynamix monitor running btrfs show on a stale UUID?")
rule("50-disks.json", id="waker-btrfs-other", catalog=["S6"], layer="wakers", question="Is Dynamix monitor running btrfs show on a stale UUID?", foreach="d.wakers",
  condition=ALL(fact("item.by", "re", r"\bbtrfs\b"), NOT(fact("item.by", "re", BTRFS_SHOW))),
  title="a process named {item.by} wakes {item.disk}", subject="{item.by}", evidence=["seen by {item.source}: {item.seen}"],
  effect={"kind": "disk_wake", "text": "wakes {item.disk}"}, confidence="low",
  explanation={"reason": "A btrfs command reads the disks it scans. One known cause is a stale pool UUID that makes the minute monitor run 'btrfs filesystem show', but the record does not show that command here, so this is only a lead.",
               "example": "a scrub or balance started by a schedule reads every member of the pool"},
  sources=S("s6"), fix_via=[UNR("Main: check for a pool whose UUID no longer exists; otherwise look for a scheduled scrub or balance")], risk="none", effort="unraid_setting")
waker("waker-backup", ["A10"], "backup|veeam|rsync|duplicati|borg|restic|urbackup|kopia", None, "{item.by} reads {item.disk}", "A backup or sync job reads the array on its schedule.",
  "Windows File History to a cached share spun the disk and parity", ["a2"], [{"tool": "the job's schedule", "how": "run it once a day at a fixed time"}], "Is a backup/sync job waking disks?")
waker("waker-mover", ["S8"], "mover", None, "the mover writes to {item.disk}", "The mover moves files from the pool to the array, waking the target disk and parity.",
  "downloads inside the data share moved to the array nightly", ["a1"], [{"tool": "Mover Tuning", "how": "ignore list, schedule"}], "Is mover moving seeding/downloads to the array?")
rule("50-disks.json", id="parity-check-running", catalog=["S9", "X10"], layer="disks", question="Is a parity check/rebuild why disks are up?",
  condition=fact("unraid.md_resync", "gt", 0),
  title="A parity check or rebuild is running", evidence=["mdResync = {unraid.md_resync}, position {unraid.md_resync_pos}"],
  effect={"kind": "disk_wake", "text": "every disk is read for the whole check"}, confidence="high",
  explanation={"reason": "A parity check reads all data disks at once; nothing spins down until it ends.", "example": "'During this process, all data disks are read simultaneously.'"},
  sources=S("s9"), fix_via=[{"tool": "Parity Check Tuning plugin", "how": "run it in increments at night"}], risk="none", effort="existing_plugin")
rule("50-disks.json", id="cache-dirs-cpu", catalog=["S7"], layer="disks", question="Is Folder Caching costing more CPU than it saves?", named=False,
  condition=fact("unraid.plugins", "contains_re", "cache.dirs|cache-dirs|folder.caching"),
  title="Folder Caching (Dynamix Cache Directories) is installed", evidence=["plugin installed"],
  effect={"kind": "cpu_busy", "watts": [0, 15], "text": "scanning user shares can keep a core busy"}, confidence="low",
  explanation={"reason": "It avoids spin-ups for directory listings but 'Scan user shares' cost one user 10-15 W of CPU.", "example": "'constantly ~15% load (-10-15W)'"},
  sources=S("s7"), fix_via=[{"tool": "Dynamix Cache Directories settings", "how": "scan user shares off"}], risk="none")
# T8 (2026-12-11): the pool as a whole (d.pools: only the first member carries fsSize/fsUsed in disks.ini); the saving only
# while a member is awake, a pool whose drives are all in standby gets the note below instead
rule("50-disks.json", id="empty-pool", catalog=["PSU3"], layer="storage", question="Are there drives or pools doing nothing?",
  foreach="d.pools", condition=ALL(fact("item.fsUsed", "lt", 1048576), fact("item.awake", "gt", 0)),
  title="Pool {item.name} is nearly empty ({item.fsUsed} KiB used)", subject="{item.name}",
  evidence=["fsUsed {item.fsUsed} KiB of {item.fsSize} KiB", "{item.n} drives in it: {item.members}; awake now: {item.awake}"],
  effect={"kind": "device_draw", "watts": [1, 3], "text": "SSDs that hold nothing still draw their idle power while awake"}, confidence="medium",
  explanation={"reason": "An unused pool costs its drives' idle draw and gives nothing back.", "example": "a pool of 2 SATA SSDs at 1.3 W idle each, holding a few MB: 2.6 W."},
  # F10 (2026-12-11): less than 1 GiB used can still be the only copy of something, or a share's storage
  sources=S("s1_blog"), fix_via=[UNR("first check that no share uses this pool (Shares: primary and secondary storage) and that nothing you need is on it (copy it elsewhere or back it up); only then remove the pool and unplug the drives")], risk="data_path", effort="unraid_setting")

rule("50-disks.json", id="empty-pool-standby", catalog=["PSU3"], layer="storage", question="Are there drives or pools doing nothing?",
  foreach="d.pools", condition=ALL(fact("item.fsUsed", "lt", 1048576), fact("item.awake", "eq", 0)),
  title="Pool {item.name} is nearly empty ({item.fsUsed} KiB used); its drives are in standby", subject="{item.name}",
  evidence=["fsUsed {item.fsUsed} KiB of {item.fsSize} KiB", "{item.n} drives in it, all in standby now: {item.members}"],
  effect={"kind": "info", "text": "in standby an SSD draws a fraction of its idle power, so removing the pool would save little now"}, confidence="medium",
  explanation={"reason": "A pool that holds almost nothing costs its drives' power only while they are awake; Unraid has put these in standby.", "example": "a pool of 2 SATA SSDs holding a few MB, both spun down by Unraid's delay."},
  sources=S("s1_blog"), fix_via=[{"tool": "none", "how": "no action needed for power; keep the pool if you use it"}], risk="none")

rule("50-disks.json", id="wakers-once-on", catalog=["S4", "A1", "A5", "A6"], layer="disks", named=False, question="What will wake the disks once spin-down is on?",
  condition=ALL(fact("unraid.spindown_delay_default", "eq", 0), fact("d.waker_candidates", "known"), fact("d.hdd_count", "gt", 0)),
  title="Once spin-down is on, these are the likely wakers",
  evidence=["running: {d.waker_candidates}", "md_write_method {unraid.md_write_method} (1 = reconstruct write spins every array disk on a write)"],
  effect={"kind": "disk_wake", "text": "nothing to attribute while spin-down is Never; these read or poll array disks by what they do (not traced)"}, confidence="low",
  explanation={"reason": "With 'Never' no disk sleeps, so no wake-up can be traced yet. Turn spin-down on, then a week of Unspin's log (or the syslog spin-up count) shows which of these really wake a disk.",
               "example": "Scrutiny, two qBittorrent clients, Plex and the *arr apps all run against a 10-disk array set to Never."},
  sources=S("s4_scrutiny", "s1"), fix_via=[UNSPIN], risk="none")

def appcand(id, cat, rx, title, reason, example, src, fixes, q):
    rule("50-disks.json", id=id, catalog=cat, layer="wakers", question=q,
      condition=ALL(fact("containers", "contains_re", rx), cnt("d.wakers", {"fact": "item.by", "op": "known"}, "eq", 0),
                    ANY(fact("unraid.spindown_delay_default", "gt", 0), fact("unraid.spindown_delay_default", "missing"))),
      title=title, evidence=["containers running: {containers}", "no wake record names a reader yet (Unspin not installed, or nothing logged)"],
      effect={"kind": "disk_wake", "text": "a likely waker of array disks, by what it does; not traced"}, confidence="medium",
      explanation={"reason": reason, "example": example}, sources=S(*src), fix_via=fixes + [UNSPIN],
      discriminating_test="stop it for a day (or install Unspin) and compare the spin-up count", risk="none", effort="unraid_setting")
appcand("candidate-torrent", ["A1"], "qbittorrent|deluge|transmission|rtorrent|qbit", "A torrent client is running: seeding reads the disks that hold the files",
  "A seeding client reads whichever array disk holds a torrent whenever a peer asks; the most reported container waker.", "850 seeding torrents kept disk 1 up; found by stopping containers one at a time",
  ["a1"], [{"tool": "Mover Tuning", "how": "keep the seeding set on the pool"}], "Is qBittorrent/Deluge waking my disk?")
appcand("candidate-plex", ["A5"], "plex", "Plex is running: its scheduled tasks read media on the array",
  "Plex's maintenance (media analysis, thumbnails) reads array files at its scheduled hour.", "disks spun up at the Plex maintenance window; moving the window moved the spin-up",
  ["a5"], [{"tool": "Plex settings", "how": "Scheduled Tasks window and thumbnail options"}], "Is Plex scanning/analysing on the array?")
appcand("candidate-arr", ["A6"], "sonarr|radarr|lidarr|bazarr|readarr|huntarr", "*arr apps are running: their refresh tasks read media files",
  "Sonarr/Radarr refresh and Bazarr's subtitle search read the media files on a schedule.", "Bazarr weekly instead of hourly: disks idle about 70 % of the time",
  ["a6"], [{"tool": "the app's Tasks settings", "how": "lengthen the refresh / search interval"}], "Is an *arr app refreshing files?")

# ---------------------------------------------------------------- 60 usb / net
rule("60-usb-net.json", id="usb-serial-dongle", catalog=["U1", "X17"], layer="usb", question="Is a USB device keeping the SoC busy?",
  foreach="usb", condition=ALL(fact("item.product", "re", "zigbee|z-wave|zwave|conbee|sonoff|skyconnect|cp210|ch34|ftdi|uart|serial|aeotec|nortek|emu-2|kvm|bluetooth"), fact("item.class", "nre", "^09$")),
  title="USB device {item.product} ({item.id})", subject="{item.product}",
  evidence=["USB {item.dev}: {item.product}, {item.speed} Mbit/s, runtime PM {item.control}/{item.runtime_status}"],
  effect={"kind": "pkg_cap", "cap": "PC3", "text": "a polled full-speed USB device (serial/radio dongle, KVM) keeps the controller and the package awake"},
  confidence="medium",
  explanation={"reason": "Serial and radio dongles are polled constantly, so the USB controller never suspends; passed through to a VM it is worse.", "example": "Zigbee dongle passed to the HA VM: +9-10 W, C6/7 -> C2; EMU-2 removed: -5-6 W."},
  sources=S("u1"), fix_via=[HW, {"tool": "hardware", "how": "move the dongle to a small separate device (network coordinator)"}], risk="none", effort="hardware_swap")
rule("60-usb-net.json", id="nic-10g-link", catalog=["P6", "N2"], layer="network", question="Does 10G/MTU 9000 block C-states?",
  foreach="net", condition=ANY(fact("item.speed_mbps", "ge", 10000), fact("item.mtu", "ge", 9000)),
  title="{item.iface}: {item.speed_mbps} Mbit/s link, MTU {item.mtu}", subject="{item.iface}",
  evidence=["{item.iface} ({item.driver}): {item.speed_mbps} Mbit/s, MTU {item.mtu}"],
  effect={"kind": "pkg_cap", "cap": "PC3", "text": "an active 10G link (or jumbo frames, one report) keeps the package at C3"}, confidence="low",
  explanation={"reason": "mgutt: 'an active connection to a 10G switch never allows sleep states'; one user only reached C1E with MTU 9000 (second-hand).", "example": "10G switch link up: C3 only"},
  sources=S("p6"), fix_via=[{"tool": "Settings > Network Settings", "how": "MTU 1500 for a test; 2.5G/1G link"}], risk="none", effort="unraid_setting")
rule("60-usb-net.json", id="eee-off", catalog=["N1"], layer="network", question="Is EEE on, and is it hurting?", named=False,
  foreach="net", condition=ALL(fact("item.eee", "eq", "disabled"), fact("item.operstate", "eq", "up")),
  title="{item.iface}: Energy-Efficient Ethernet is off", subject="{item.iface}", evidence=["ethtool --show-eee {item.iface}: disabled"],
  effect={"kind": "device_draw", "watts": [0, 1], "text": "the PHY stays fully powered between packets"}, confidence="low",
  explanation={"reason": "EEE lets the link idle between packets; no read source gives its watts, and it can break 2.5G Intel links and LACP.", "example": "mgutt turns it on in his go script, with a warning"},
  sources=S("n1"), fix_via=[{"tool": "User Scripts", "how": "switch EEE on for {item.iface} (Unraid has no setting for it); test the link speed afterwards",
    "apply": APPLY("ethtool --set-eee {item.iface} eee on", "ethtool --show-eee {item.iface}", "EEE status: enabled", "ethtool --set-eee {item.iface} eee off",
                   "No comparison yet: no source gives its watts; expect well under 1 W")}], risk="recoverable")
rule("60-usb-net.json", id="wol-on", catalog=["N3", "X16"], layer="network", question="Is WoL on?", named=False,
  foreach="net", condition=fact("item.wol", "re", "g"),
  title="{item.iface}: Wake-on-LAN is on", subject="{item.iface}", evidence=["Wake-on: {item.wol}"],
  effect={"kind": "device_draw", "watts": [0, 2], "text": "small; matters mostly in suspend"}, confidence="low",
  explanation={"reason": "Users report 'a couple Watts' after turning WoL off, without a measurement.", "example": "STH: WoL off 'saved me another couple Watts'"},
  sources=S("x7_sth"), fix_via=[BIOS("Wake on LAN off"), {"tool": "User Scripts", "how": "switch Wake-on-LAN off for {item.iface}",
    "apply": APPLY("ethtool -s {item.iface} wol d", "ethtool {item.iface} | grep Wake-on", "Wake-on: d", "ethtool -s {item.iface} wol g",
                   "Small: users report up to a couple of watts, not measured (No comparison yet: no measured case)")}], risk="none")

# ---------------------------------------------------------------- 80 measurement guards
rule("80-guards.json", id="core-deep-package-shallow", catalog=["X14"], layer="measurement", named=False,
  question="Cores show C10 but the package is shallow: which counts?",
  condition=ALL(fact("d.core_deep_pct", "ge", 30), fact("d.pkg.shallow", "truthy"), fact("d.pkg.counters_available", "truthy")),
  verdict='No comparison yet: the core share follows the workload; the package state next to it is the number that counts.', title="Cores idle deep ({d.core_deep_pct} %), the package does not ({d.pkg.deepest})",
  evidence=["OS view: cores in C6 or deeper {d.core_deep_pct} % of the time", "hardware view: package deepest {d.pkg.deepest}"],
  effect={"kind": "guard", "text": "core C-states are not the saving; the package state is"}, confidence="high",
  explanation={"reason": "powertop's core columns show what each core asked for. The saving comes from the package (Pkg(HW)), which needs all cores and all devices idle.", "example": "a replier told an OP 'package won't use C states but the cores do' as if that were fine"},
  sources=S("pitfall_core"), fix_via=[], risk="none")
rule("80-guards.json", id="ups-va-as-w", catalog=["X14"], layer="measurement", named=False, question="Is the UPS number real watts?",
  condition=ALL(fact("ups.realpower_w", "gt", 0), fact("d.ups_va_as_w", "truthy")),
  verdict='No comparison yet: the reading is VA, not W; real watts are 90-99 % of it for a modern PSU.', title="The UPS reports {ups.realpower_w} \"W\", which equals its VA reading",
  evidence=["ups.realpower = ups.power = {ups.realpower_w} (driver {ups.driver})"],
  effect={"kind": "guard", "text": "real watts are VA x power factor (0.90-0.99 for a modern PSU): {d.wall_w_range}"}, confidence="high",
  explanation={"reason": "Some UPS firmware fills realpower with the apparent power (VA). Flux Capacitor uses the range.", "example": "200 VA labelled W: real 180-198 W"},
  sources=S("x14_ups"), fix_via=[{"tool": "a wall meter", "how": "one reading settles it"}], risk="none")
# outside the box (cases/SUMMARY.md D9 and the two hand-built stacks, layer 4): the PSU nobody recorded and the UPS's own draw
rule("80-guards.json", id="psu-unknown", catalog=["PSU1"], layer="outside", named=False, question="How much does the power supply lose?",
  condition=ALL(fact("d.wall_w", "known"), NOT(fact("host.virtual", "truthy"))),
  verdict='No comparison yet: an estimate from the usual low-load loss of power supplies, not a measurement of this unit.', title="Power supply loss: about {d.psu_loss_w} ({d.psu_basis})",
  evidence=["{d.psu_loss_text}", "SMBIOS type 39 (power supply) is empty on desktop boards, so without your input the estimate uses one reviewed unit's low-load efficiency; setting the PSU model (optional) only narrows the range, nothing else depends on it"],
  effect={"kind": "outside_box", "text": "an inefficient or oversized PSU at low load can lose more than every C-state fix together"}, confidence="low",
  explanation={"reason": "Efficiency at 10-20 % load decides idle loss, and it differs by 10 points between units with the same 80 Plus badge. Look up the model's independent test report at its low-load points.",
               "example": "About 130 W DC through an unknown 80 Plus Gold unit loses about 15-19 W."},
  sources=S("psu1"), fix_via=[{"tool": "optional refinement", "how": "the PSU model (label on the unit) and its measured 10-20 % load efficiency narrow the range"}], risk="none")
rule("80-guards.json", id="ups-own-draw", catalog=["PSU1"], layer="outside", named=False, question="What does the UPS itself cost?",
  condition=fact("ups.model", "known"),
  title="The UPS ({ups.model}) draws a few watts itself",
  evidence=["UPS {ups.model} via {ups.source}; its own draw is not in its load reading"],
  effect={"kind": "outside_box", "text": "a line-interactive desktop UPS passes mains through and draws about 3-14 W itself (a double-conversion unit loses more; no figure for it is in our sources yet)"}, confidence="low",
  explanation={"reason": "Desktop units (APC Back-UPS, Eaton's desktop lines) are line-interactive: on mains they add no conversion loss, only their own electronics and charger. APC states under 3 W for a Back-UPS Pro unit; users measured 4-14 W on comparable units.",
               "example": "an APC Back-UPS Pro: <3 W (vendor); a unit with no published figure: 4-14 W by comparison."},
  sources=S("ups_apc_idle", "ups_eaton_line", "ups_homelab"), fix_via=[{"tool": "optional refinement", "how": "a wall meter between the wall and the UPS, once with and once without the server"}], risk="none")
rule("80-guards.json", id="ups-load-steps", catalog=["X14"], layer="measurement", named=False, question="How exact is the UPS number?",
  condition=ALL(fact("ups.load_pct", "known"), fact("ups.realpower_w", "missing")),
  verdict='No comparison yet: the UPS rounds its load to whole percent of its rating, so small changes do not show.', title="The UPS gives only a load percentage ({ups.load_pct} %)",
  evidence=["ups.load {ups.load_pct} % of {ups.realpower_nominal_w} W nominal; one step = {d.ups_step_w} W"],
  effect={"kind": "guard", "text": "single-watt savings are below the UPS's resolution; use it for trends"}, confidence="high",
  explanation={"reason": "Some units (several APC Back-UPS models among them) report only a load percentage and the nominal watts. Without ups.realpower, watts are load % x nominal, in steps of 1 % of the nominal. {d.ups_share} UPS meters can be off by a third.", "example": "a UPS meter showed 21 W where a plug meter showed 30 W"},
  sources=S("ups_nut_loadonly", "x14_ups"), fix_via=[{"tool": "a wall meter", "how": "one reading"}], risk="none")
rule("80-guards.json", id="vm-no-counters", catalog=["X14"], layer="measurement", named=False, question="Can this machine's idle be measured?",
  condition=ANY(fact("host.virtual", "truthy"), ALL(fact("cpuidle.driver", "in", ["none", ""]), fact("d.pkg.counters_available", "truthy"), fact("pkg_cstates.pkg_cst_limit_raw", "missing"))),
  title="This is a virtual machine: idle cannot be measured here",
  evidence=["CPU hypervisor flag: {host.virtual}; product: {host.product}; cpuidle driver: {cpuidle.driver}"], effect={"kind": "guard", "text": "package states belong to the host, not this guest"}, confidence="high",
  explanation={"reason": "A guest has no real package state; run Flux Capacitor on the host.", "example": "QEMU guest: cpuidle 'none', 0xE2 read I/O error"},
  sources=S("b4"), fix_via=[], risk="none")

os.makedirs(OUT, exist_ok=True)
ids = set()
for f, rules in R.items():
    for r in rules:
        assert r["id"] not in ids, r["id"]; ids.add(r["id"])
        r.setdefault("inputs", sorted({c for c in json.dumps(r.get("condition", {})).split('"') if "." in c and c.split(".")[0] in ("d", "item", "pkg_cstates", "interrupts", "unraid", "pcie", "firmware_aspm", "cpufreq", "cpuidle", "syslog_counts", "ups", "gpu", "host", "containers", "vms", "sata_lpm_ext_ports", "cpu", "usb", "net", "disks")}))
    json.dump(rules, open(os.path.join(OUT, f), "w"), indent=1, ensure_ascii=False)
    open(os.path.join(OUT, f), "a").write("\n")
print(len(ids), "rules in", len(R), "files")
