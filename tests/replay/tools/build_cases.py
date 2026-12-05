#!/usr/bin/env python3
"""Build tests/replay/cases/<ID>.json replay fixtures from the power-lens forum case corpus.

Usage: python3 -I build_cases.py <cases.jsonl> <out_dir>

Each fixture holds only what a thread POSTED as observation (the schema scripts/flux-collect prints);
the thread's conclusion goes into case.expected, never into facts.
Weight policy: 0.5 for a non-Unraid platform; otherwise 2 for a measured before/after
(wall watts or package C-state) after the confirmed change; otherwise 1.
"""
import json
import sys

# ---- device templates (vendor:device only where the chip is unambiguous) ----
CLS = {
    "0104": "RAID bus controller",
    "0106": "SATA controller",
    "0107": "Serial Attached SCSI controller",
    "0108": "Non-Volatile memory controller",
    "0200": "Ethernet controller",
    "0300": "VGA compatible controller",
    "0400": "Multimedia video controller",
    "0604": "PCI bridge",
}


def dev(name, code, vd=None, **kw):
    d = {"name": name, "class": CLS[code], "class_code": code}
    if vd:
        d["vendor_device"] = vd
    d.update(kw)
    return d


SAS2008 = "1000:0072"
SAS2308 = "1000:0087"
SAS3008 = "1000:0097"
ASM106X = "1b21:0612"
ASM1166 = "1b21:1166"
JMB585 = "197b:0585"
RTL8168 = "10ec:8168"
RTL8125 = "10ec:8125"
I225 = "8086:15f3"
I226 = "8086:125c"


def pkg(deepest=None, source="powertop", **res):
    p = {"source": source}
    if deepest:
        p["deepest_reported"] = deepest
    if res:
        p["residency_pct"] = res
    return p


def wall(w, src):
    return {"watts": w, "source": src}


def intel(model):
    return {"vendor": "GenuineIntel", "model": model}


def amd(model):
    return {"vendor": "AuthenticAMD", "model": model}


ND = "not_determinable"

C = {}  # id -> dict(expected, weight, note, facts_from, facts) or dict(replayable=False, reason)


def case(cid, expected, weight, note, facts_from, **facts):
    C[cid] = {"expected": expected, "weight": weight, "note": note, "facts_from": facts_from, "facts": facts}


def skip(cid, reason, expected=ND, note="", weight=1):
    C[cid] = {"replayable": False, "reason": reason, "expected": expected, "note": note, "weight": weight}


# ======================= P0: package C-state core cases =======================
case("P0-01", ["P3"], 2,
     "OP pulled the LSI 9211-8i (SAS2008): C2/40 W -> C7/13 W at the wall (removal test).",
     "OP text: 'powertop: CPU only reaches C2; wall 40 W'; card named 'Inspur 9211-8i (LSI SAS2008)'. No lspci posted.",
     pcie={"devices": [dev("Inspur 9211-8i (LSI SAS2008)", "0107", SAS2008)]},
     pkg_cstates=pkg("PC2"), wall=wall(40, "posted wall meter, card installed"))

case("P0-02", ["P3", "X2"], 1,
     "OP removed the H220 (SAS2308) AND swapped Silicon Power SSDs for Samsung EVO at once -> C10 (powertop); the two causes were not separated.",
     "OP text: with card 'lowest state C2 incl. spun-down drives'; 'HP H220 = LSI 9207-8i (SAS2308) P20 fw, 4x6TB SAS'. No lspci or watts posted.",
     pcie={"devices": [dev("HP H220 (LSI 9207-8i, SAS2308)", "0107", SAS2308)]},
     pkg_cstates=pkg("PC2"))

case("P0-03", ND, 0.5,
     "Counter-example: SAS2008-class HBAs coexisted with the deepest package state (PC6) on a Xeon E5 TrueNAS box; the engine must NOT blame the HBA.",
     "Reply text: 'CPU is hitting the deepest PC and C states available (PC6 and C6)'; platform 'Dell R720 (E5-2695 v2), onboard H310 Mini (IT mode) + 9205-8e'.",
     host={"board": "Dell PowerEdge R720"}, cpu=intel("Intel Xeon E5-2695 v2"),
     pcie={"devices": [dev("Dell H310 Mini (LSI SAS2008, IT mode)", "0107", SAS2008),
                       dev("LSI 9205-8e", "0107")]},
     pkg_cstates=pkg("PC6"))

case("P0-04", ["P3"], 2,
     "OP: wall 25 W without vs 45 W with the LSI 9207-8i (A/B by adding/removing the card).",
     "OP text: 'wall 25 W -> 45 W after adding the HBA; powertop lowest package state C2'; card 'LSI 9207-8i'.",
     pcie={"devices": [dev("LSI 9207-8i (SAS2308)", "0107", SAS2308)]},
     pkg_cstates=pkg("PC2"), wall=wall(45, "posted wall meter, HBA installed"))

case("P0-05", ND, 1,
     "Unresolved: repliers blamed the HBA, 14 HDDs and BIOS; OP never reported back. No confirmed cause.",
     "OP text: 'powertop Pkg(HW) C2 max, Core(HW) C7 max'; 'Wall 97-100 W'; i3-12100, Asus Z690M-Plus, 'Dell HBA (8 SATA) + 4-port SATA card, 14 HDD + 3 SSD'. HBA/card chips not named.",
     host={"board": "Asus Z690M-Plus"}, cpu=intel("12th Gen Intel(R) Core(TM) i3-12100"),
     pcie={"devices": [dev("Dell HBA (8 SATA ports, chip not named)", "0107"),
                       dev("4-port SATA card (chip not named)", "0106")]},
     pkg_cstates=pkg("PC2"), wall=wall(97, "posted wall meter '97-100 W'"))

case("P0-06", ND, 1,
     "Healthy reference box (package mostly C9, 20 W with drives down): nothing to fix; the engine must not name a blocker.",
     "User text: 'core mostly C10, package mostly C9; wall 20 W with drives spun down'; i3-8100T, GA-Z370N-WiFi, 'M.2 ASM1166 6-port'.",
     host={"board": "Gigabyte GA-Z370N-WiFi"}, cpu=intel("Intel(R) Core(TM) i3-8100T"),
     pcie={"devices": [dev("ASMedia ASM1166 (M.2, 6-port)", "0106", ASM1166)]},
     pkg_cstates=pkg("PC9"), wall=wall(20, "posted wall meter, drives spun down"))

case("P0-07", ND, 1,
     "No cause confirmed: user accepts ~10% PC2 residency; savings came from spin-down (UPS 20 W vs 60 W spun up).",
     "User text: 'Only spending 10% time in pkg(HW) C2'; 'UPS reading ~20 W idle'; i3-13100, Asus Pro B760M-CT, '6-port SATA card', '2 NVMe (970 EVO Plus)'.",
     host={"board": "Asus Pro B760M-CT"}, cpu=intel("13th Gen Intel(R) Core(TM) i3-13100"),
     pcie={"devices": [dev("6-port SATA card (chip not named)", "0106"),
                       dev("Samsung 970 EVO Plus", "0108"), dev("Samsung 970 EVO Plus", "0108")]},
     pkg_cstates=pkg("PC2", PC2=10), wall=wall(20, "posted UPS reading, disks spun down"))

case("P0-08", ND, 1,
     "OP's only confirmed change was BIOS C-state 'auto' -> C10 (package none -> C2): a BIOS-only setting whose MSR limit was not posted. The HA/Zigbee VM remark came from another user's box.",
     "OP text: powertop 'package column empty, cores ~80% C7'; i5-7600K, Asus Z270-AR, '3 HDD + 2 SSD on mobo SATA', 'powertop --auto-tune done'.",
     host={"board": "Asus Z270-AR"}, cpu=intel("Intel(R) Core(TM) i5-7600K"),
     pkg_cstates=pkg("C0"))

