#!/bin/bash
# parser-test.sh - flux-collect's lspci parser on two real captures (anonymised: serial and subsystem lines removed), and the
# collector's robustness on a machine that is not Unraid (no root, no emhttp files): it must still print valid JSON.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
S=src/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect
fails=0
chk() { # FILE BDF JQ-EXPR EXPECTED
  local got; got=$(bash "$S" --parse-lspci "tests/captures/$1" | jq -r --arg b "$2" ".[] | select(.bdf==\$b) | $3")
  if [ "$got" = "$4" ]; then echo "ok   $1 $2 $3 = $4"; else echo "FAIL $1 $2 $3: got '$got', want '$4'"; fails=$((fails + 1)); fi
}
chk example-a-lspci-vvv-nn.txt 08:00.0 .aspm_cap "L0s"                 # LSI SAS2008: no L1 in hardware
chk example-a-lspci-vvv-nn.txt 08:00.0 .aspm_ctl "Disabled"
chk example-a-lspci-vvv-nn.txt 08:00.0 .root_port "00:1d.0"
chk example-a-lspci-vvv-nn.txt 08:00.0 .lanes "chipset"
chk example-a-lspci-vvv-nn.txt 08:00.0 .class_code "0107"
chk example-a-lspci-vvv-nn.txt 08:00.0 .vendor_device "1000:0072"
chk example-a-lspci-vvv-nn.txt 06:00.0 .aspm_cap "L0s L1"              # RTL8125: capable, off
chk example-a-lspci-vvv-nn.txt 06:00.0 .driver "r8125"
chk example-a-lspci-vvv-nn.txt 01:00.0 .lanes "cpu"                    # NVMe under the CPU's 00:06.0
chk example-a-lspci-vvv-nn.txt 01:00.0 '.l1ss_cap["ASPM_L1.2"]' "true"
chk example-a-lspci-vvv-nn.txt 01:00.0 '.l1ss_ctl["ASPM_L1.2"]' "false"
chk example-a-lspci-vvv-nn.txt 00:1b.0 .width "0"                      # empty slot: link down
chk example-b-lspci-vvv-nn.txt 00:01.0 .aspm_cap "not supported"     # FADT box: root ports report no ASPM
chk example-b-lspci-vvv-nn.txt 03:00.0 .lanes "cpu"                  # ASM1164 behind a PCIe switch on the CPU x16 port
chk example-b-lspci-vvv-nn.txt 03:00.0 '.upstream | join(">")' "00:01.0>01:00.0>02:00.0"
chk example-b-lspci-vvv-nn.txt 0a:00.0 .aspm_ctl "Disabled"
n=$(bash "$S" --parse-lspci tests/captures/example-a-lspci-vvv-nn.txt | jq length)
[ "$n" -ge 30 ] && echo "ok   example-a functions parsed: $n" || { echo "FAIL example-a functions parsed: $n"; fails=$((fails + 1)); }
# control: a wrong expectation must fail
out=$(chk example-a-lspci-vvv-nn.txt 08:00.0 .aspm_cap "L1"); case $out in FAIL*) echo "ok   control: a wrong value is caught" ;; *) echo "FAIL control"; fails=$((fails + 1)) ;; esac
# collector on a non-Unraid host, as a normal user, 1 s window
J=$(bash "$S" --window 1 2>/dev/null); rc=$?
if [ $rc = 0 ] && jq -e '.schema_version == 1 and (.pcie.devices | type) == "array" and (.notes | type) == "array"' <<<"$J" >/dev/null; then
  echo "ok   collector runs without root or Unraid files (rc 0, valid JSON, $(jq '.notes | length' <<<"$J") notes)"
