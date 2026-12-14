<?php
/* Glossary.php - every technical term the page can show, explained where it is shown (pre-posting check 25).
 * Each entry: the words as the page writes them (a PCRE pattern), what kind of word it is and where it comes from, what
 * it is in plain words, an example, why it matters for this check, and a source where one says it.
 * FluxGlossary::mark() turns the first mention of each term in every card (and once in the rest of the page) into a
 * button that opens the explanation (native popover: click, tap, Enter/Space; Esc or a click outside closes it). The
 * same entries make the "What the words mean" list. tests/terms-test.php scans the rendered page: a term without its
 * button fails, and stripping the buttons must make the scan fail (the control). PHP 8.2 compatible. */
declare(strict_types=1);

final class FluxGlossary
{
    private const K = 'https://docs.kernel.org';
    /** id => [label, pattern, kind/origin, what, example, why here, source url or ''] */
    public const TERMS = [
        'pkg-cstate' => ['Package C-state', '(?i:package C-states?|package (?:sleep )?states?|package floor)',
            'Two words: "package" is the whole processor chip in its socket (cores, cache, memory controller, PCIe), "C-state" a processor idle state as the ACPI specification numbers them, C0 = running.',
            'How deeply the whole CPU chip sleeps when nothing runs. PC2 is shallow, PC6 to PC10 deep.',
            'Ex. the same Intel 12th-14th gen box draws 7-14 W more at the wall when it idles at PC2 than at PC8.',
            'The package depth sets most of the idle watts of a modern desktop board, so the check looks for what holds it shallow.',
            self::K . '/admin-guide/pm/intel_idle.html'],
        'pcn' => ['PC2-PC10', '\bPC(?:10|[1-9])\b',
            'Short for "package C-state" plus its number: PC6 = package C6. Intel\'s naming; a higher number sleeps deeper.',
            'One step on the package sleep scale: the deeper the number, the more of the chip is switched off.',
            'Ex. "deepest package state reached: PC3" means the chip never went below C3 during the sample.',
            'The measured deepest state is the result the check explains: the first blocker it names is the one that caps it.',
            self::K . '/admin-guide/pm/intel_idle.html'],
        'cstate' => ['C-state', '\bC-states?\b',
            'ACPI\'s name for a processor idle state (C0, C1, C2 ...); "C" marks the idle-state series, C0 is running.',
            'A sleep depth of one CPU core or of the whole chip. The higher the number, the deeper the sleep and the longer the wake-up.',
            'Ex. C1 halts the core and wakes in about a microsecond; C10 turns off nearly everything.',
            'Cores sleep deep easily; the chip as a whole (package) only when every device lets it. That difference is what this check is about.',
            self::K . '/admin-guide/pm/intel_idle.html'],
        'cn' => ['C0-C10 (core states)', '\bC(?:10|[0-9])E?\b',
            'A C-state number for a core: C0 running, C1 halted, C6 and deeper power-gated. Intel and ACPI naming.',
            'How deep one CPU core sleeps.',
            'Ex. cores at C10 98 % of the time, but the package at PC2: a device, not the cores, holds the chip awake.',
            'Core numbers alone are not the saving; the check reports them to show where the limit is not.',
            self::K . '/admin-guide/pm/intel_idle.html'],
        'rapl' => ['RAPL', '\bRAPL\b',
            'Acronym: Running Average Power Limit, Intel\'s energy counters inside the CPU (AMD has a compatible set).',
            'The CPU\'s own measured energy use, read from a counter. Linux exposes it as powercap.',
            'Ex. "CPU package 4.2 W (RAPL)" is what the processor chip itself used during the sample.',
            'It is the one measured watt reading on most servers. It leaves out disks, fans, the board and the power supply, so the wall reading is always higher.',
            self::K . '/power/powercap/powercap.html'],
        'msr' => ['MSR', '\bMSR\b(?: 0xE2)?',
            'Acronym: Model-Specific Register, a CPU setting register (Intel\'s term); 0xE2 is the number of the one that holds the package C-state limit.',
            'A register inside the CPU that the BIOS writes at boot. Register 0xE2 says how deep the package may sleep.',
            'Ex. a limit of "PC2" there means the package can never go deeper, whatever Linux does.',
            'When the BIOS caps the package, no Linux setting can fix it; the fix is a BIOS option.',
            'https://www.intel.com/content/www/us/en/developer/articles/technical/intel-sdm.html'],
        'aspm' => ['ASPM', '\bASPM\b',
            'Acronym: Active State Power Management, from the PCI Express specification.',
            'Lets a PCIe link sleep between transfers. The device, its slot\'s port and the BIOS must all allow it.',
            'Ex. a network card with ASPM Disabled keeps the package at PC3 on many Intel boards.',
            'One link without ASPM is the most common reason a package stays shallow, so every link is listed.',
            self::K . '/admin-guide/kernel-parameters.html'],
        'l1' => ['L1, L1.1, L1.2, L0s', '\bL1(?:\.[12])?\b(?: substates)?|\bL0s\b',
            'PCI Express link states: L0 = working, L0s = a short nap in one direction, L1 = the link sleeps, L1.1 and L1.2 ("L1 substates") sleep deeper.',
            'How deeply one PCIe link sleeps between transfers.',
            'Ex. an NVMe drive that supports L1.2 but has it switched off keeps its link half awake.',
            'Deep package states need L1 on the links; the check compares what each device can do with what is switched on.',
            self::K . '/admin-guide/kernel-parameters.html'],
        'lnk' => ['LnkCap / LnkCtl', '\bLnk(?:Cap|Ctl)\b',
            'Field names in the output of lspci -vvv: Link Capabilities and Link Control.',
            'LnkCap is what a PCIe device can do; LnkCtl is what is switched on now.',
            'Ex. LnkCap "ASPM L1" with LnkCtl "ASPM Disabled" = the hardware can sleep, but a driver or the BIOS turned it off.',
            'The pair tells a fixable case (switched off) from a hardware limit ("not supported").',
            ''],
        'pcie' => ['PCIe', '\bPCIe\b|\bPCI Express\b',
            'Acronym: Peripheral Component Interconnect Express, the bus for cards, M.2 drives and on-board controllers.',
            'The connection between the CPU or chipset and devices such as network cards, NVMe drives and SATA controllers.',
            'Ex. an M.2 NVMe drive and a 10 GbE card are both PCIe devices.',
            'Each PCIe link has its own power state, and one awake link can hold the whole chip awake.',
            ''],
        'lanes' => ['CPU lanes / chipset lanes', '(?i:(?:CPU|chipset) (?:PCIe )?lanes)',
            'Board-layout terms: a "lane" is one PCIe connection pair; CPU lanes come straight from the processor, chipset lanes through the chipset.',
            'Where a slot or M.2 socket is wired: directly to the processor, or through the chipset.',
            'Ex. on many Z690/Z790 boards the top M.2 socket and the x16 graphics slot use CPU lanes; the other M.2 sockets and x1/x4 slots go through the chipset.',
            'On Intel desktop chips a device on CPU lanes that lacks working L1 often keeps the package at PC2; moving it to a chipset slot can let it sleep deeper.',
            'https://mattgadient.com/7-watts-idle-on-intel-12th-13th-gen-the-foundation-for-building-a-low-power-server-nas/'],
        'm2' => ['M.2 socket', '\bM\.2\b',
            'Name of a small card connector standard (formerly NGFF); most M.2 sockets on a board carry an NVMe drive over PCIe.',
            'The flat socket on the motherboard that holds a stick-shaped SSD.',
            'Ex. "in the motherboard\'s M.2 socket M2_1": the drive is in the socket the board labels M2_1, not in a card slot.',
            'An M.2 socket is wired either to the CPU or to the chipset, which decides how its link affects idle power.',
            ''],
        'smbios' => ['Slot record (SMBIOS)', '\bSMBIOS\b|not named by the firmware',
            'Acronym: System Management BIOS, the DMTF standard for the hardware table the firmware hands to the OS; type 9 lists the system slots.',
            'The board\'s own list of its slots and sockets, with their labels (ex. PCIEX16, M2_1) and the address of what is in them.',
            'Ex. "not named by the firmware" = the board\'s table has no entry for this address, so only the port it hangs on is known.',
            'It is how the check can say "M.2 socket M2_1" instead of only a bus address.',
            'https://www.dmtf.org/standards/smbios'],
        'rootport' => ['Root port', '(?i:root ports?)',
            'PCI Express term: the port on the CPU or chipset where a link starts.',
            'The upstream end of a PCIe link; a device hangs on one.',
            'Ex. "behind root port 00:06.0" = the device\'s link starts at the CPU port with that address.',
            'ASPM has to be allowed on both ends, so the check reads the root port too.',
            ''],
        'irq' => ['Interrupts (IRQ)', '\bIRQs?\b|(?i:interrupts?(?: per second| a second|/s)?)',
            'IRQ is short for Interrupt ReQuest: a device\'s signal that makes a CPU core wake up and handle it.',
            'How often devices wake the CPU.',
            'Ex. 3,000 interrupts per second from a network card keep cores from staying in deep sleep.',
            'Many wake-ups per second keep the package shallow even when every link allows sleep.',
            ''],
        'satalpm' => ['SATA link power management', '(?i:SATA link power management)|\bA?LPM\b|med_power_with_dipm|\bDIPM\b',
            'LPM = Link Power Management; ALPM = Aggressive LPM (the AHCI name); DIPM = Device-Initiated Power Management; med_power_with_dipm is the Linux policy name.',
            'Lets the cable link to a SATA disk sleep between commands. It does not spin the disk down.',
            'Ex. policy "max_performance" keeps every SATA link awake; "med_power_with_dipm" lets them sleep.',
            'Awake SATA links can keep the package at PC3 or so on some boards.',
            self::K . '/scsi/link_power_management_policy.html'],
        'hotplug' => ['Hot-plug', '(?i:hot-?plug)',
            'Everyday word: plugging a drive in while the machine runs.',
            'A SATA port marked hot-pluggable keeps its link awake to notice a new drive.',
            'Ex. a port flagged hot-plug with a drive on it does not enter link power saving.',
            'The BIOS option that marks ports hot-plug can quietly block SATA link sleep.',
            ''],
        'hba' => ['HBA', '\bHBAs?\b',
            'Acronym: Host Bus Adapter, a card that connects many disks (often SAS cards from LSI/Broadcom).',
            'A controller card for many disks.',
            'Ex. an LSI 9207-8i in IT mode is a common HBA in Unraid servers.',
            'Many HBAs have no ASPM and draw 8-13 W themselves, so they set both the package floor and a fixed draw.',
            ''],
        'sas' => ['SAS', '\bSAS\b',
            'Acronym: Serial Attached SCSI, the server disk interface; SAS controllers also run SATA disks.',
            'A disk interface used by server controllers and drives.',
            'Ex. a SAS HBA with eight SATA disks on breakout cables.',
            'SAS controllers rarely support link power saving, which is why they show up as package blockers.',
            ''],
        'nvme' => ['NVMe', '\bNVMe\b',
            'Acronym: Non-Volatile Memory Express, the protocol of SSDs that sit directly on PCIe.',
            'A fast SSD on PCIe, usually in an M.2 socket.',
            'Ex. a Samsung 980 in the board\'s M.2 socket.',
            'An NVMe drive has its own power states (APST) and a PCIe link (ASPM); both matter at idle.',
            ''],
        'apst' => ['APST', '\bAPST\b',
            'Acronym: Autonomous Power State Transition, from the NVMe specification.',
            'The drive drops to its own low-power states by itself after a short idle time.',
            'Ex. with APST off, an NVMe drive can stay at 3-4 W instead of under 0.1 W.',
            'Some drives or kernels turn it off, which costs watts and can keep the link awake.',
            ''],
        'spindelay' => ['Spin down delay', '(?i:\b(?:default )?spin[- ]down delay\b)',
            'Unraid setting: a default for all disks, and an own value per array or pool disk ("Use default" follows the default).',
            'How long a hard disk must go without any access before Unraid stops it; Never = it is never stopped. The default is under Settings > Disk Settings, a disk\'s own on its page under Main.',
            'Ex. 30 minutes: a disk last read at 02:00 stops at 02:30 and starts again at the next access.',
            'With Never the disks cannot wake, so the page says what a delay would do instead of counting wakes.',
            ''],
        'dt-woke' => ['Woke it (Disk Talkers)', '\bWoke it\b',
            'Disk Talkers\' word for the source that opened files on a disk first after it spun up; it keeps the 3 newest spin-ups per disk.',
            'Who started the disk\'s recent spin-ups. "2 of 3" = in 2 of the 3 newest spin-ups it keeps.',
            'Ex. "Woke it: plex 2 of 3": plex opened a file on that disk first in 2 of its last 3 spin-ups.',
            'The waker is what to move or reschedule when a disk wakes too often for spin-down to pay.',
            'https://forums.unraid.net/topic/198305-plugin-disk-talkers/'],
        'dt-awake' => ['Awake time / busy with (Disk Talkers)', '(?i:\bawake time\b|\bbusy with\b)',
            'Disk Talkers\' share of the time a disk was spun up, per source that read or wrote it, over its history window.',
            'Which containers, VMs or host services used the disk while it was spinning, as a percentage of that time.',
            'Ex. "qbittorrent 63 %": qbittorrent accessed the disk for 63 % of the time it was spun up.',
            'It names what keeps a disk busy, so you know what to move to a pool before spin-down can pay; it stays useful when spin-down is off.',
            'https://forums.unraid.net/topic/198305-plugin-disk-talkers/'],
        'dt-noaccess' => ['No file access (Disk Talkers)', '(?i:\bno file access\b)',
            'Disk Talkers\' "Idle (spun up)": the disk was spinning but no source opened a file on it.',
            'Time a disk spent spinning with nothing reading or writing it.',
            'Ex. "no file access 87 %": for 87 % of its awake time nothing used the disk.',
            'That time is pure spin-down saving: nothing would have woken the disk.',
            ''],
        'spin' => ['Spin-down / spin-up', '(?i:spin-?downs?|spun down|spin-?ups?|spins? up)',
            'Everyday words: stopping and starting a hard disk\'s motor.',
            'Spin-down stops a hard disk\'s platters after a quiet time; spin-up starts them again on the next access.',
            'Ex. a 3.5-inch disk drops from 3-7 W spinning to 0.3-1.2 W stopped.',
            'It is the biggest disk saving, but each spin-up costs wear, so the check weighs both per disk.',
            'https://forums.unraid.net/topic/79994-solved-drive-not-spinning-down/'],
        'startstop' => ['Start/stop rating', '(?i:start/stop (?:rating|cycles?|count))',
            'Datasheet term: the number of motor start/stop cycles a drive is specified for.',
            'How many spin-ups a drive is designed for, typically 50,000.',
            'Ex. waking a disk every 53 minutes uses 50,000 cycles in 5 years.',
            'It is what makes frequent spin-down a bad trade; the check counts it per disk.',
            ''],
        'va' => ['VA vs W', '\bVA\b',
            'Unit: volt-ampere, "apparent power"; W (watt) is real power.',
            'What a UPS rates and sometimes reports. Real watts = VA x power factor.',
            'Ex. 100 VA at power factor 0.95 = 95 W.',
            'Some UPS units report VA labelled as W, so the check says which it read.',
            ''],
        'pf' => ['Power factor (PF)', '(?i:power factor)|\bPF\b',
            'Electrical term: the ratio of real power (W) to apparent power (VA), 0 to 1.',
            'How much of what a device draws from the socket it actually uses.',
            'Ex. a modern PSU at 0.90-0.99.',
            'It converts a UPS VA reading into watts.',
            ''],
        'parity' => ['Parity disk', '(?i:\bparity(?: ?2)?\b(?! (?:checks?|rebuilds?|sync)))',
            'Unraid\'s name for the disk (or two disks, "parity" and "parity 2") that hold the array\'s redundancy data, taken from Unraid\'s own disk list.',
            'It holds no files, only what is needed to rebuild a failed data disk. A file is read from the data disk that holds it; every write to any data disk also writes parity.',
            'Ex. writing one file to disk3 spins up disk3 and parity; with reconstruct write ("turbo write") every array disk spins up; a parity check reads all of them.',
            'Parity wakes with whichever data disk is written, so it usually has the most spin-ups and never sleeps if something writes to the array regularly.',
            'https://docs.unraid.net/unraid-os/using-unraid-to/manage-storage/array/overview/'],
        'psu' => ['PSU and its efficiency', '\bPSUs?\b|(?i:power supply loss|PSU efficiency)',
            'Acronym: Power Supply Unit. Efficiency = DC watts out divided by AC watts in.',
            'The box that turns mains power into the computer\'s voltages, and the share it loses as heat.',
            'Ex. 88 % efficient at your load: 100 W from the wall gives 88 W to the parts, 12 W is lost.',
            'At low load many units lose 13-20 % or more, which is part of the idle watts.',
            ''],
        'plus80' => ['80 PLUS', '80 PLUS',
            'Name of a power-supply efficiency certification programme (Bronze, Silver, Gold, Platinum, Titanium).',
            'A badge on the box that says how efficient the unit was in a lab test, mostly at 20, 50 and 100 % of its rating.',
            'Ex. a Gold unit is at least 87 % efficient at 50 % load on 115 V; at the 20-80 W an idle server draws, units of the same badge differ by several points.',
            'The optional PSU model uses measured points at those low loads instead of an estimate.',
            ''],
        'ups' => ['UPS', '\bUPS\b',
            'Acronym: Uninterruptible Power Supply.',
            'A battery unit between the socket and the server; many report the load in watts or VA.',
            'Ex. an APC Back-UPS reporting 62 W load.',
            'It is often the only wall reading; its own draw and anything else on it are counted separately.',
            ''],
        'lineint' => ['Line-interactive / double-conversion', '(?i:line-interactive|double-conversion|online UPS)',
            'UPS design types: line-interactive passes mains through and switches to battery on a fault; double-conversion (online) converts all power twice.',
            'How a UPS handles power, which sets its own draw.',
            'Ex. a line-interactive unit uses a few watts itself; a double-conversion unit often 20 W or more.',
            'The UPS\'s own use is not in its load reading, so it is noted outside the box.',
            ''],
        'acpi' => ['ACPI', '\bACPI\b',
            'Acronym: Advanced Configuration and Power Interface, the standard through which firmware tells the OS about power features.',
            'The firmware tables and methods that describe sleep states and power control.',
            'Ex. the BIOS says in ACPI whether the OS may control ASPM.',
            'Several package blockers come from what the firmware says there.',
            'https://uefi.org/specs/ACPI/6.5/05_ACPI_Software_Programming_Model.html'],
        'fadt' => ['FADT', '\bFADT\b',
            'Acronym: Fixed ACPI Description Table, one of the ACPI tables.',
            'A firmware table with fixed power settings, among them a flag "ASPM not supported".',
            'Ex. the kernel line "FADT indicates ASPM is unsupported" = the BIOS forbids ASPM for the whole system.',
            'Then no Linux setting enables ASPM; only the BIOS (or a newer one) can.',
            'https://uefi.org/specs/ACPI/6.5/05_ACPI_Software_Programming_Model.html'],
        'osc' => ['_OSC', '\b_OSC\b',
            'ACPI method name (Operating System Capabilities); the underscore marks names the ACPI standard reserves.',
            'The handshake in which the firmware hands PCIe features such as ASPM control to the OS, or keeps them.',
            'Ex. "_OSC: OS not granted control" = the firmware keeps ASPM to itself.',
            'It is one of the signs that the BIOS, not Linux, decides ASPM.',
            ''],
        'bios' => ['BIOS / UEFI', '\bBIOS\b|\bUEFI\b',
            'BIOS = Basic Input/Output System; UEFI = Unified Extensible Firmware Interface, its modern successor. Both mean the board\'s setup firmware here.',
            'The board\'s firmware and its setup screen.',
            'Ex. "Package C-state limit" and "Native ASPM" are BIOS options on many boards.',
            'Many fixes are BIOS options; the check names which.',
            ''],
        'smart' => ['SMART', '\bSMART\b',
            'Acronym: Self-Monitoring, Analysis and Reporting Technology, a disk\'s health data.',
            'Health counters a disk keeps; reading them is a command to the disk.',
            'Ex. Unraid polls SMART on spinning disks.',
            'The check sends no SMART command, because a command can wake a sleeping disk.',
            ''],
        'bmc' => ['BMC / IPMI', '\bBMC\b|\bIPMI\b',
            'BMC = Baseboard Management Controller; IPMI = Intelligent Platform Management Interface, its common protocol.',
            'A small computer on server boards for remote control; it runs even when the server idles.',
            'Ex. an ASPEED BMC draws 3-6 W on its own.',
            'Its draw cannot be removed by any OS setting; it is noted as fixed draw.',
            ''],
        'eee' => ['EEE', '\bEEE\b',
            'Acronym: Energy Efficient Ethernet (IEEE 802.3az).',
            'Lets an Ethernet link idle between packets.',
            'Ex. EEE off on a 2.5 GbE port keeps the PHY at full power.',
            'It saves a little on its own and helps the package sleep on some boards.',
            ''],
        'powertop' => ['powertop', '(?i:\bpowertop\b)',
            'Name of a Linux tool from Intel for power diagnosis and tuning.',
            'A program that shows C-states and can switch power saving on for many devices at once.',
            'Ex. "powertop --auto-tune" in the go file, a common Unraid tweak.',
            'Some of its settings can force ASPM or USB autosuspend; the check names what was changed by such tools.',
            'https://forums.unraid.net/topic/98070-reduce-power-consumption-with-powertop/'],
        'governor' => ['CPU frequency governor', '(?i:\bgovernors?\b)',
            'Linux term: the policy that picks CPU clock speeds (performance, powersave, schedutil ...).',
            'Decides how fast the CPU runs when busy.',
            'Ex. "performance" keeps clocks high; it rarely changes idle watts on modern chips.',
            'The check notes it so it is not mistaken for the idle problem.',
            self::K . '/admin-guide/pm/cpufreq.html'],
        'turbo' => ['Turbo', '(?i:\bturbo\b)',
            'Marketing name (Intel Turbo Boost, AMD Core Performance Boost) for clocks above the base speed.',
            'Short bursts of higher clock speed.',
            'Ex. turning turbo off lowers peak watts, hardly idle watts.',
            'It is about load, not idle; the check says so when it shows up.',
            ''],
        'mwait' => ['MWAIT', '\bMWAIT\b',
            'Name of an x86 instruction ("monitor wait") the kernel uses to enter C-states.',
            'How Linux asks the CPU to sleep.',
            'Ex. intel_idle uses MWAIT hints for C6, C8, C10.',
            'If it is unavailable (some VMs, some BIOS settings), deep states are not used.',
            self::K . '/admin-guide/pm/intel_idle.html'],
        'vfio' => ['VFIO', '\bVFIO\b',
            'Acronym: Virtual Function I/O, the Linux way to pass a device to a virtual machine.',
            'A device handed to a VM; Unraid itself no longer manages it.',
            'Ex. a GPU bound to vfio-pci for a gaming VM.',
            'A passed-through device with no VM running often sits awake at full power.',
            ''],
        'nic' => ['NIC', '\bNICs?\b',
            'Acronym: Network Interface Card (also an on-board network chip).',
            'The network adapter.',
            'Ex. a Realtek RTL8125 2.5 GbE NIC.',
            'Network chips are common ASPM blockers, depending on the driver.',
            ''],
        'runtimepm' => ['Runtime PM / autosuspend', '(?i:runtime PM|runtime power management|autosuspend)',
            'Linux terms: runtime power management lets an idle device sleep while the system runs; autosuspend is the USB form of it.',
            'Per-device sleep while the system keeps running.',
            'Ex. a USB device with autosuspend on sleeps after 2 s of no use.',
            'Devices left at "on" stay awake and can hold the package.',
            self::K . '/power/runtime_pm.html'],
        'epc' => ['EPC', '\bEPC\b',
            'Acronym: Extended Power Conditions, a disk feature (ATA/SCSI standards) with idle levels before standby.',
            'Built-in idle steps of a disk, such as parking the heads, before it spins down.',
            'Ex. a drive that unloads its heads after a few minutes idle.',
            'It changes how much a spinning idle disk draws.',
            ''],
        'kwh' => ['kWh', '\bkWh\b',
            'Unit: kilowatt-hour, 1,000 W for one hour.',
            'The unit of energy on the electricity bill.',
            'Ex. 10 W all year = 87.6 kWh.',
            'The check turns watts into a yearly cost with it.',
            ''],
        'idema' => ['IDEMA example', '\bIDEMA\b(?: example| R2-98)?',
            'Standard: IDEMA R2-98 (1998), a disk-industry reliability document.',
            'Its example chart says 300 starts a month add 0.15 % failures per 1000 power-on hours; it is an example, not field data.',
            'Ex. taken as linear, 5 wakes a day add about 0.7 % a year to the failure rate.',
            'It is one of the three readings of wear the page prices; no study measures the real effect of spin-ups at home rates.',
            'https://idema.org/wp-content/downloads/1024.pdf'],
        'loadunload' => ['load/unload rating', '\bload/unload(?: rating)?',
            'Datasheet figure: how many times the heads may be parked on their ramp, often 600,000 for NAS drives.',
            'Every spin-down parks the heads once; the rating is a qualification budget, not a wear meter.',
            'Ex. a 24 TB drive at 1,092 EUR / 600,000 = about 0.2 cents per spin-down when charged per wake.',
            'One of the three readings of wear: the drive price divided by this rating, charged per wake.',
            ''],
        'breakeven' => ['break-even', '\bbreak-even\b',
            'Arithmetic: the wake rate at which spin-down stops paying.',
            'Below it the energy saved outweighs the wear under that reading; above it spinning all day costs less.',
            'Ex. a break-even of 14 wakes a day: a disk woken 4 times a day pays to spin down.',
            'The page compares each disk\'s measured wake rate with it.',
            ''],
        'disktalkers' => ['Disk Talkers', '\bDisk Talkers\b',
            'Name: a separate Unraid plugin by another author (Community Applications name "Disk Talkers"); Flux Capacitor only reads its data file.',
            'It watches file access on the array and pools and names who uses each disk: a container, a VM, a host service, a script or a file.',
            'Ex. "the spin-ups it kept started with plex (container) 2 of 3": in 2 of the 3 newest spin-ups it keeps, plex opened files on that disk first.',
            'Flux Capacitor measures how often a disk wakes but not who wakes it; with that name you can move or reschedule the waker before you change the spin-down delay.',
            'https://forums.unraid.net/topic/198305-plugin-disk-talkers/'],
        'acdc' => ['AC / DC', '\b(?:AC|DC)\b',
            'Acronyms: alternating current (mains) and direct current (inside the computer).',
            'AC is what the wall gives; DC is what the power supply hands to the parts.',
            'Ex. 100 W AC in, 88 W DC out at 88 % efficiency.',
            'Power supply losses are the difference between the two.',
            ''],
        'epp' => ['EPP', '\bEPP\b',
            'Acronym: Energy Performance Preference, a hint the OS gives Intel and AMD CPUs (Linux shows it per CPU).',
            'Tells the CPU whether to favour speed or saving energy when it picks its own clocks.',
            'Ex. "balance_power" lets cores clock lower than "performance".',
            'It changes load watts more than idle watts; the check reads it so it is not mistaken for the idle cause.',
            self::K . '/admin-guide/pm/intel_pstate.html'],
        'pch' => ['PEG, PCH, DMI', '\b(?:PEG|PCH|DMI)\b',
            'Intel board terms: PEG = PCI Express Graphics (the CPU\'s x16 slot port), PCH = Platform Controller Hub (the chipset), DMI = Direct Media Interface (the link between CPU and chipset).',
            'Names of the PCIe parts of an Intel board that have their own ASPM switch in the BIOS.',
            'Ex. a BIOS page with "PEG ASPM", "PCH PCIe ASPM" and "DMI ASPM".',
            'Each must allow ASPM; one left off can hold the package shallow.',
            'https://mattgadient.com/7-watts-idle-on-intel-12th-13th-gen-the-foundation-for-building-a-low-power-server-nas/'],
        'aer' => ['AER', '\bAER\b',
            'Acronym: Advanced Error Reporting, the PCI Express error log.',
            'Messages a PCIe link logs when it sees transfer errors.',
            'Ex. "AER: Corrected error received" lines in the system log after ASPM was forced on.',
            'Many of them after an ASPM change mean the link does not cope with it; undo the change.',
            ''],
        'lacp' => ['LACP', '\bLACP\b',
            'Acronym: Link Aggregation Control Protocol (IEEE 802.1AX), bonding several network ports into one.',
            'Two or more network cables working as one link.',
            'Ex. a two-port bond to a managed switch.',
            'Some power saving settings on network chips can break such links, so the check warns.',
            ''],
        'wol' => ['WoL', '\bWoL\b|(?i:Wake-on-LAN)',
            'Short for Wake-on-LAN: a network card that listens for a "wake up" packet.',
            'Keeps part of the network chip powered to wake the machine from sleep.',
            'Ex. users report saving a couple of watts with WoL off, without measuring it.',
            'A small saving at most; the check says how sure the report is.',
            ''],
        'soc' => ['SoC', '\bSoC\b',
            'Acronym: System on a Chip, a processor with most board functions built in.',
            'A chip that holds CPU, graphics and controllers together.',
            'Ex. an Intel N100 is an SoC.',
            'On such chips a busy USB or network device keeps the whole chip awake.',
            ''],
        'dvb' => ['DVB', '\bDVB\b',
            'Acronym: Digital Video Broadcasting, the TV standard; a DVB card is a TV tuner.',
            'A TV tuner card or stick.',
            'Ex. a TBS DVB card draws about 10 W while recording.',
            'Tuners often have no ASPM and draw watts of their own.',
            ''],
        'sth' => ['STH', '\bSTH\b',
            'Short for ServeTheHome, a server hardware site and forum.',
            'A source name in the examples.',
            'Ex. "STH: WoL off saved me another couple Watts" is a forum report there.',
            'It tells where an example comes from.',
            'https://forums.servethehome.com/index.php?threads/is-aspm-working.45359/'],
        'op' => ['OP', '\bOP\b',
            'Forum shorthand: original poster, the person who started a thread.',
            'The person who asked in a forum thread.',
            'Ex. "a replier told an OP ..." = an answer to the one who asked.',
            'It tells whose server an example is about.',
            ''],
        'iommu' => ['IOMMU group', '\bIOMMU(?: group)?\b',
            'Acronym: Input-Output Memory Management Unit; a group is the set of devices it can only hand out together.',
            'A number Tools > System Devices shows next to each device; devices in one group go to a VM together.',
            'Ex. "IOMMU group 14" next to the network card.',
            'Shown so you can find the same device on the System Devices page.',
            ''],
        'jbod' => ['JBOD', '\bJBOD\b',
            'Acronym: Just a Bunch Of Disks, an enclosure that shows each drive on its own (no RAID).',
            'A box of drive bays connected to the server by cable, through a host card.',
            'Ex. a 16-bay enclosure on a card with four SATA controllers behind one PCIe switch.',
            'Its ports are meant for drives that come and go, so hot-plug flags there are expected.',
            ''],
        'gpp' => ['GPP bridge', '\bGPP(?: [Bb]ridge)?\b',
            'AMD\'s name (General Purpose Port) for a PCIe port of the chip.',
            'An AMD PCIe port; the name does not say whether the CPU or the chipset provides it.',
            'Ex. "Starship/Matisse GPP Bridge".',
            'That is why the slot map says "not stated" on AMD boards instead of guessing.',
            ''],
        'pci' => ['PCI address', '\bPCI(?: address)?\b(?! Express)',
            'Acronym: Peripheral Component Interconnect; the address is bus:device.function, ex. 07:00.0.',
            'The number that names one device on the PCIe bus, as lspci and Tools > System Devices show it.',
            'Ex. 07:00.0 is device 0, function 0 on bus 7.',
            'Every device line gives it, so you can find the same device elsewhere.',
            ''],
        'limiting' => ['Limiting blocker', '(?i:limiting blockers?)',
            'Flux Capacitor\'s own term.',
            'The thing that holds the package at its shallowest state.',
            'Ex. a network card without ASPM holds PC3; fix it first.',
            'Fixes below it save 0 W until it is gone, so it is listed first.',
            ''],
        'hidden' => ['Hidden blocker', '(?i:hidden blockers?)',
            'Flux Capacitor\'s own term.',
            'A blocker that would hold the package too, but a shallower one above it holds it already.',
            'Ex. an HBA that would cap PC6 while the NIC above caps PC3.',
            'Necessary to fix, not enough on its own; it saves watts only after the limiting one is fixed.',
            ''],
        'remainder' => ['Unattributed remainder', '(?i:unattributed remainder)',
            'Flux Capacitor\'s own term.',
            'Wall or UPS watts minus what the readings explain.',
            'Ex. 60 W at the UPS, 38-45 W explained: 15-22 W unattributed.',
            'Motherboard, RAM, fans and anything else on the UPS are in it; a large remainder points outside the readings.',
            ''],
        'marks' => ['[SRC] / [INF]', '\[(?:SRC|INF)\]',
            'Flux Capacitor\'s marks on sources.',
            '[SRC] = the source says it; [INF] = an inference from the source, not stated there.',
            'Ex. "[INF] mattgadient.com" = our reading of that article.',
            'So you can tell a quote from our reasoning.',
            ''],
        'risk-recoverable' => ['Undo: switch back or reboot', 'Undo: switch back or reboot',
            'Our label for the risk level "recoverable".',
            'If the change misbehaves, the worst case is a device that stops responding, or a boot that hangs, until you undo the setting or reboot; nothing on the disks is lost. You notice it as a missing network link, a device gone from a list, or errors in the system log.',
            'Ex. a network card that drops its link after ASPM is enabled: switch the setting off again (BIOS, or remove the boot parameter) and reboot, and it comes back.',
            'Worth trying, one change at a time, so you know which one to undo.',
            ''],
        'risk-data_path' => ['Care: touches the path to your disks', 'Care: touches the path to your disks',
            'Our label for the risk level "data path".',
            'The change concerns the controller or link your disks are on. If it misbehaves, disks can drop out or show read/write errors, and Unraid can disable a disk, which then needs a rebuild; data can be at risk while that is going on. You notice it as errors on the Main page, a disabled disk, or link resets in the system log.',
            'Ex. forcing ASPM on an ASM1166 SATA card: if its links reset under load, switch it off again and check the array; a swapped card goes back the same way.',
            'Before you start: a parity check with 0 errors and a backup of what you cannot lose; then change one thing and watch the log.',
            ''],
    ];