case("P0-09", ["P4", "P1", "C3"], 2,
     "OP disabled the ASM1061 (all HDDs to Intel SATA) -> C6, 3-5 W less; then NVMe moved to a chipset slot -> C8, ~22 W lows (from 30 W). Two sequential measured changes.",
     "Posted lspci: '02:00.0 SATA controller: ASMedia ASM1061/ASM1062 ... LnkCap: ... ASPM not supported / LnkCtl: ASPM Disabled', '00:1c.0 PCI bridge: Intel Alder Lake-S PCH PCIe Root Port #6 ... LnkCap: ASPM L1 ... LnkCtl: ASPM Disabled'; 'Stuck at C3, ~30 W'; platform lists R8125, NVMe in CPU slot, Unraid 6.12.10.",
     host={"unraid_version": "6.12.10", "board": "ASRock B660M Steel Legend"},
     cpu=intel("14th Gen Intel(R) Core(TM) i5-14600"),
     pcie={"devices": [
         dev("ASMedia ASM1061/ASM1062 Serial ATA Controller", "0106", ASM106X, bdf="02:00.0",
             aspm_cap="not supported", aspm_ctl="Disabled"),
         dev("Intel Alder Lake-S PCH PCIe Root Port #6", "0604", bdf="00:1c.0", lanes="chipset",
             aspm_cap="L1", aspm_ctl="Disabled"),
         dev("Realtek RTL8125 2.5GbE", "0200", RTL8125),
         dev("NVMe SSD (model not named)", "0108", lanes="cpu")]},
     pkg_cstates=pkg("PC3"), wall=wall(30, "posted '~30 W'"))

case("P0-10", ["P2"], 2,
     "User forced l1_aspm on the RTL8111H (r8169) via sysfs -> package C3 -> C7/C8, ~16 W, stable a year. Counter-report in the same thread: forcing it cut 2.5G throughput 5x on another board.",
     "User text: lspci ASPM filter 'showed the Realtek NIC with LnkCtl ASPM Disabled'; sysfs path '/sys/bus/pci/drivers/r8169/0000:02:00.0/link/l1_aspm' gives driver and BDF; ASUS Prime B360M-A, i7-8700K, Unraid 7, '4 HDD + 2 SATA SSD + NVMe'.",
     host={"unraid_version": "7", "board": "ASUS Prime B360M-A"}, cpu=intel("Intel(R) Core(TM) i7-8700K"),
     pcie={"devices": [dev("Realtek RTL8111H", "0200", RTL8168, bdf="02:00.0", driver="r8169",
                           aspm_ctl="Disabled")]},
     pkg_cstates=pkg("PC3"))

case("P0-11", ["X17", "U1", "X7"], 2,
     "VM stop -> C8 'pretty much immediately'; HA moved from VM to Docker 30 -> 25 W; then the Zigbee/Z-Wave USB-stick apps alone still held C2 and were moved to another host (~7 W lower).",
     "OP powertop screenshots summarised: 'VM running: no package C-state; VM stopped: C8'; wall '24-26 W with HA VM'; Zigbee and Z-Wave USB sticks present; i5-13500.",
     cpu=intel("13th Gen Intel(R) Core(TM) i5-13500"),
     vms=["Home Assistant VM"],
     usb=[{"product": "Zigbee USB stick"}, {"product": "Z-Wave USB stick"}],
     pkg_cstates=pkg("C0"), wall=wall(24, "posted wall '24-26 W with HA VM'"))

case("P0-12", ND, 1,
     "Unresolved, contradictory Windows-vs-Linux VM claims; no cause confirmed.",
     "User text: 'Linux/HA VM: idle C3, 35 W wall. Windows VM: no C3, 55 W'; i5-13500.",
     cpu=intel("13th Gen Intel(R) Core(TM) i5-13500"), vms=["Windows VM"],
     pkg_cstates=pkg("C0"), wall=wall(55, "posted wall, Windows VM running"))

case("P0-13", ["P2"], 1,
     "A/B by cable pull shows the link-up I226-V (igc) holds C2-C3 (confirmed cause; no fix found). Expected revised 2026-12-04 by the engine builder from not_determinable to P2: the catalog's P2 pass-2 update covers 'i226-v prevents higher C-states' (powertop p32), and a cable-pull A/B is a confirmation.",
     "OP lspci -v: '04:00.0 Ethernet controller: Intel Corporation Ethernet Controller I226-V (rev 06) ... Capabilities: [1e0] L1 PM Substates ... Kernel driver in use: igc'; 'Cable plugged: stuck C2-C3'; Unraid 6.12.10 kernel 6.1.79; i3-12100, Asus ROG Strix B760-I.",
     host={"unraid_version": "6.12.10", "kernel": "6.1.79", "board": "Asus ROG Strix B760-I"},
     cpu=intel("12th Gen Intel(R) Core(TM) i3-12100"),
     pcie={"devices": [dev("Intel Corporation Ethernet Controller I226-V (rev 06)", "0200", I226,
                           bdf="04:00.0", driver="igc")]},
     net=[{"driver": "igc", "pci": "04:00.0", "operstate": "up"}],
     pkg_cstates=pkg("PC3"))

case("P0-14", ND, 1,
     "Unresolved: OP guesses the 9300-16i and the 4-port SATA card lack ASPM (lspci only as screenshots). No confirmed cause.",
     "OP text: '85 W idle with all disks spun down'; 'powertop --auto-tune gave ~4 W'; platform: i3-14100, ASRock Z690 Steel Legend, 'LSI 9300-16i (16 disks) + 4-port PCIe x1 SATA card, 2x NVMe, RTL8125B, 24 HDD, Unraid 7.1.4'.",
     host={"unraid_version": "7.1.4", "board": "ASRock Z690 Steel Legend"},
     cpu=intel("14th Gen Intel(R) Core(TM) i3-14100"),
     pcie={"devices": [dev("LSI 9300-16i (SAS3008)", "0107", SAS3008),
                       dev("4-port PCIe x1 SATA card (chip not named)", "0106"),
                       dev("Realtek RTL8125B", "0200", RTL8125),
                       dev("NVMe SSD", "0108"), dev("NVMe SSD", "0108")]},
     wall=wall(85, "posted, all disks spun down"))

case("P0-15", ["X2", "P5"], 0.5,
     "Fixed by installing on a NEW NVMe drive: package C2 -> C8 (powertop); old SN740 / P41 (or USB controller) blocked; culprit not isolated. Proxmox.",
     "OP powertop: 'C2 (pc2) 84.8%  C3 (pc3) 0.0% ... C10 (pc10) 0.0%' with cores C7 92-97% and 'C3_ACPI ~98%'; OP: all lspci ASPM 'L1 Enabled'; M90q Gen4 i5-13500, X710-DA2, WD SN740 256G, SK hynix P41 Pro 1T.",
     host={"board": "Lenovo ThinkCentre M90q Gen4"}, cpu=intel("13th Gen Intel(R) Core(TM) i5-13500"),
     cpuidle={"states": [{"name": "C3_ACPI", "residency_pct": 98}]},
     pcie={"devices": [dev("Intel X710-DA2", "0200", aspm_ctl="L1 Enabled"),
                       dev("WD SN740 256GB", "0108", aspm_ctl="L1 Enabled"),
                       dev("SK hynix Platinum P41 Pro 1TB", "0108", aspm_ctl="L1 Enabled")]},
     pkg_cstates=pkg("PC2", PC2=84.8, PC3=0, PC6=0, PC7=0, PC8=0, PC9=0, PC10=0))

case("P0-16", ND, 0.5,
     "~200 -> 112 W came from BIOS ASPM + powersave governor + BIOS update + ASPM policy + WoL off etc. at once; none of their before-states were posted. The posted SAS3008 'ASPM not supported' coexisted with >95% C6, so the HBA is not the answer either.",
     "OP lspci: '51:00.0 Serial Attached SCSI controller: Broadcom / LSI SAS3008 ... LnkCap: ... ASPM not supported / LnkCtl: ASPM Disabled', X520 'LnkCap: ... ASPM L0s ... LnkCtl: ASPM Disabled'; 'powertop: >95% C6'; Supermicro X12SPL, Xeon 4310, Proxmox.",
     host={"board": "Supermicro X12SPL"}, cpu=intel("Intel(R) Xeon(R) Silver 4310"),
     pcie={"devices": [dev("Broadcom / LSI SAS3008 (9300-8i)", "0107", SAS3008, bdf="51:00.0",
                           aspm_cap="not supported", aspm_ctl="Disabled"),
                       dev("Broadcom / LSI SAS3008 (9300-8i)", "0107", SAS3008),
                       dev("Intel X520 (82599)", "0200", aspm_cap="L0s", aspm_ctl="Disabled"),
                       dev("Intel X520 (82599)", "0200")]},
     pkg_cstates=pkg("PC6"))

