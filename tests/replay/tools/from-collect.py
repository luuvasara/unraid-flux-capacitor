#!/usr/bin/env python3
"""from-collect.py RAW-COLLECT EXTRA PKGC HOST > facts.json
Turns the case-study capture (research/power-lens/cases/scripts/collect.sh output, plus the signals MSR and boot-log
captures) into a flux-collect facts document, so the engine can be checked against the hand-built stacks
(cases/<host>/stack.md). The lspci section goes through flux-collect's own parser. Run with python3 -I."""
import json, re, subprocess, sys, os
raw, extra, pkgc, host = sys.argv[1:5]
T = open(raw, encoding="utf-8", errors="replace").read()
sec = {}
for m in re.finditer(r"^===== (.*?)\n(.*?)(?=^===== |\Z)", T, re.S | re.M):
    sec[m.group(1).strip()] = m.group(2)
HERE = os.path.dirname(os.path.abspath(__file__))
COLLECT = os.path.join(HERE, "../../../src/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect")
lsp = "\n".join(l for l in sec["lspci -vvv (full)"].splitlines() if not re.search(r"Serial Number|SerNum", l, re.I)) + "\n"
pci = json.loads(subprocess.run(["bash", COLLECT, "--parse-lspci", "/dev/stdin"], input=lsp, capture_output=True, text=True, check=True).stdout)
f = {"schema_version": 1, "collector": "from-collect.py (case-study capture)", "window_s": 60.0}
lscpu = sec["lscpu"]
f["cpu"] = {"vendor": re.search(r"Vendor ID:\s*(\S+)", lscpu).group(1), "model": re.search(r"Model name:\s*(.*)", lscpu).group(1).strip(),
            "threads": int(re.search(r"^CPU\(s\):\s*(\d+)", lscpu, re.M).group(1))}
f["host"] = {"unraid_version": re.search(r'version="([^"]+)"', sec["var.ini selected"]).group(1), "cmdline": sec["cmdline"].strip()}
f["pcie"] = {"aspm_policy": None, "devices": pci}
ex = open(extra).read()
hostlines = [l for l in ex.splitlines() if f" {host} kernel:" in l]
f["firmware_aspm"] = {"source": "syslog", "fadt_unsupported": any("FADT indicates ASPM is unsupported" in l for l in hostlines),
                      "os_controls_pcie": any(re.search(r"_OSC: OS now controls \[[^]]*PCIeCapability", l) for l in hostlines), "lines": []}
# MSR: limit + residency (counters since boot are 0 on both; the 60 s window had PC2 delta 0 on one host)
pk = open(pkgc).read().split("### ")
blk = [b for b in pk if b.startswith(host)][0]
f["pkg_cstates"] = {"available": True, "source": "msr", "pkg_cst_limit_raw": int(re.search(r"limit_field=(\d+)", blk).group(1)),
                    "pkg_cst_locked": re.search(r"lock_bit15=(\d)", blk).group(1) == "1",
                    "residency_pct": {k: float(v) for k, v in re.findall(r"(PC\d+) ([0-9.]+)%", blk)}}
# 60 s sample: RAPL, cpuidle per state, LOC interrupts
s = sec["60 s sample"]
a = re.search(r"snapA (\d+)\|([^|]*)\|([^|]*)\|(\d+)", s); b = re.search(r"snapB (\d+)\|([^|]*)\|([^|]*)\|(\d+)", s)
dt = (int(b.group(1)) - int(a.group(1))) / 1e9
ea, eb = a.group(2).split(), b.group(2).split()
f["rapl"] = {"available": True, "package_w": round((int(eb[0]) - int(ea[0])) / 1e6 / dt, 2), "core_w": round((int(eb[1]) - int(ea[1])) / 1e6 / dt, 2)}
names = ["POLL", "C1E", "C6", "C8", "C10"]
ta, tb = [int(x) for x in a.group(3).split()], [int(x) for x in b.group(3).split()]
n = f["cpu"]["threads"]
f["cpuidle"] = {"driver": "intel_idle", "states": [{"index": i, "name": names[i], "residency_pct": round(100 * (tb[i] - ta[i]) / (dt * 1e6 * n), 2), "disabled_cpus": 0} for i in range(5)]}
loc = (int(b.group(4)) - int(a.group(4))) / dt
f["interrupts"] = {"total_per_s": round(loc, 1), "top": [{"irq": "LOC", "per_s": round(loc, 1), "name": "Local timer interrupts (LOC only; the capture summed nothing else)"}]}
# disks.ini / devs.ini
def ini(txt, src):
    out = []
    for line in txt.splitlines():
        m = re.match(r'\["([^"]+)"\]\s*(.*)', line)
        if not m: continue
        d = {"section": m.group(1), "source": src}
        for k, v in re.findall(r"(\w+)=(\S*)", m.group(2)):
            d[k] = int(v) if re.fullmatch(r"-?\d+", v) else v
        out.append(d)
    return out