    /** every Unraid page the results name: the words as written => the page (relative, same tab, like Unraid's own links).
     * tests/links-test.php fails when a rule names a "Settings >", "Tools >" or "Main >" path that is not here; the
     * VM test loads each address and checks its title. Longer paths first. */
    public const PATHS = [
        'Main > Flash > Syslinux configuration' => '/Main/Boot?name=flash',
        'Main > Flash' => '/Main/Boot?name=flash',
        'Main > Disk N' => '/Main',
        'Main > pool settings' => '/Main',
        'Settings > Disk Settings' => '/Settings/DiskSettings',
        'Settings > Docker' => '/Settings/DockerSettings',
        'Settings > Network Settings' => '/Settings/NetworkSettings',
        'Settings > Power Mode' => '/Settings/PowerMode',
        'Settings > UPS Settings' => '/Settings/UPSsettings',
        'Settings > VM Manager' => '/Settings/VMSettings',
        'VM Manager' => '/Settings/VMSettings',
        'Tools > System Devices' => '/Tools/SysDevs',
        'Tools > System Drivers' => '/Tools/SysDrivers',
        'Tools > Hardware Profile' => '/Tools/HardwareProfile',
    ];

    /** the address of a named Unraid page on this server. The flash drive's page is /Main/Boot?name=flash since
     * Unraid 7.3 (webgui 7.3.1 nchan/device_list: $bootDeviceUrl = "/Main/Boot?name=..."; Flash.page gone) and was
     * /Main/Flash?name=flash before (webgui 7.2.3 nchan/device_list:86, "/Main/$source?name=$name") */
    public static function url(string $path): string
    {
        static $old = null;
        $u = self::PATHS[$path];
        if ($u !== '/Main/Boot?name=flash') {
            return $u;
        }
        if ($old === null) {
            $v = is_readable('/etc/unraid-version') ? (string)(parse_ini_file('/etc/unraid-version')['version'] ?? '') : '';
            $old = $v !== '' && version_compare($v, '7.3.0-beta', '<');
        }
        return $old ? '/Main/Flash?name=flash' : $u;
    }