# ======================= A: AMD =======================
skip("A-01", "No engine-readable output: BIOS settings in prose and a CoreFreq 'idle limit is C2' screenshot (a core limit, not package residency); unresolved.")
case("A-02", ND, 1,
     "Unresolved: repliers' watt estimates (HBA, GPU, drives, PSU) were never measured; no strip-down test.",
     "OP text: 'I can't bring my Ryzen 1700 to use more then C1 and C2'; 'The whole system idles at 56-61W' (drives spun down); platform Ryzen 7 1700, Asus B450-F Strix, Dell H310 SAS, GTX 1050 Ti, 10 HDD + 5 SSD.",
     host={"board": "Asus ROG Strix B450-F"}, cpu=amd("AMD Ryzen 7 1700"),
     pcie={"devices": [dev("Dell H310 (LSI SAS2008)", "0107", SAS2008),
                       dev("NVIDIA GeForce GTX 1050 Ti", "0300")]},
     wall=wall(56, "posted '56-61W', drives spun down"))
skip("A-03", "Generic BIOS question with no posted output; the topic is idle-freeze stability (Power Supply Idle Control), not a power cause.")
skip("A-04", "Prose only ('idling 100w higher' than a 2700X, device list); no output the engine could read, no confirmed cause.")
skip("A-05", "Stability question (MCE at idle), not a power cause.")
skip("A-06", "Stability question (Zen1 idle freezes, RAM speed), not a power cause.")
case("A-07", ND, 1,
     "Driver switch to amd_pstate was verified by scaling_driver read-back, but the power gain is only recalled ('10-15%'), never measured: not a confirmed cause.",
     "OP: 'cat .../cpu0/cpufreq/scaling_driver' -> 'acpi-cpufreq' after adding 'modprobe.blacklist=acpi_cpufreq amd_pstate.shared_mem=1'; Unraid 6.11.5 (kernel 5.19); '60-65W idle with 2 spinning disks'; Ryzen 9 3900X.",
     host={"unraid_version": "6.11.5", "kernel": "5.19",
           "cmdline": "modprobe.blacklist=acpi_cpufreq amd_pstate.shared_mem=1"},
     cpu=amd("AMD Ryzen 9 3900X 12-Core Processor"), cpufreq={"driver": "acpi-cpufreq"},
     wall=wall(60, "posted '60-65W idle with 2 spinning disks'"))
skip("A-08", "Recipe gist with an after-state claim only (screenshot); no problem-state output and no baseline.")
case("A-09", ["P3"], 0.5,
     "Incremental wall-meter removal on TrueNAS: PSU swap ~15 W, 12 HDD ~15 W, 9400-16i ~10 W, ECO 45 W ~15 W. Only the HBA is an OS-visible cause (PSU and ECO mode are not readable).",
     "OP Kill-A-Watt steps: 'Idle Power 105w-110w' ... '9400-16i uses around 10w constantly'; MSI B550 Pro-VDH, Ryzen 5 5600X, LSI 9400-16i, 12x4TB WD Red.",
     host={"board": "MSI B550 Pro-VDH"}, cpu=amd("AMD Ryzen 5 5600X 6-Core Processor"),
     pcie={"devices": [dev("LSI 9400-16i", "0107")]},
     wall=wall(105, "posted Kill-A-Watt '105w-110w', original PSU"))
case("A-10", ["X11"], 0.5,
     "Swapping the chiplet 5600X for a monolithic 5650G Pro (plus 35 W BIOS mode, same time) cut the wall 90-95 -> 60-65 W, everything else unchanged. Facts describe the 5600X state.",
     "OP: 5600X system with drives+HBA '90-95w' (same PSU) vs 'B550 + 5650G Pro ... + 35w BIOS mode Idle Power 60-65w'; LSI 9400-16i, 12 HDD.",
     host={"board": "MSI B550 Pro-VDH"}, cpu=amd("AMD Ryzen 5 5600X 6-Core Processor"),
     pcie={"devices": [dev("LSI 9400-16i", "0107")]},
     wall=wall(90, "posted Kill-A-Watt '90-95w', new PSU, 5600X"))
skip("A-11", "Stability question (Zen idle hard-freezes, Typical Current Idle), not a power cause.", weight=0.5)
case("A-12", ND, 1,
     "75 -> 60 -> 50-55 W over several changes at once (PBO limits, Curve Optimizer, ASPM); not attributed per step.",
     "OP text: 'Turned ASPM ... on and some devices are using it but not all ... one nvme is using it, the other isn't and both are capable of L1.2'; 'idling at 50-55w'; GTX 1660 Ti in P8; amd_pstate=passive; 5800X3D, B550i, Unraid kernel 6.1.",
     host={"kernel": "6.1"}, cpu=amd("AMD Ryzen 7 5800X3D 8-Core Processor"),
     cpufreq={"amd_pstate_status": "passive"},
     gpu={"nvidia_pstate": "P8"},
     pcie={"devices": [dev("NVIDIA GeForce GTX 1660 Ti", "0300"),
                       dev("NVMe SSD #1", "0108", aspm_ctl="L1 Enabled", l1ss_cap={"ASPM_L1.2": True}),
                       dev("NVMe SSD #2", "0108", aspm_ctl="Disabled", l1ss_cap={"ASPM_L1.2": True})]},
     wall=wall(50, "posted '50-55w', HDDs spun down"))
case("A-13", ND, 0.5,
     "Unresolved sensor dispute (amdgpu 'PPT' read as CPU package power); no controlled measurement.",
     "OP: '~100W full system idle'; lm_sensors 'amdgpu-pci-6e00 ... PPT: 58.08 W' (no facts field for it); Ryzen 9 7950X, 2 GPUs, X670E, NixOS kernel 6.0.2.",
     host={"kernel": "6.0.2"}, cpu=amd("AMD Ryzen 9 7950X 16-Core Processor"),
     wall=wall(100, "posted '~100W full system idle'"))
case("A-14", ND, 0.5,
     "Build log with itemised wall deltas (RAM speed/voltage, JMB585 +2.2 W, powertop <0.6 W); no single limiting cause to name.",
     "OP: 'base system ... 14.8W idle'; 'JMB585: +2.2W with no disks attached'; totals ~19.1 W barebone, ~39 W with 5x4TB; Ryzen 7 5700G, MSI B550M Pro-VDH WiFi, Ubuntu live.",
     host={"board": "MSI B550M Pro-VDH WiFi"}, cpu=amd("AMD Ryzen 7 5700G with Radeon Graphics"),
     pcie={"devices": [dev("JMicron JMB585 (M.2 to 5x SATA)", "0106", JMB585)]},
     wall=wall(39, "posted ~39 W with 5 HDD"))
skip("A-15", "Only a wall figure and an X670E-vs-B650 comparison; OP then suspects defective hardware and retracted comparison figures.", weight=0.5)
skip("A-16", "Generic advice thread, no outputs posted.", weight=0.5)
skip("A-17", "Stability question (Zen+/EPYC C6 idle crash), not a power cause.", weight=0.5)
skip("A-18", "Idle tables read only via excerpts (about 8k of 41k chars); no single system state or resolution read.", weight=0.5)

# ======================= B: PCIe / NIC / GPU =======================
case("B-01", ["P2"], 2,
     "OP disabled the onboard RTL8111 in BIOS and used an Intel i350: package C3 -> C7 (powertop).",
     "OP: lspci ASPM one-liner 'shows ASPM enabled on the Realtek NIC' (exact LnkCtl text not posted) plus 'pcilib: sysfs_read_vpd: read failed: No such device'; 'powertop stuck at pkg C3'; Gigabyte GA-H270M-DS3H.",
     host={"board": "Gigabyte GA-H270M-DS3H"},
     pcie={"devices": [dev("Realtek RTL8111 (onboard)", "0200", RTL8168)]},
     pkg_cstates=pkg("PC3"))
case("B-02", ["P2"], 2,
     "Forcing L1 ASPM on the Realtek NIC (r8169) via sysfs took package C3 -> C8, ~10 W saved, stable a month.",
     "Replier: 'echo 1 | sudo tee /sys/bus/pci/drivers/r8169/0000:02:00.0/link/l1_2_aspm' (driver and BDF) on an onboard Realtek; before: C3.",
     pcie={"devices": [dev("Realtek onboard NIC (model not named)", "0200", bdf="02:00.0", driver="r8169")]},
     pkg_cstates=pkg("PC3"))
case("B-03", ["P2"], 2,
     "Installing the Realtek R8168 driver plugin removed the C3 cap (C8; C10 headless). Attached USB HID/BT dongle still pulled the package back to C3 (secondary).",
     "User text: 'The realtek R8168 plugin ... fixed my C3 stuck issue. I can now reach C8, even C10 when headless'; 'C3 unless mouse/keyboard/bluetooth dongle disconnected'; Unraid 6.12.8, HP mini PC, RTL8111/8168.",
     host={"unraid_version": "6.12.8"},
     pcie={"devices": [dev("Realtek RTL8111/8168", "0200", RTL8168)]},
     usb=[{"product": "USB keyboard"}, {"product": "USB mouse"}, {"product": "Bluetooth dongle"}],
     pkg_cstates=pkg("PC3"))