f["disks"] = ini(sec["disks.ini (no id/serial fields)"], "array") + ini(sec["devs.ini (no id)"], "unassigned")
blk_rot = {}
for line in sec["block -> controller path"].splitlines():
    m = re.match(r"(\S+) .* rot=(\d)", line)
    if m: blk_rot[m.group(1)] = {"rotational": int(m.group(2))}
f["block"] = blk_rot
da = dict((x.split(":")[0], x.split(":")[1:]) for x in re.search(r"diskA (.*)", s).group(1).split())
db = dict((x.split(":")[0], x.split(":")[1:]) for x in re.search(r"diskB (.*)", s).group(1).split())
f["diskstats_delta"] = {k: {"reads": int(db[k][0]) - int(v[0]), "writes": int(db[k][1]) - int(v[1])} for k, v in da.items() if k in db}
# SATA hosts
f["sata"] = []
for line in sec["scsi_host -> pci + alpm"].splitlines():
    m = re.match(r"(host\d+) (\S+) lpm=(\S+) path=(\S+)", line)
    if m:
        bdf = re.findall(r"[0-9a-f]{4}:([0-9a-f]{2}:[0-9a-f]{2}\.[0-9a-f])", m.group(4))
        f["sata"].append({"host": m.group(1), "proc_name": m.group(2), "policy": None if m.group(3) == "cat:" else m.group(3),
                          "controller": bdf[-1] if bdf else None, "usb": "/usb" in m.group(4)})
var = dict(re.findall(r'^(\w+)="([^"]*)"', sec["var.ini selected"], re.M))
cfg = dict(re.findall(r'^(\w+(?:\.\d+)?)="([^"]*)"', sec["disk.cfg selected"], re.M))
f["unraid"] = {"spindown_delay_default": int(cfg.get("spindownDelay", "0")), "md_write_method": var.get("md_write_method"),
               "poll_attributes_s": int(cfg.get("poll_attributes", "0") or 0), "md_resync": int(var.get("mdResync", "0")),
               "per_disk_spindown": {k.split(".")[1]: int(v) for k, v in cfg.items() if k.startswith("diskSpindownDelay.") and v != "-1"}}
cz = sec["C-10: LPM: kernel config + who changed it"] if "C-10: LPM: kernel config + who changed it" in sec else sec.get("C-10 LPM: kernel config + who changed it", "")
at = re.search(r'SATA_LINK_PM="([^"]*)"', cz)
f["writers"] = {"autotweak": {"installed": "/boot/config/plugins/autotweak.plg" in cz, "sata_link_pm": at.group(1) if at else ""},
                "tips_and_tweaks": {"installed": "tips.and.tweaks.plg" in cz}, "go_sets_lpm": False}
up = dict(re.findall(r"^([\w.]+): (.*)$", sec["UPS full"], re.M))
num = lambda k: float(up[k]) if k in up and re.fullmatch(r"-?[0-9.]+", up[k]) else None
f["ups"] = {"source": "nut", "model": up.get("device.model"), "driver": up.get("driver.name"), "load_pct": num("ups.load"), "realpower_w": num("ups.realpower"),
            "power_va": num("ups.power"), "realpower_nominal_w": num("ups.realpower.nominal"), "power_nominal_va": num("ups.power.nominal")}
f["containers"] = [l.split("\t")[0] for l in sec["docker ps"].splitlines() if l.strip()]
vl = [l.split() for l in sec["virsh"].splitlines() if re.match(r"\s*\d+\s+\S+\s+running", l)]
f["vms"] = [v[1] for v in vl]
sc = dict(re.findall(r"^(.*?): (\d+)$", sec["syslog counts (since boot)"], re.M))
f["syslog_counts"] = {"aer": 0, "read_smart": int(sc.get("read SMART", 0)), "spinning_up": int(sc.get("spinning up", 0)),
                      "spinning_down": int(sc.get("spinning down", 0)), "hard_resetting_link": int(sc.get("hard resetting link", 0)),
                      "_note": "aer set to 0: the capture's raw 'AER:' count was boot 'enabled' lines (cases/SUMMARY.md D7)"}
net = []
# the capture runs `ethtool -i eth0` only (cases/scripts/collect.sh): its driver line is eth0's, and another interface's
# driver is not known (U25: it used to be copied to every ethN)
drv0 = (re.search(r"^driver: (\S+)", sec["eth link"], re.M) or [None, None])[1]
for line in sec["eth link"].splitlines():
    m = re.match(r"(eth\d+) speed=(\d+) mtu=(\d+) oper=(\w+)", line)
    if m: net.append({"iface": m.group(1), "speed_mbps": int(m.group(2)), "mtu": int(m.group(3)), "operstate": m.group(4),
                      "driver": drv0 if m.group(1) == "eth0" else None})
f["net"] = net
json.dump(f, sys.stdout, indent=1)
print()