    /** the visible label of a risk level (risk "none" shows nothing) */
    public static function riskLabel(string $risk): ?string
    {
        return isset(self::TERMS["risk-$risk"]) ? self::TERMS["risk-$risk"][0] : ($risk === 'none' ? null : 'Risk: ' . str_replace('_', ' ', $risk));
    }

    private static function h($s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** the popover body of one term */
    /** escaped text with every named Unraid page as a same-tab relative link */
    private static function hl($s): string
    {
        $paths = array_keys(self::PATHS);
        usort($paths, fn($a, $b) => strlen($b) <=> strlen($a));   // longest first: "Main > Flash > Syslinux configuration" before "Main > Flash"
        $re = '~' . implode('|', array_map(fn($p) => preg_quote($p, '~'), $paths)) . '~u';
        $parts = preg_split($re, (string)$s, -1, PREG_SPLIT_OFFSET_CAPTURE);
        preg_match_all($re, (string)$s, $m);
        $out = '';
        foreach ($parts as $i => [$text]) {
            $out .= self::h($text);
            if (isset($m[0][$i])) {
                $out .= '<a href="' . self::h(self::url($m[0][$i])) . '" class="fc-ui">' . self::h($m[0][$i]) . '</a>';
            }
        }
        return $out;
    }

    public static function tipHtml(string $id): string
    {
        [$label, , $kind, $what, $ex, $why, $src] = self::TERMS[$id];
        return '<div popover id="fc-tip-' . $id . '" class="fc-tip" role="dialog" aria-label="' . self::h($label) . '">'
            . '<p class="fc-tip-h">' . self::h($label) . '</p><p class="fc-tip-kind">' . self::h($kind) . '</p>'
            . '<p>' . self::hl($what) . '</p><p>' . self::hl($ex) . '</p><p><b>Why it matters here:</b> ' . self::hl($why) . '</p>'
            . ($src !== '' ? '<p class="fc-tip-src">Source: <a href="' . self::h($src) . '" target="_blank" rel="noopener noreferrer">' . self::h(parse_url($src, PHP_URL_HOST)) . '</a></p>' : '')
            . '<p><a href="#fc-g-' . $id . '">In the glossary</a></p></div>';
    }

    /** the glossary list ("What the words mean") */
    public static function listHtml(): string
    {
        $o = ['<details class="fc-gloss" id="fc-gloss"><summary>What the words mean</summary><dl>'];
        foreach (self::TERMS as $id => [$label, , $kind, $what, $ex, $why, $src]) {
            $o[] = '<dt id="fc-g-' . $id . '">' . self::h($label) . '</dt><dd><span class="fc-tip-kind">' . self::h($kind) . '</span> '
                . self::hl($what) . ' ' . self::hl($ex) . ' <i>Why it matters here:</i> ' . self::hl($why)
                . ($src !== '' ? ' Source: <a href="' . self::h($src) . '" target="_blank" rel="noopener noreferrer">' . self::h(parse_url($src, PHP_URL_HOST)) . '</a>.' : '') . '</dd>';
        }
        $o[] = '</dl></details>';
        return implode("\n", $o);
    }

    /** elements whose text is left alone: controls, links, the glossary itself, the popovers, raw ids */
    private const SKIP = ['a', 'button', 'summary', 'label', 'select', 'option', 'textarea', 'script', 'style', 'code', 'pre', 'progress', 'datalist'];
    private const SKIP_CLASS = ['fc-gloss', 'fc-tip', 'fc-cat', 'fc-term', 'fc-noterms'];
    private const SCOPE_CLASS = ['fc-card', 'fc-econ', 'fc-head', 'fc-scope'];

    private static function classes(\DOMElement $e): array
    {
        return preg_split('/\s+/', trim($e->getAttribute('class'))) ?: [];
    }

    /** the scope a text node belongs to: its card, or the whole page */
    private static function scope(\DOMNode $n, \DOMElement $root): \DOMElement
    {
        for ($p = $n->parentNode; $p instanceof \DOMElement && $p !== $root; $p = $p->parentNode) {
            if (array_intersect(self::classes($p), self::SCOPE_CLASS)) {
                return $p;
            }
        }
        return $root;
    }

    private static function skipped(\DOMNode $n, \DOMElement $root): bool
    {
        for ($p = $n->parentNode; $p instanceof \DOMElement && $p !== $root; $p = $p->parentNode) {
            if (in_array(strtolower($p->nodeName), self::SKIP, true) || array_intersect(self::classes($p), self::SKIP_CLASS) || $p->hasAttribute('popover')) {
                return true;
            }
        }
        return false;
    }

    /** one combined pattern; the earliest match wins, the longer alternative first at the same place */
    private static function pattern(): string
    {
        $alt = [];
        foreach (self::TERMS as $id => $t) {
            $alt[] = '(?<' . str_replace('-', '_', $id) . '>' . $t[1] . ')';
        }
        $re = '~' . implode('|', $alt) . '~u';
        if (@preg_match($re, '') === false) {
            throw new \RuntimeException('glossary pattern does not compile: ' . preg_last_error_msg());
        }
        return $re;
    }

    /** Unraid page names become links (relative URLs, same tab); in the disk sections the names of the server's disks
     * link to their page on Main (/Main/Device?name=disk3, the address Unraid's own Main page uses). */
    private static function link(\DOMDocument $doc, \DOMElement $root, array $texts, array $diskNames): void
    {
        $alt = array_map(fn($p) => preg_quote($p, '~'), array_keys(self::PATHS));
        $re = '~' . implode('|', $alt) . '~u';
        $names = array_values(array_filter(array_unique($diskNames), fn($n) => preg_match('/^[a-z][a-z0-9_]{0,30}$/', $n)));
        usort($names, fn($a, $b) => strlen($b) <=> strlen($a));
        $dre = $names ? '~\b(?:' . implode('|', array_map(fn($n) => preg_quote($n, '~'), $names)) . ')\b(?!\s+(?:check|sync|write|disks?|drive))~u' : null;
        foreach ($texts as $node) {
            $inDisk = false;
            for ($p = $node->parentNode; $p instanceof \DOMElement && $p !== $root; $p = $p->parentNode) {
                if (array_intersect(self::classes($p), ['fc-disk', 'fc-econ'])) { $inDisk = true; break; }
            }
            while ($node !== null) {
                $best = null;
                if (preg_match($re, $node->nodeValue, $m, PREG_OFFSET_CAPTURE)) {
                    $best = [$m[0][0], $m[0][1], self::url($m[0][0])];
                }
                if ($inDisk && $dre !== null && preg_match($dre, $node->nodeValue, $m, PREG_OFFSET_CAPTURE) && ($best === null || $m[0][1] < $best[1])) {
                    $best = [$m[0][0], $m[0][1], '/Main/Device?name=' . rawurlencode($m[0][0])];
                }
                if ($best === null) break;
                [$word, $at, $url] = $best;
                $rest = $node->splitText(mb_strlen(substr($node->nodeValue, 0, $at), 'UTF-8'));
                $after = $rest->splitText(mb_strlen($word, 'UTF-8'));
                $a = $doc->createElement('a');
                $a->setAttribute('href', $url);
                $a->setAttribute('class', 'fc-ui');
                $a->appendChild($doc->createTextNode($word));
                $rest->parentNode->replaceChild($a, $rest);
                $node = $after;
            }
        }
    }

    /** HTML in, HTML out: the first mention of each term per scope becomes a button; the popovers are appended once */
    public static function mark(string $html, array $diskNames = []): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return $html . self::listHtml();
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="fc-terms-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('fc-terms-root') ?? $doc->getElementsByTagName('div')->item(0);
        $texts = [];
        $xp = new \DOMXPath($doc);
        foreach ($xp->query('.//text()', $root) as $t) {
            if (!self::skipped($t, $root) && trim($t->nodeValue) !== '') {
                $texts[] = $t;
            }
        }
        self::link($doc, $root, $texts, $diskNames);
        $texts = [];
        foreach ($xp->query('.//text()', $root) as $t) {
            if (!self::skipped($t, $root) && trim($t->nodeValue) !== '') {
                $texts[] = $t;
            }
        }
        $re = self::pattern();
        $seen = new \SplObjectStorage();
        $used = [];
        foreach ($texts as $node) {
            $scope = self::scope($node, $root);
            if (!$seen->contains($scope)) {
                $seen[$scope] = [];
            }
            $off = 0;
            while ($node !== null && preg_match($re, $node->nodeValue, $m, PREG_OFFSET_CAPTURE, $off)) {
                $id = null;
                foreach ($m as $k => $v) {
                    if (is_string($k) && $v[1] >= 0 && $v[0] !== '') {
                        $id = str_replace('_', '-', $k);
                        // ids with an underscore of their own (risk-data_path)
                        if (!isset(self::TERMS[$id])) {
                            $id = preg_replace('/^risk-data-path$/', 'risk-data_path', $id);
                        }
                        break;
                    }
                }
                $word = $m[0][0];
                $at = $m[0][1];
                $ids = $seen[$scope];
                if ($id === null || isset($ids[$id])) {
                    $off = $at + strlen($word);
                    continue;
                }
                $ids[$id] = true;
                $seen[$scope] = $ids;
                $used[$id] = true;
                $rest = $node->splitText(mb_strlen(substr($node->nodeValue, 0, $at), 'UTF-8'));
                $after = $rest->splitText(mb_strlen($word, 'UTF-8'));
                $b = $doc->createElement('button');
                $b->setAttribute('type', 'button');
                $b->setAttribute('class', 'fc-term');
                $b->setAttribute('popovertarget', "fc-tip-$id");
                $b->setAttribute('data-term', $id);
                $b->appendChild($doc->createTextNode($word));
                $rest->parentNode->replaceChild($b, $rest);
                $node = $after;
                $off = 0;
            }
        }
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $c) {
            $out .= $doc->saveHTML($c);
        }
        $tips = '';
        foreach (array_keys(self::TERMS) as $id) {
            $tips .= self::tipHtml($id);   // every term's popover: the glossary links work for all of them
        }
        return $out . "\n" . self::listHtml() . "\n" . '<div class="fc-tips">' . $tips . '</div>';
    }
}