skip("B-04", "Duplicate of P0-09 (same thread 170001, same ASM1061 lspci and fix); P0-09 is kept as the replayable case.", ["P4", "P1", "C3"])
skip("B-05", "Duplicate of P0-09 (same thread and box; Native-ASPM follow-up with C3 unchanged).")
skip("B-06", "Duplicate of P0-10 (same thread, same forced l1_aspm report); P0-10 is kept.", ["P2"])
case("B-07", ND, 1,
     "Unresolved: same _OSC/FADT lines appear on working and non-working boxes; J5005 stays ASPM Disabled under pcie_aspm=force and policy powersave.",
     "Posted dmesg 'acpi PNP0A08:00: _OSC: OS supports [ExtendedConfig ASPM ClockPM ...]', 'PCIe ASPM is forcibly enabled'; lspci 'LnkCtl: ASPM Disabled' on all devices (devices not listed); Unraid on J5005.",
     host={"cmdline": "pcie_aspm=force"}, cpu=intel("Intel(R) Pentium(R) Silver J5005 CPU"),
     pcie={"aspm_policy": "powersave"},
     firmware_aspm={"lines": ["acpi PNP0A08:00: _OSC: OS supports [ExtendedConfig ASPM ClockPM ...]",
                              "PCIe ASPM is forcibly enabled"]})
skip("B-08", "Stability question (silent hangs after enabling all BIOS ASPM options); no syslog or lspci of the failing state.")
case("B-09", ND, 1,
     "OP's fix was a non-Unraid kernel (6.5.11) -> C6/C7; firmware advice untested on OP's box. The ASM1166 shows L1 Enabled, so the engine should not confidently blame it.",
     "OP lspci: '07:00.0 SATA controller: ASMedia ASM1166 ... LnkCap: Port #0, Speed 8GT/s, Width x2, ASPM L0s L1 ... LnkCtl: ASPM L1 Enabled'; 'Package only reaches C3'.",
     pcie={"devices": [dev("ASMedia ASM1166 Serial ATA Controller", "0106", ASM1166, bdf="07:00.0",
                           aspm_cap="L0s L1", aspm_ctl="L1 Enabled", speed_cap="8GT/s", width_cap=2)]},
     pkg_cstates=pkg("PC3"))
case("B-10", ["C3", "P4", "X3"], 1,
     "OP's own A/B: without the ASM1166 card C10, with it never below C2; card sits in the only (CPU-connected) slot of the ITX board. The slot explanation was a replier's, never tested; card returned.",
     "OP text: 'without the ASM1166 card pkg C10; with it never below C2', ASPM shown active (prose), tunables Good; i3-12100, Gigabyte H610I, Crucial P3 Plus, 'ASM1166 card in the (CPU-connected) PCIe slot'.",
     host={"board": "Gigabyte H610I"}, cpu=intel("12th Gen Intel(R) Core(TM) i3-12100"),
     pcie={"devices": [dev("ASMedia ASM1166", "0106", ASM1166, lanes="cpu"),
                       dev("Crucial P3 Plus", "0108")]},
     pkg_cstates=pkg("PC2"))
skip("B-11", "Blog table across several configurations (no single system state); 224 comments only partly read.", weight=0.5)
case("B-12", ["C3", "X3"], 0.5,
     "Moving the X710-DA2 from the CPU x16 slot to a chipset x4 slot: package C2/C3 -> C6 (A/B). Multi-VC off helped an ASM1166 but not the X710. Intel community, OS not given.",
     "OP text: 'X710-DA2 in CPU x16 slot -> pkg C3 (C2 later); same card in chipset x4 slot -> C6'; i3-13100 on ASUS B760.",
     cpu=intel("13th Gen Intel(R) Core(TM) i3-13100"),
     pcie={"devices": [dev("Intel X710-DA2", "0200", lanes="cpu")]},
     pkg_cstates=pkg("PC2"))
case("B-13", ["P2"], 0.5,
     "Blog author (10th gen): disabling the onboard Realtek 8125 took the package C3/31 W -> C8/21 W.",
     "Author table: 'NIC Off, NVMe at CPU: C8 21 W' vs C3 31 W with the onboard Realtek 8125 on; i9-10850K.",
     cpu=intel("Intel(R) Core(TM) i9-10850K CPU"),
     pcie={"devices": [dev("Realtek RTL8125 (onboard)", "0200", RTL8125)]},
     pkg_cstates=pkg("PC3"), wall=wall(31, "posted, onboard NIC enabled"))
case("B-14", ["P1", "P6", "P3"], 0.5,
     "Wall A/B: 16 W/C8 with no cards; ConnectX-3 back in 25 W; LSI 9211 26 W. Both lack L1 and keep their root port Disabled.",
     "Author lspci: ConnectX-3 'LnkCap: ... ASPM L0s, Exit Latency L0s unlimited' / 'LnkCtl: ASPM Disabled', root port '00:1c.4' 'ASPM Disabled'; 'Package stuck at C2/C3'; i3-10100T, Gigabyte Z590 D, LSI 9211-8i.",
     host={"board": "Gigabyte Z590 D"}, cpu=intel("Intel(R) Core(TM) i3-10100T CPU"),
     pcie={"devices": [dev("Mellanox ConnectX-3", "0200", "15b3:1003", root_port="00:1c.4",
                           aspm_cap="L0s", aspm_ctl="Disabled"),
                       dev("PCH root port", "0604", bdf="00:1c.4", lanes="chipset", aspm_ctl="Disabled"),
                       dev("LSI 9211-8i (SAS2008)", "0107", SAS2008)]},
     pkg_cstates=pkg("PC3"))
skip("B-15", "Stability side of forced ASPM (HBA fault_state resets); the fault_state lines have no facts field, and the DevSlp fix is BIOS-only. Same blog as B-14.", ["P7"], weight=0.5)
case("B-16", ["X2", "P5", "C3"], 2,
     "Adding the Samsung 980 in the CPU M.2 slot moved the box C3/17 W -> C2/24 W (OP measured); whether the drive model/quirk or the CPU lanes is the mechanism was never tested.",
     "OP dmesg: 'nvme 0000:02:00.0: platform quirk: setting simple suspend', 'nvme nvme1: D3 entry latency set to 8 seconds'; power_state D0; 'APSTE Enabled'; 'Pkg C2, ~24 W'; Samsung 980 in CPU M.2, ASM1166, I225-V, Unraid 6.12.54.",
     host={"unraid_version": "6.12.54"},
     pcie={"devices": [dev("Samsung 980 (DRAM-less)", "0108", lanes="cpu"),
                       dev("WD SN720-class NVMe", "0108"),
                       dev("ASMedia ASM1166", "0106", ASM1166),
                       dev("Intel I225-V", "0200", I225, driver="igc")]},
     pkg_cstates=pkg("PC2"), wall=wall(24, "posted '~24 W' after adding the Samsung 980"))
case("B-17", ["G1"], 2,
     "Running nvidia-persistenced at boot dropped the P2000 P0 ~20 W -> P8 7-8 W (several users).",
     "nvidia-smi: 'P0 at ~20 W idle'; Quadro P2000, Nvidia driver plugin (nvidia-smi available).",
     gpu={"nvidia_pstate": "P0", "nvidia_driver_loaded": True},
     pcie={"devices": [dev("NVIDIA Quadro P2000", "0300")]})
case("B-18", ND, 1,
     "VM start/stop leaves the host at C2 until reboot (C6 after reboot); unresolved, no fix besides reboot.",
     "User text: 'GPU goes back to P8 when the VM is stopped ... CPU can drop to C6 after reboot; after start/stopping a VM, CPU only drops to C2'; Unraid 7, RTX 4060 passthrough, MSI MAG B760M Mortar WiFi II.",
     host={"unraid_version": "7", "board": "MSI MAG B760M Mortar WiFi II"},
     gpu={"nvidia_pstate": "P8"},
     pcie={"devices": [dev("NVIDIA GeForce RTX 4060", "0300")]},
     pkg_cstates=pkg("PC2"))
case("B-19", ND, 1,
     "Unresolved: whether the RTX 4060's ~50 W plugin reading is real was never settled; persistenced did not change it.",
     "OP text: GPU plugin '~50 W idle'; 'whole system ~120 W with disks spun down'; i5-11600K.",
     cpu=intel("11th Gen Intel(R) Core(TM) i5-11600K"),
     pcie={"devices": [dev("NVIDIA GeForce RTX 4060", "0300")]},
     wall=wall(120, "posted, disks spun down"))