else echo "FAIL collector robustness rc=$rc: $(head -c 300 <<<"$J")"; fails=$((fails + 1)); fi
# collector on a fixture tree (tests/collector-root): CRLF disk.cfg/shares cfg as emhttpd writes them, the FADT line only in
# a rotated syslog (dmesg wrapped), hot-plug flagged SATA ports of which one has a drive, a stale devs.ini entry
J=$(FLUX_TEST_ROOT="$PWD/tests/collector-root" bash "$S" --window 1); rc=$?
fx() { local got; got=$(jq -c "$1" <<<"$J"); if [ "$got" = "$2" ]; then echo "ok   fixture root: $1 = $2"; else echo "FAIL fixture root: $1: got $got, want $2"; fails=$((fails + 1)); fi; }
[ $rc = 0 ] || { echo "FAIL fixture root run rc=$rc"; fails=$((fails + 1)); }
fx .unraid.spindown_delay_default 0                       # disk.cfg is CRLF and var.ini has no spindownDelay here
fx .unraid.spindown_delay_source '"disk.cfg"'
fx .unraid.per_disk_spindown '{"3":15}'
fx .unraid.shares.system.use_cache '"prefer"'
fx .firmware_aspm.fadt_unsupported true                   # only in syslog.1
fx .firmware_aspm.source '"dmesg+syslog"'
fx '.sata_lpm_ext | [.ports, .populated, .populated_ports]' '[3,1,[9]]'   # ata9/10/11 flagged, only ata9 has a drive; ata9 twice in the logs
fx .sata_lpm_ext_ports 3
fx '.block.sdd | [.model, .ata_port]' '["TOSHIBA HDWD120",9]'
fx '[.block.sdd.vendor, .block.sdb.vendor]' '["ATA","SEAGATE"]'   # the HBA swap check reads it: ATA = a SATA drive (F12)
# the devices the AER lines name (domain 0000 dropped, another domain kept) and the ports that reset (U8, U14)
fx '.syslog_counts | [.aer_devices, .hard_reset_ports]' '[["0001:00:02.0","0001:03:00.0","00:1c.4","07:00.0"],[9,12]]'
fx '[.slots[] | [.designation, .bus, .source]]' '[["PCIEX16_1","0000:01:00.0","smbios"],["M2_1","0000:07:00.0","smbios"],["3","0000:0b:00","sysfs"]]'   # the Available slot at ff:1f.7 is dropped
fx '.pci_sysfs["00:1c.4"]' '{"sec":29,"sub":29,"iommu_group":""}'
fx '.pci_sysfs["07:00.0"].iommu_group' '"12"'
# 2026.12.11d (truth audit): the whole model from udev when it extends the 16-character sysfs one, never another model (T13);
# one governor, not two concatenated ("menumenu", T13); ports with a link and no drive, a detached drive named from the
# kernel's line, PMP sub-links and <unknown>/empty speeds skipped (M13); Unspin records keep the share only (T7)
fx '[.block.sde.model, .block.sde.ata_port, .block.sdd.model]' '["ST20000NM007D-3DJ103",2,"TOSHIBA HDWD120"]'
fx .cpuidle.governor '"menu"'
fx .sata_nodrive '[{"port":11,"link":"6.0 Gbps","detached":true,"model":"ST3000VN006-3CW10G"},{"port":12,"link":"3.0 Gbps","detached":false,"model":""}]'
fx '[.unspin.recent[] | [.disk, .share, has("path")]]' '[["disk4","Media",false],["disk5",null,false]]'
grep -q 'Example Folder' tests/collector-root/var/run/unspind.wakeups && ! grep -q 'Example Folder' <<<"$J" \
  && echo "ok   the Unspin file names a folder and a file (control), the collector output names neither" \
  || { echo "FAIL a user folder or file name from the Unspin records reached the facts"; fails=$((fails + 1)); }
# 2026.12.14a: "Other devices on the UPS" as typed (CRLF cfg) and the UPS's metered outlet groups (a fake upsc on PATH;
# outlet 3 has no meter and is left out)
fx .ups_other '"Modem, router, switch=22|Camera=4.5"'
J=$(PATH="$PWD/tests/collector-root/fakebin:$PATH" FLUX_TEST_ROOT="$PWD/tests/collector-root" bash "$S" --window 1); rc=$?
[ $rc = 0 ] || { echo "FAIL fixture root run with the fake upsc rc=$rc"; fails=$((fails + 1)); }
fx '.ups | [.model, .realpower_w, .realpower_nominal_w]' '["Example 1500",120,900]'
fx .ups.outlets '[{"n":1,"desc":"PowerShare Outlet 1","realpower_w":18,"power_va":null},{"n":2,"desc":"PowerShare Outlet 2","realpower_w":null,"power_va":25},{"n":11,"desc":"Group 11","realpower_w":7,"power_va":null}]'
J=$(FLUX_TEST_ROOT="$PWD/tests/collector-root" bash "$S" --window 1)
# control: without the CR strip the old reader returns nothing for the same file
old=$(sed -n 's/^spindownDelay="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' tests/collector-root/boot/config/disk.cfg)
[ -z "$old" ] && echo "ok   control: the 2026.12.04b reader gets nothing from the CRLF disk.cfg" || { echo "FAIL control: old reader got '$old'"; fails=$((fails + 1)); }
bash "$S" --window 0 >/dev/null 2>&1; [ $? = 2 ] && echo "ok   --window 0 refused" || { echo "FAIL --window 0 accepted"; fails=$((fails + 1)); }
echo "parser: $fails failure(s)"; exit $(( fails > 0 ))