case("B-20", ND, 0.5,
     "A/B: link-up onboard NIC -> C2-C3 12-13 W, cable out -> C10 4-5 W; board returned, no fix; no ethtool/lspci posted, NIC model unknown, so no OS reading names it: stays not_determinable. Windows Server / Fedora.",
     "OP text: 'NIC enabled, cable unplugged -> up to C10, 4-5 W; cable plugged in -> back to C2-C3, 12-13 W'; i9-13900K, ROG STRIX B760-I Gaming WiFi.",
     host={"board": "ROG STRIX B760-I GAMING WIFI"}, cpu=intel("13th Gen Intel(R) Core(TM) i9-13900K"),
     pcie={"devices": [dev("onboard NIC (model not named)", "0200")]},
     net=[{"operstate": "up"}],
     pkg_cstates=pkg("PC3"), wall=wall(12, "posted '12-13 W' with cable plugged"))
skip("B-21", "Duplicate of E-24 (same thread sdv5eu, same lspci); E-24 is kept.")
skip("B-22", "Duplicate of P0-15 (same STH thread 53305, same powertop/lspci output); P0-15 is kept.", weight=0.5)

# ======================= C: disk spin (Unraid + others) =======================
case("C-01", ["S3"], 1,
     "md_write_method was left at reconstruct write; setting it to Auto stopped the hourly whole-array spin-up (OP report, no measurement).",
     "File Activity: 'MODIFY => /mnt/disk9/Windows Backup/.../Config1.xml' hourly at :30; syslog 'emhttpd: read SMART /dev/sdh' / sdg / sdd on the whole array each hour; md_write_method reconstruct found in the thread; Unraid 6.12.8.",
     host={"unraid_version": "6.12.8"},
     unraid={"md_write_method": "1"},
     disks=[{"name": "disk9", "type": "Data"}],
     wakers=[{"disk": "disk9", "by": "Windows Backup (SMB client)", "kind": "smb-client", "period_min": 60}])
case("C-02", ["S6"], 2,
     "Clearing the stale diskUUID in the pool cfg stopped the wakes; a manual run of the same btrfs command woke a spun-down disk (A/B).",
     "iotop: 'btrfs filesystem show 32f96308-...' reading 12-75 MB/s every minute; pstree 'crond-sh-monitor-sh-btrfs'; syslog 'spinning down /dev/sdd' then 'read SMART /dev/sdd' ~65 s later; LSI SAS2308 + onboard SATA; Unraid 6.12.8.",
     host={"unraid_version": "6.12.8"},
     pcie={"devices": [dev("LSI SAS2308", "0107", SAS2308)]},
     wakers=[{"by": "btrfs filesystem show <uuid> (Dynamix monitor via crond)", "kind": "system", "period_min": 1}])
skip("C-03", "Duplicate of D-10 (same thread 193084, Home Assistant API poller); D-10 is kept.", ["S4", "A9"])
case("C-04", ["S3"], 1,
     "Setting md_write_method to Auto 'definitely solved' the all-disk reads every ~15 s (OP, no numbers). The setting value is implied by the fix, not read from config.",
     "OP text: 'one drive shows a write, all others show a similar read, and of course a parity write'; containers Plex, *arr, Nextcloud on the cache pool.",
     unraid={"md_write_method": "1"},
     containers=["Plex", "Sonarr", "Radarr", "Nextcloud"])
case("C-05", ND, 1,
     "Unresolved: rollback 7.3.1 -> 7.3.0 helped some users, not others; staff: read SMART only shows the disk was up.",
     "Syslog: 'spinning down /dev/sdj' / 'read SMART /dev/sdj' 2 s later, 'spinning down /dev/sdc' / 'read SMART /dev/sdc' 5 min later; Unraid 7.3.1.",
     host={"unraid_version": "7.3.1"},
     syslog_counts={"spinning_down": 2, "read_smart": 2})
case("C-06", ["S5"], 1,
     "Card swap is the discriminating test: SAS drives get read errors/disabled on spin-down behind the 9305-24i, spin down fine on the old 9201-16i.",
     "OP: 'storcli /c0 set smartpollinterval=65535 ... Un-supported Command'; 'If disks are spinned down manually ... read errors or just becomes disabled'; LSI 9305-24i (mpt3sas), kernel 6.18.58, SAS Spindown plugin, 9 SAS drives.",
     host={"kernel": "6.18.58"},
     pcie={"devices": [dev("LSI 9305-24i", "0107", driver="mpt3sas")]},
     unraid={"plugins": ["SAS Spin Down"]})
skip("C-07", "Prose only (no output); the fix (SAS Spin Down plugin install order) has no catalog cause.")
skip("C-08", "Hardware fault (bay/cable) localised by swap; the only observation (no spin-down line for one disk, lsof empty) has no per-disk facts field.")
case("C-09", ["S2", "A8"], 1,
     "appdata and system (docker/libvirt images) lived on array disks; moving them to a new cache pool let disks stay spun down (OP, no numbers).",
     "OP: manual spin-down lasts ~30 s; replier from diagnostics: 'appdata is on the array and system share'; no cache pool initially; Unraid 6.12.4.",
     host={"unraid_version": "6.12.4"},
     unraid={"shares": {"appdata": {"use_cache": "no"}, "system": {"use_cache": "no"}}})
case("C-10", ND, 1,
     "One Seagate IronWolf model on both controllers; went away with a later Unraid version, unattributed.",
     "Syslog: 'emhttpd: spinning down /dev/sdc' ... 'spinning up /dev/sdc' ... 'sdspin /dev/sdc up: 1'; HBA 'sd 5:0:2:0: [sdf] tag#1286 CDB: opcode=0x85'; Unraid 6.11.x, ST6000VN0041.",
     host={"unraid_version": "6.11.5"},
     syslog_counts={"spinning_down": 1, "spinning_up": 1})
skip("C-11", "Duplicate of D-01 (same thread 79994); D-01 is kept.", ["A2", "S2", "S1"])
skip("C-12", "No output posted (Open Files screenshot not transcribed); Cache Dirs fix vs appdata placement never separated.")
skip("C-13", "Prose only; the fix (SAS Spin Down plugin) has no catalog cause.")
skip("C-14", "UI state desync (drives were in standby per smartctl), not an idle-power cause.")
case("C-15", ["S4", "A9"], 0.5,
     "Traced: middlewared runs 'smartctl -x -jc' without -n standby every 90 min; manual '-n standby' left the drive asleep. TrueNAS.",
     "OP trace: wakes '17:14:12 and 18:44:14 (gap 5402 s)', 'smartctl -x /dev/sdX -jc' with parent middlewared.",
     wakers=[{"by": "smartctl -x -jc (parent middlewared)", "kind": "system", "period_min": 90}])
skip("C-16", "Collection of different users' causes across a 168k-char thread (first 20k read); no single system state.", weight=0.5)
skip("C-17", "Posted smartctl -n standby/-n sleep demonstration has no facts field; the fix flipped without a known change.", weight=0.5)
case("C-18", ["S4"], 0.5,
     "blktrace named smartctl reading every minute; removing smartmontools restored spin-down (A/B). OMV.",
     "OP blktrace: '8,16 2 45 60.026569181 16282 D R 36 [smartctl]' repeated every minute; omv-confdbadm '\"powermode\": \"standby\"'.",
     wakers=[{"by": "smartctl (smartd)", "kind": "system", "period_min": 1}])
skip("C-19", "Prose only; firmware explanation is a guess, first page only.", weight=0.5)
skip("C-20", "Only the first post was retrievable (prose); outcome not read.", weight=0.5)

# ======================= D: disk wakers =======================
case("D-01", ["A2", "S2", "S1"], 1,
     "Three fixes in sequence: Windows Quick Access pins (smbd in Open Files) and a Shield client, system share on disk1, then disk15 spin-down 'Never' set back to Default -> 'immediately spun down'.",
     "OP: 'lsof | grep disk15' shows shfs; Open Files: 'smbd was accessing my backup share'; Active Streams: Shield TV client; diagnostics: system share (docker.img, libvirt.img) on disk1 with cache=yes; disk15 spin-down 'Never'.",
     unraid={"per_disk_spindown": {"disk15": 0}, "shares": {"system": {"use_cache": "yes"}}},
     wakers=[{"by": "smbd (Windows PC, Quick Access pinned folders)", "kind": "smb-client"},
             {"by": "NVIDIA Shield TV", "kind": "smb-client"}])
case("D-02", ["A8", "S2"], 1,
     "Open Files exposed a container DB file left on disk1 (and, for a second user, syslog mirrored to an array share); moving them let disks sleep.",
     "OP: 'manually spin down, it starts back up within 10 seconds'; 'Used Open Files plugin ... found the file related to Disk 1, moved that file to cache'.",
     wakers=[{"disk": "disk1", "by": "docker container database file", "kind": "container"}])
case("D-03", ["A6", "A7"], 1,
     "File Activity showed Frigate's hourly retention offload and Sonarr/Radarr scheduled refreshes on the array; OP changed them, no later confirmation posted. Frigate has no own catalog ID (nearest A7).",
     "Syslog: 'read SMART /dev/sdg' / 'spinning down /dev/sdg' ~every 40-60 min; OP from File Activity: 'Frigate was offloading files every hour', 'Radarr/Sonarr has scheduled tasks running more than every hour'.",
     containers=["Frigate", "Radarr", "Sonarr"],
     wakers=[{"by": "Frigate", "kind": "container", "period_min": 60},
             {"by": "Radarr", "kind": "container"}, {"by": "Sonarr", "kind": "container"}])
case("D-04", ["S4", "A9"], 1,
     "Disabling the SMART pollers (Telegraf hddtemp, Autofan) fixed individual users on 6.9.0; one safe-mode user needed the 6.9.1 OS fix (X13).",
     "Syslog: 'read SMART /dev/sdk' / 'spinning down /dev/sdl'; user: 'every hour. A SMART query fires'; telegraf.conf '[inputs.hddtemp] enabled'; Autofan plugin; telegraf/varken containers; Unraid 6.9.0.",
     host={"unraid_version": "6.9.0"},
     containers=["telegraf", "varken"], unraid={"plugins": ["Dynamix Auto Fan Control"]})
case("D-05", ND, 1,
     "Unresolved: Plex opens the same MKVs every 6 h even with scans/tasks off, and the disk's start/stop count did not rise (the open may not even spin it up).",
     "File Activity: 'OPEN => /mnt/disk1/Data/Movies/...' at 01:15, 07:18, 13:22; OP: 'every 6 hours on the dot ... start stop count is not rising'; Plex the only container; Cache Dirs installed.",
     containers=["Plex"],
     wakers=[{"disk": "disk1", "by": "Plex", "kind": "container", "period_min": 360}])
skip("D-06", "No output posted (settings screenshots); same OP's Unraid-side thread D-07 carries the syslog.")
case("D-07", ["A5"], 1,
     "Moving the Plex scheduled-task window moved the all-disk spin-up (time correlation, vendor-acknowledged thumbnail bug); no fix exists.",
     "Syslog: 'spinning down /dev/sdd' / 'read SMART /dev/sdc' / 'read SMART /dev/sdb'; OP: 'at exactly 5AM all disks spun up'; appdata verified on cache.",
     containers=["Plex"])
skip("D-08", "Prose only ('narrowed the issue to Plex'); fix stated without any posted output.", ["A5"])
skip("D-09", "Prose only (screenshot not transcribed; File Activity empty); the HA poller was found by disabling it, not by a tool.", ["S4", "A9"])
case("D-10", ["S4", "A9"], 1,
     "A Home Assistant integration polling the Unraid API (SMART/temp) kept disks up; found by elimination after weeks; staff confirmed HA SMART reads spin drives.",
     "Syslog: 'spinning down /dev/sdd' then 'read SMART /dev/sdd' 1 s later (also sde); OP: 'Docker and VM completely disabled and it still happens'; Open Files/File Activity empty; Unraid 7.1.4, MSI H610M-E, i5-14600.",
     host={"unraid_version": "7.1.4", "board": "MSI H610M-E"}, cpu=intel("14th Gen Intel(R) Core(TM) i5-14600"),
     containers=[], vms=[],
     syslog_counts={"spinning_down": 2, "read_smart": 2})
case("D-11", ["A7", "A8"], 1,
     "Nextcloud DEBUG log on an array share written every 15 min, and Transmission config/log on the array; moving them stopped it.",
     "OP: 'Every 15 minutes does nextcloud write to this file [nextcloud.log]'; 'transmission docker container constantly reading the transmission.log and blocklist.bin from the array'; Unraid 6.7.0.",
     host={"unraid_version": "6.7.0"},
     containers=["Nextcloud", "Transmission"],
     wakers=[{"by": "Nextcloud", "kind": "container", "period_min": 15},
             {"by": "Transmission", "kind": "container"}])
case("D-12", ["A1"], 1,
     "Disabling dockers one at a time pinned it on qBittorrent seeding 850 torrents from disk1 (removal test); no fix applied yet.",
     "OP: 'disk 1 is always on ... disabling dockers I've discovered its QBittorrent'; 'emhttpd: read SMART /dev/sdc'; 3x12TB (1 parity), NVMe cache, appdata on cache.",
     containers=["qBittorrent"])
case("D-13", ["A6"], 1,
     "Bazarr's scheduled subtitle sync/search was the culprit; weekly/manual schedule gave ~70% HDD idle time.",
     "OP text: 'spin-down schedule ... set to an hour'; File Activity screenshot (not transcribed); containers Sonarr/Radarr/Bazarr.",
     unraid={"spindown_delay_default": 60},
     containers=["Sonarr", "Radarr", "Bazarr"])
case("D-14", ["S3", "A2", "A10"], 1,
     "Windows File History hourly backup to an SMB share woke ALL disks because reconstruct write was on; marked solved (which change OP kept is not stated).",
     "Syslog: 'read SMART /dev/sdk' ... all drives together every ~30 min; spin-down 15 min; regular: 'reconstruct writes' enabled; Scrutiny docker stopped first; Unraid 6.11.5.",
     host={"unraid_version": "6.11.5"},
     unraid={"md_write_method": "1", "spindown_delay_default": 15})
case("D-15", ND, 1,
     "Unresolved: Scrutiny, reconstruct write, Plex scans all suspected; maintenance-mode test kept disks down.",
     "OP: 'spin up again with the SMART' 10-15 min after spin-down; 'I have reconstruct write turned on'; 2 h spin-down; Cache Dirs; Plex every 2 h; Scrutiny docker.",
     unraid={"md_write_method": "1", "spindown_delay_default": 120,
             "plugins": ["Dynamix Cache Directories"]},
     containers=["Scrutiny", "Plex"])
skip("D-16", "The posted reads (~3.4 KB/s, not in Open Files/File Activity) carry no disk names or window; the fix (consolidating leftover share directories) has no catalog cause and its mechanism is inferred.")
skip("D-17", "Prose only; the staff explanation was not applied (OP had not rebuilt).")
case("D-18", ND, 1,
     "Unresolved: staff blamed the aacraid controller/drive combination for read errors right after spin-up and advised disabling spin-down; no test. The read-error lines have no facts field.",
     "Syslog: 'read SMART /dev/sdj' then 10 s later 'I/O error, dev sdj ... md: disk1 read error'; lspci: Adaptec Series 7 RAID bus controller (aacraid); 5 data disks.",
     pcie={"devices": [dev("Adaptec Series 7", "0104", driver="aacraid")]},
     syslog_counts={"read_smart": 1})

# ======================= E: mixed =======================
case("E-01", ["X2", "P5"], 2,
     "Lexar NM620 held the package at C2 on two platforms; Samsung 970 EVO Plus -> C6 (T20) / C8 (M900, 7 -> 4.6 W).",
     "OP text: with Lexar NM620 'the XEON can't get below C2 anymore'; Dell T20 Xeon, passive PCIe M.2 adapter.",
     host={"board": "Dell PowerEdge T20"},
     pcie={"devices": [dev("Lexar NM620 2TB (passive PCIe M.2 adapter)", "0108")]},
     pkg_cstates=pkg("PC2"))
case("E-02", ND, 0.5,
     "Unresolved; powertop lists package rows to C10 but everything above C3 stays 0%. Ubuntu.",
     "OP: 'as low as to C10. However everything greater than C3 remains at 0%'; i3-13400f-class, ASUS Prime H610I-Plus / ASRock B660M-ITX/ac, Lexar NM620, powertop 2.15.",
     pcie={"devices": [dev("Lexar NM620", "0108")]},
     pkg_cstates=pkg("PC3", PC6=0, PC7=0, PC8=0, PC9=0, PC10=0))
case("E-03", ND, 1,
     "Unresolved: same board Proxmox ~PC10 90%+ vs Unraid rc4 40% C10; kernel guessed, untested.",
     "OP: 'unraid is 40% at C10 20% at C8 and random stuff in other states', '12W idle with X710'; Unraid 6.12.0-rc4.1 (kernel 6.1.26), Asus Prime Z790M-Plus D4, X710-DA2.",
     host={"unraid_version": "6.12.0-rc4.1", "kernel": "6.1.26", "board": "Asus Prime Z790M-Plus D4"},
     pcie={"devices": [dev("Intel X710-DA2", "0200")]},
     pkg_cstates=pkg("PC10", PC8=20, PC10=40), wall=wall(12, "posted '12W idle with X710'"))
skip("E-04", "Generalisation across many users' boards, no single system state.")
case("E-05", ND, 1,
     "No cause: OP notes powertop package rows do not sum to 100% (tool cannot read the CPU); 13 W idle is already low.",
     "OP: 'it shows C8 for some percentage, the total of all C-states is far less than 100%'; '13W idle with 3 HDD spun down'; Gigabyte B760M DS3H, i5-13600K, powertop 2.15.",
     host={"board": "Gigabyte B760M DS3H"}, cpu=intel("13th Gen Intel(R) Core(TM) i5-13600K"),
     pkg_cstates=pkg("PC8"), wall=wall(13, "posted, 3 HDD spun down"))
case("E-06", ND, 1,
     "OP never reported back; the loadline/PSU fix was on a replier's different box.",
     "OP: 'cannot seem to get my system to go past C3 ... 50w as a bare minimum with all drives spun down'; Maximus VI Gene, i7-4790K, Quadro P4000, ~10 drives, Unraid 6.11 (kernel 5.19.17).",
     host={"unraid_version": "6.11", "kernel": "5.19.17", "board": "Asus Maximus VI Gene"},
     cpu=intel("Intel(R) Core(TM) i7-4790K CPU"),
     pcie={"devices": [dev("NVIDIA Quadro P4000", "0300")]},
     pkg_cstates=pkg("PC3"), wall=wall(50, "posted minimum, drives spun down"))
case("E-07", ["B1", "B5"], 1,
     "Enabling BIOS 'Platform Power Management' plus disabling onboard audio gave 25-28 W (before value not posted).",
     "lspci: 'LnkCtl: ASPM Disabled' on LSI SAS2008 and TBS tuner, 'ASPM L1 Enabled' only on NVMe; dmesg 'ACPI FADT declares the system doesn't support PCIe ASPM, so disable it', 'mpt3sas 0000:01:00.0: can't disable ASPM; OS doesn't have ASPM control'.",
     firmware_aspm={"fadt_unsupported": True,
                    "lines": ["ACPI FADT declares the system doesn't support PCIe ASPM, so disable it",
                              "mpt3sas 0000:01:00.0: can't disable ASPM; OS doesn't have ASPM control"]},
     pcie={"devices": [dev("LSI SAS2008", "0107", SAS2008, bdf="01:00.0", driver="mpt3sas", aspm_ctl="Disabled"),
                       dev("TBS DVB tuner", "0400", aspm_ctl="Disabled"),
                       dev("Toshiba NVMe", "0108", aspm_ctl="L1 Enabled")]})
case("E-08", ["G1"], 2,
     "nvidia persistence brought the GPU 25 W -> 12 W (measured). The BIOS C-state 'auto' -> enabled change (none -> C3) is BIOS-only and not encoded.",
     "OP: 'It now shows its reaching c3' after BIOS (before: no package state); 'nvidia-smi --persistence-mode=1 ... brought the gpu from 25w down to 12w'; Unraid 6.10.3.",
     host={"unraid_version": "6.10.3"},
     gpu={"nvidia_driver_loaded": True},
     pcie={"devices": [dev("NVIDIA GPU (model not named)", "0300")]},
     pkg_cstates=pkg("C0"))
case("E-09", ND, 1,
     "BIOS F21 update made idle ~70 W worse (governor options gone, CPU stuck at 4.5 GHz); unresolved. The earlier 25-45 -> 6-12 W came from several changes at once.",
     "OP: after BIOS F21 'CPU stuck at 4.5GHz even in powersave', '90Watts idle'; i5-10600K, Gigabyte Z490I Aorus Ultra.",
     host={"board": "Gigabyte Z490I Aorus Ultra", "bios_version": "F21"},
     cpu=intel("Intel(R) Core(TM) i5-10600K CPU"), cpufreq={"governor": "powersave"},
     wall=wall(90, "posted '90Watts idle' after BIOS F21"))
case("E-10", ["P4"], 0.5,
     "Measured matrix: with the JMB585 the package only reaches C3 ('lspci -vvv confirms that ASPM is not supported'); removing cards 11.6 W. Facts are the JMB585 configuration. Ubuntu live.",
     "OP: 'With JMB585 CPU PKG is only able to reach C3 / lspci -vvv confirms that ASPM is not supported on that card'; Supermicro X12SAE, Xeon W-1290P.",
     host={"board": "Supermicro X12SAE"}, cpu=intel("Intel(R) Xeon(R) W-1290P CPU"),
     pcie={"devices": [dev("JMicron JMB585", "0106", JMB585, aspm_cap="not supported")]},
     pkg_cstates=pkg("PC3"))
case("E-11", ["G1", "G2"], 2,
     "Unbinding the RTX 3070 from vfio and running nvidia-persistenced while the VM is off: 66 W -> 42 W.",
     "OP: 'Unraid (bare metal) + drive spin down + VMs OFF: 66 Watts'; powertop shows only 'C1, C2 and C3'; RTX 3070 passthrough (vfio); i5-11600K.",
     cpu=intel("11th Gen Intel(R) Core(TM) i5-11600K"),
     pcie={"devices": [dev("NVIDIA GeForce RTX 3070", "0300", driver="vfio-pci")]},
     pkg_cstates=pkg("PC3"), wall=wall(66, "posted, drives spun down, VMs off"))
case("E-12", ["C3", "X3"], 0.5,
     "Same X710-DA2: CPU x16 slot -> package C2/C3, chipset x4 slot works deeper (reader A/B). Blog comment.",
     "Reader: 'my X710-da2 ... in x16 package c-state goes only to c2/c3' (works in x4 slot); ASUS Prime B760M D4.",
     host={"board": "ASUS Prime B760M D4"},
     pcie={"devices": [dev("Intel X710-DA2", "0200", lanes="cpu")]},
     pkg_cstates=pkg("PC3"))
case("E-13", ["C3", "X3"], 0.5,
     "Moving the dGPU from the CPU-lane slot to a chipset slot: C2 99% <26 W -> C2/C3 mix <22 W (measured). Blog comment.",
     "Reader: 'C10 state for all the cores ... CPU lanes I cannot go beyond package C2 for 99% ... below 26W'; B760, i3 without iGPU, discrete GPU.",
     pcie={"devices": [dev("discrete GPU (model not named)", "0300", lanes="cpu")]},
     pkg_cstates=pkg("PC2", PC2=99), wall=wall(26, "posted 'stably below 26W'"))
case("E-14", ND, 0.5,
     "Unresolved: any device on onboard PCH SATA held C2; LPM/hotplug BIOS changes did not help. Linux live USB.",
     "OP: 'as soon as I connect a devices over SATA onboard C2 is maximum'; unplugging 'will go to pc6 immediately'; ASUS Prime B560M-A-class, ASM1166 in M.2_2.",
     pcie={"devices": [dev("ASMedia ASM1166 (M.2)", "0106", ASM1166)]},
     pkg_cstates=pkg("PC2"))
case("E-15", ["P2"], 0.5,
     "Without the RTL8125: pc10 55.8% -> 97.8%, 6.7-8.1 W -> 6.4-6.7 W (measured). Arch Linux.",
     "Reader powertop with LAN: 'C2 (pc2) 0,7% C3 1,3% C6 41,1% C10 55,8%'; '6.7-8.1W with NIC'; ASUS TUF B760M-Plus WiFi D4, i5-13500, RTL8125.",
     host={"board": "ASUS TUF B760M-Plus WiFi D4"}, cpu=intel("13th Gen Intel(R) Core(TM) i5-13500"),
     pcie={"devices": [dev("Realtek RTL8125", "0200", RTL8125)]},
     pkg_cstates=pkg("PC10", PC2=0.7, PC3=1.3, PC6=41.1, PC10=55.8),
     wall=wall(6.7, "posted '6.7-8.1W' with NIC"))
case("E-16", ["P2", "X16", "B5"], 0.5,
     "Unconfigured onboard Realtek (enabled, not activated) held 50% C3 while the i350 was used; disabling it in BIOS fixed it. Debian router.",
     "Author: 'built-in Realtek NIC was enabled in the BIOS but was NOT activated ... spend 50% of the time in C3'; ASUS H770, i3-12100, i350-T4.",
     host={"board": "ASUS H770"}, cpu=intel("12th Gen Intel(R) Core(TM) i3-12100"),
     pcie={"devices": [dev("Realtek onboard NIC (not configured)", "0200"),
                       dev("Intel I350-T4", "0200", "8086:1521", driver="igb")]},
     pkg_cstates=pkg(None, PC3=50))
case("E-17", ND, 0.5,
     "Board swap (ASRock -> ASUS) took PC3/15 W -> PC10/7.2 W with display and USB dongle unplugged; BIOS/board difference is not OS-readable. Ubuntu.",
     "Reader on ASRock: 'after force-ably enabling ASPM on the Realtek card, I couldn't get lower the PC-3 ... ~15 watts'; ASRock B760M Pro RS, i5-12600K, 980 Pro.",
     host={"board": "ASRock B760M Pro RS"}, cpu=intel("12th Gen Intel(R) Core(TM) i5-12600K"),
     pcie={"devices": [dev("Realtek onboard NIC (ASPM forced)", "0200", aspm_ctl="L1 Enabled"),
                       dev("Samsung 980 Pro", "0108")]},
     pkg_cstates=pkg("PC3"), wall=wall(15, "posted '~15 watts'"))
case("E-18", ["X4", "X5"], 0.5,
     "Ignoring LTR for SATA and SOUTHPORT_G (the AST1150 BMC bridge) gave PC10 (without CPU-attached NVMe/Arc); C2 52-57 W vs C6/C10 32-35 W at the wall. Policy powersave alone enabled L1 on the bridge but stayed PC2.",
     "OP lspci: '00:1c.7 ... LnkCtl: ASPM Disabled', '07:00.0 PCI bridge: ASRock Incorporation Device 1150 ... ASPM Disabled'; 'CPU sits at C7 (cc7), but package doesn't go below C2 (pc2)'; ASRock Rack W680D4ID-2T/G5/X550, i9-14900K, Kingston DC2000B x2, kernel 6.11.",
     host={"kernel": "6.11", "board": "ASRock Rack W680D4ID-2T/G5/X550"},
     cpu=intel("14th Gen Intel(R) Core(TM) i9-14900K"),
     pcie={"devices": [dev("PCH root port", "0604", bdf="00:1c.7", lanes="chipset", aspm_ctl="Disabled"),
                       dev("ASRock Incorporation Device 1150 (AST1150 BMC bridge)", "0604", bdf="07:00.0",
                           root_port="00:1c.7", aspm_ctl="Disabled"),
                       dev("Intel X550", "0200"),
                       dev("Kingston DC2000B", "0108"), dev("Kingston DC2000B", "0108")]},
     pkg_cstates=pkg("PC2"), wall=wall(52, "posted '52-57W' at C2"))
case("E-19", ["B1", "P2", "X11"], 0.5,
     "Hidden BIOS 'Low Power S0 Idle Capability' + RTL8125B disabled + RAM locked 2100 MHz at once: PC3/15 W -> PC6/9 W.",
     "Reader: 'brought it down to 9W from 15W and to PC6 from PC3 by ... Disable RTL8125B in BIOS'; board not stated.",
     pcie={"devices": [dev("Realtek RTL8125B", "0200", RTL8125)]},
     pkg_cstates=pkg("PC3"), wall=wall(15, "posted, before the changes"))
case("E-20", ND, 0.5,
     "Unresolved Arrow Lake case: package 'cannot get past C2' per powertop while intel_idle maps states to C3_ACPI (B4 measurement trap); microcode/kernel versions changed idle. Ubuntu.",
     "OP: 'ASPM is enabled on all devices ... the CPU just cannot get past C2 ... over 20W'; Core Ultra 265K, ASUS W880-ACE / Z890M Prime, kernel 6.15.",
     host={"kernel": "6.15"}, cpu=intel("Intel(R) Core(TM) Ultra 7 265K"),
     pkg_cstates=pkg("PC2"), wall=wall(20, "posted 'over 20W'"))
case("E-21", ND, 1,
     "Unresolved, no replies; stripped build (HBA unplugged) still ~95% C2 at 77 W.",
     "OP: 'on powertop even after auto-tune, I'm about 95% on C2 ... even with [HBA] unplugged'; 'current idle load is 77W'; i5-12500, MSI MAG B660M Bazooka DDR4.",
     host={"board": "MSI MAG B660M Bazooka DDR4"}, cpu=intel("12th Gen Intel(R) Core(TM) i5-12500"),
     pkg_cstates=pkg("PC2", PC2=95), wall=wall(77, "posted"))
case("E-22", ND, 1,
     "Bug report with no replies: C10 on 6.12.4, only C2 on later versions; X13 needs history the fixture does not have.",
     "OP: '6.12.4 is the last version where I can reach C10 with my I5 13500. All versions above only allow C2'.",
     cpu=intel("13th Gen Intel(R) Core(TM) i5-13500"),
     pkg_cstates=pkg("PC2"))
skip("E-23", "Duplicate of P0-08 (same reddit thread 11mfsl5); P0-08 is kept.")
case("E-24", ND, 1,
     "Unresolved: L1 enabled on bridges and NVMe, L1 substates capable but not enabled; intel_pstate disabled; nobody found the cause.",
     "OP lspci: 'LnkCtl: ASPM L1 Enabled' on bridges, 'L1SubCtl1: PCI-PM_L1.2- PCI-PM_L1.1- ASPM_L1.2- ASPM_L1.1-' despite 'L1SubCap: ... ASPM_L1.2+'; 'it never goes lower the pc3'; MSI MAG B460 Torpedo, i3-10100, Unraid 6.10.0-rc2, intel_pstate disabled via syslinux.",
     host={"unraid_version": "6.10.0-rc2", "board": "MSI MAG B460 Torpedo", "cmdline": "intel_pstate=disable"},
     cpu=intel("Intel(R) Core(TM) i3-10100 CPU"), cpufreq={"driver": "acpi-cpufreq"},
     pcie={"devices": [dev("PCH root port", "0604", aspm_ctl="L1 Enabled"),
                       dev("NVMe SSD", "0108", aspm_ctl="L1 Enabled",
                           l1ss_cap={"ASPM_L1.2": True},
                           l1ss_ctl={"PCI-PM_L1.2": False, "PCI-PM_L1.1": False,
                                     "ASPM_L1.2": False, "ASPM_L1.1": False})]},
     pkg_cstates=pkg("PC3"))
skip("E-25", "Duplicate of P0-13 (same Intel community thread; only a search snippet was read).")


def main():
    src, out = sys.argv[1], sys.argv[2]
    rows = [json.loads(l) for l in open(src, encoding="utf-8") if l.strip()]
    ids = [r["id"] for r in rows]
    missing = [i for i in ids if i not in C]
    extra = [i for i in C if i not in ids]
    if missing or extra:
        sys.exit(f"missing={missing} extra={extra}")
    index = ["id\treplayable\texpected\tweight\treason"]
    for r in rows:
        cid = r["id"]
        d = C[cid]
        url = r["url"].split(" ")[0]
        exp = d["expected"]
        if d.get("replayable", True):
            obj = {"case": {"id": cid, "url": url, "weight": d["weight"], "replayable": True,
                            "expected": exp, "expected_note": d["note"], "facts_from": d["facts_from"]},
                   "facts": dict({"schema_version": 1}, **d["facts"])}
            reason = d["note"]
            w = d["weight"]
        else:
            obj = {"case": {"id": cid, "url": url, "weight": d["weight"], "replayable": False,
                            "expected": exp, "not_replayable_reason": d["reason"]}}
            if d.get("note"):
                obj["case"]["expected_note"] = d["note"]
            reason = d["reason"]
            w = d["weight"]
        with open(f"{out}/{cid}.json", "w", encoding="utf-8") as f:
            json.dump(obj, f, indent=2, ensure_ascii=False)
            f.write("\n")
        expstr = exp if isinstance(exp, str) else ",".join(exp)
        short = reason.replace("\t", " ")[:160]
        index.append(f"{cid}\t{str(obj['case']['replayable']).lower()}\t{expstr}\t{w}\t{short}")
    with open(f"{out}/INDEX.tsv", "w", encoding="utf-8") as f:
        f.write("\n".join(index) + "\n")
    print(f"wrote {len(rows)} cases + INDEX.tsv to {out}")


if __name__ == "__main__":
    main()
