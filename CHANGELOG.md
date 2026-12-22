# Changelog

Copied by the build from the <CHANGES> block of unraid-flux-capacitor.plg; edit the .plg, not this file.

## 2026.12.23b
- The Plugins page and the Settings page show the plugin's own icon, the same picture as in Community Applications. They showed a general symbol, because the package did not include the picture.
- The change list links the request by @jorgenjanssonlee behind Other devices on the UPS, in version 2026.12.14a.
- On the About tab, web addresses and contributor names in the change list are links.

## 2026.12.20a
- Two causes of "ASPM off" are now told apart, each with its own text. "The firmware keeps ASPM to itself" is shown only when the kernel says so in the boot log ("FADT indicates ASPM is unsupported" or "OS doesn't have ASPM control"). Root ports that report "ASPM not supported" no longer count as that case: where a device offers L1 and the root port above it reports none, the finding now names the port and, for a root port, points to the port's own ASPM setting in the firmware setup (BIOS), because L1 needs both ends of a link and that setting is per port. A port of a PCIe switch or bridge has no such setting and is named as that. The finding also says whether Linux has ASPM control according to the boot log, or that this could not be read.
- An NVMe drive that offers L1 is no longer told "physical change; no software setting does this" when its link is off. That answer is kept for a drive whose own LnkCap lists no L1. A drive behind a root port without ASPM gets the port setting; a drive whose port also offers L1 gets the BIOS setting or ASPM Helper.
- A NAS board's own SATA controller behind a root port without ASPM is now a finding with a fix (the port's ASPM setting, checked with the array stopped: the fix says how) instead of "nothing to do on this unit".
- Worth it: findings that hold the same package state no longer disagree. A finding with nothing left to change is left out of "fixing all N of these together", and the findings next to it say that the package stays where it is and which part holds it.
- The evidence line of a PCIe device shows the root port's LnkCap next to its LnkCtl, so the two cases can be told apart at a glance.

## 2026.12.18a
- Author shown as luuvasara.

## 2026.12.14a
- New optional setting, Other devices on the UPS (on the Why not lower? tab, under the power supply setting): when the UPS also powers a modem, a router, a switch or the like, give a name and their watts, one device or a group per row (for example "Modem, router, switch" with 22 W). These are your estimates; a plug-in power meter gives the figure, and the help text says so. Up to 6 rows of 0-2000 W each. Suggested by @jorgenjanssonlee (https://github.com/luuvasara/unraid-flux-capacitor/issues/1).
- The declared watts are part of the UPS reading, not of this server. They come off the UPS reading before this server's share is worked out, so the answer line, the power supply loss and the watts with no reading all use the server's share, while the UPS total stays as read. In Where the watts go each entry is its own row, hatched and marked "Your estimate, not measured". The change applies at once to the last result.
- When the declared devices and the server's readings add up to more than the UPS reads, the page says by how much and why that can happen (the estimate is too high, or the UPS reads low at light load; a UPS that reports only a load percentage also reads in steps of its rating), instead of showing a negative or a silent 0.
- With no power reading from a UPS (or a wall-meter total), the setting is shown closed with the reason.
- When the UPS measures some of its outlet groups itself, the setting lists those figures, so a measured number can be entered instead of an estimate.
- A line at the top of the page says what Flux Capacitor is for: where this server's power goes, part by part, with tools that track use over days and months named alongside it.
## 2026.12.12c
- The on-board SATA finding of an Asustor AS6706T now reads the unit's BIOS version (the board's DMI record, the one shown next to Motherboard at the top of the page) and compares it with what Asustor's update gives (1.14 or 1.17 to 1.21, 1.15 or 1.18 to 1.22). A unit that already runs 1.21, 1.22 or newer is told so, and the update is no longer offered: what is left is "no hardware change", and Effort and Saves now say there is nothing to change. On 1.14, 1.15, 1.17 or 1.18 the update route stays and says which version it brings; on another version, or when the version cannot be read, the route stays with a note saying so.
## 2026.12.12b
- A SATA controller that is part of a NAS's board is no longer called an add-on card. On an Asustor AS6706T the ASM1166 carries all six drive bays, yet the check said to move the disks off it, switch it off in the BIOS or update "ASM1166 firmware". The finding (its link without ASPM holds the package at PC3) now says "on-board SATA controller of the Asustor AS6706T", names no move, switch-off or replacement, and gives Asustor's own update route: the App Central app "Jasper Lake Bios Update" (1.0.0.r7, 2023-02-08), which runs only under Asustor's ADM, not under Unraid; Asustor does not say whether it also updates the ASM1166. The controller is recognised with the plugin kit's enclosure profiles (board names and controller), the same ones that draw the bays.
- For such a controller, the CPU-lane check no longer suggests moving it to another slot, and the SATA hot-plug table names its ports as bays of the unit instead of "the card".
- On a phone or a narrow window, an opened finding no longer draws over the rows below it: Unraid gives every table cell a fixed height, which held once the cells were stacked.
## 2026.12.12a
- SATA hot-plug table: a drive in Unraid's unassigned list is named with "unassigned" after its slot, for example "dev1 (unassigned, sdk, WDC WD40EFPX, serial ...)", since devN is only Unraid's counter.
- A text with a byte that is not UTF-8 is shown instead of an empty field on the About tab.
- The installer now shows a short description of the package.
## 2026.12.11d
- Spin-ups a day and the wake rates leave out a parity check, parity sync or rebuild: every disk is busy for the whole check, so its time and the spin-up at its start said nothing about what wakes a disk, and a check of two days made the rates look much lower than they are. The history now notes each check while it runs (pauses included) and also reads the finished ones from Unraid's parity check log, with the time from start to end when the Parity Check Tuning plugin records it. The page says how many hours were left out and when.
- A sampler started again within the same minute (after a plugin update, for example) no longer adds a second sample for that minute, so an hour no longer counts more than 60 samples.
- The causes that name what woke a disk show the share only, never the folder or file names under it (those are your data), and no longer say "every unknown min" when the interval is not known. When one program woke several disks, the others are listed with their disk ("qbittorrent (on disk5), 6 times") instead of the same name over and over.
- An empty pool is judged as a whole: all its drives are named, and when they are all in standby the page says so in a note instead of offering a saving of 1-3 W.
- The slot table places a card in its slot when the firmware gives the slot the card's bus but a device number that is not there, and a card with a PCIe switch (several controllers behind it) lists all of them in its slot instead of listing the rest again as not named by the firmware. A slot the kernel lists with nothing in it reads "kernel slot 0" and "empty".
- Drive models are read in full from udev ("ST24000NM002H-3KS133" instead of "ST24000NM002H-3K"), and models that are read but not in the datasheet table are no longer called "not read". The electricity price source is named the same way everywhere. The idle governor is read once ("menu", not "menumenu").
- A disk already in standby is shown as such ("spins down already") instead of with a saving "if it could spin down". An empty list reads "none" ("VMs: none").
- SATA ports that have a link but no drive in use are listed in a short note, with the model of a drive the kernel detached there. If you removed the drive, there is nothing to do; if not, check its cable and power. An enclosure's own bridge can also answer on an empty bay.
## 2026.12.11c
- Wake rates count only the time that was sampled. A stretch with no sample (the sampler stopped, the server was off) is no longer counted as quiet time, an access before it and one after it no longer make a wake, and the numbers end at the last sample. When no sample has come for more than 5 minutes, the page says so and since when.
- A disk's spin-ups are compared with the break-even only when its own spin-down delay is 15 minutes, the delay the break-even is for. At another delay the verdict uses the wakes the disk would have at 15 minutes and shows the spin-ups seen at its own delay next to them.
- A drive replaced in the same slot starts its own history; the old drive's accesses are no longer priced with the new drive's size and power. The check uses a disk's history only when it was taken on the same device.
- A save of the history to the flash drive that fails (flash full or read-only) is shown on the page and tried again every 15 minutes, instead of being taken as saved.
- C-state residency is read on PHP before 8.3 too (older Unraid releases could not seek in the counter device, so the history had no residency there).
- Turning background history on or off says so when the sampler did not start or stop, or when the setting could not be saved to the flash drive, instead of showing the new state.
- The SATA card in place of an HBA is suggested only when every drive behind the HBA reads as a SATA drive and they fit on the card's 6 ports. Otherwise the advice says to check first: SAS drives and SAS backplanes work only on a SAS HBA. The drives behind it are listed.
- Advice that touches your data says what to check first: an empty pool (no share uses it, nothing on it you need), a pool UUID that no longer exists (never remove a pool that holds data), and a docker or VM image on an array disk now points to Settings, Docker, Docker vDisk location (or the VM Manager storage location) instead of the share setting.
- Fewer wrong warnings: forced ASPM is blamed only when the error lines name the storage controller, or when drive ports reset under an aggressive SATA power setting; an Intel I226 port without a cable is not flagged; the btrfs monitor finding needs "btrfs filesystem show" (other btrfs processes get a separate, low-confidence note); a Realtek NIC without L1 in hardware is still flagged when the r8125 plugin is installed.
- Notes say what to do and how risky it is, on the page and in the command line output, which also shows the comparison line again. One finding for several equal devices gives each device its address and place. In a narrow window an opened row shows its details.
- A check that was killed no longer leaves the page saying a check is running. The members of one pool count once when the page names the source that wakes most disks. Settings are saved as a whole file, never half written.
- The collector also reads each drive's vendor (to tell SATA from SAS), which devices the PCIe error lines name and which SATA ports reset their link, and keeps a PCI domain other than 0000.
## 2026.12.11b
- The power supply model field now knows 56 power supplies instead of 2 (55 measured, one sister-model stand-in that says so), each with its measured efficiency curve from 20 W upward, at 115 V and 230 V where both were measured (it uses 230 V unless you type 115 V after the name). Type a few letters of the name or the part number and pick from the list; spaces, capitals and a trailing W do not matter ("rm750x", "Corsair RM 750X" and "Fractal Design Ion+ 2 Platinum 860W" all find their unit), and a part of a name works when it names one unit only.
- A unit that is not in the list can use its efficiency class instead: type "Class Gold 230 V" (Bronze, Silver, Gold, Platinum or Titanium, the badge on the box). The check then uses the median curve of the measured units of that class and shows the range between the lowest and the highest as the uncertainty. A class built from fewer than 3 units says that it is only an indication. In the Gold and Platinum classes, measured units differ by 15 points or more at 20 W, so the range is wide there; an exact model always wins over a class.
- The form no longer links to any outside database; the numbers it uses ship with the plugin.
## 2026.12.11a
- The power supply form explains itself: what the table is (the unit's efficiency at a few loads, from its test report), the format (pairs of watts:efficiency, at least two, efficiency as 0.88 or 88), an example, where to find the numbers (the unit's independent test report) and that a filled-in table is used instead of the model. It says plainly that the list of units with a measured curve is short for now, and that a model that is not in it uses the automatic 13-20 % estimate.
- Saving checks the whole table with the same reader the check uses, and names the first bad pair ("'40' is not watts:efficiency", fewer than two pairs, an efficiency outside 30-100 %, the same watts twice, zero watts); a table that saved before but was silently ignored is now refused. "88%" is accepted. After saving, and when the page opens, one line says which source the next check uses: your table (3 points), the model's measured curve, or "model not in the list: the automatic 13-20 % estimate". A model name is now matched without regard to spaces ("860 W" and "860W").
- Parity disks are named as such: "parity" and "parity 2" (from Unraid's own disk list, never from the size) wherever a disk is listed, and one short block above the disk table says what parity does to spin-down: it holds no files, it is written with any data disk, read/modify/write wakes the data disk and parity while reconstruct write ("turbo write") wakes every array disk, a parity check reads all disks, so parity usually wakes most. The block shows which write method Unraid has set now. "Parity" opens the same explanation where it appears.
## 2026.12.07a
- Disk Talkers' attribution now reads per disk: under each wake-rate verdict, "Woke it" names what started the disk's recent spin-ups (for example "plex 2 of 3" of the spin-ups Disk Talkers keeps) and "Awake time" shows each source with its share of the time the disk was spinning, written as a number and drawn as a bar along the bottom of the source's box. One line above the table says once where the data comes from, how old it is and what a percentage means; when one source is the top user of most disks, one more line names it, since moving its data or its schedule changes the most disks.
- Spin-down set to Never (the default under Settings, Disk Settings, or a disk's own setting) is now said as such: those disks read "Spin-down off" instead of "Too early", which never changed, and with a day of history the page says what a 15 minute delay would do against the break-even. One note above the table says what is set and why it matters: a stopped 3.5-inch disk draws about 0.3-1.2 W instead of 3-7 W. For those disks "Busy with" names what keeps them busy; "Woke it" is left out, because a disk that never stops is not woken by anything.
- Easier to read: Disk Talkers' placeholders read "no file access" and "unattributed access"; Spin down delay, Woke it, Awake time and No file access open their explanation by click, tap or keyboard; wrapped lines in the wake-rate table are no longer double-spaced, and in a narrow window it shows one block per disk.
- Fixed: a hard disk in use in every 15 minutes of the history read "Spin-down pays" with a saving of about 0 a year; it now reads "Always busy": spin-down would not stop it, so there is nothing to save.
## 2026.12.06a
- Who wakes each hard disk: when the separate Disk Talkers plugin is installed and its data is fresh, the background history names, next to each disk's wake rate, the sources Disk Talkers attributes to the disk's newest spin-ups and to its awake time (for example a container or a host service), with a link to its page. Flux Capacitor only reads Disk Talkers' data file and labels the names as Disk Talkers' attribution.
- Without Disk Talkers, one note above the wake-rate table says it can add that detail and how to get it; it is not shown when no hard disk wakes. When its data is missing, old or in a format Flux Capacitor does not know, the page says so and names no source.
- Fixed: with a day or more of background history and a check result, the page stopped with an error instead of showing the result (the per-disk savings table expected a range where the measured history gives one number).
## 2026.12.05h
- With a currency label other than EUR, a hardware swap shows its cost as a EUR estimate and the saving in kWh and in your currency, without a payback that mixes the two; compare the card price in your currency with the yearly saving. With EUR the payback in years stays.
## 2026.12.05g
- Prices are now settings with EU defaults, under "Optional: your prices": the electricity price per kWh (default the EU average), the drive price per TB (default an example price from a German price check) and a currency label. Every drive is priced by its capacity.
## 2026.12.05f
- Background history, on by default: once a minute Flux Capacitor samples what wakes nothing (each hard disk's I/O counters, its spin state as Unraid keeps it, interrupts, package C-states) and keeps 14 days in RAM. 30 seconds show a moment; a day shows the daily pattern, 14 days the real one. A snapshot of a few KB goes to the flash drive once a day and when the array stops, never to an array or pool disk. Switch it off on the page; removing the plugin removes it.
- The page says what the history is based on (days, the share of minutes sampled) and, per hard disk, scores the wake rate against the drive's break-even: spin-down pays, the data cannot decide, or something wakes the disk often enough that spinning costs less and the waker is worth finding.
- Per disk, what each spin-down delay (15 min to 4 h) would mean: wakes a day, energy saved, and the net per year under three readings of wear (the drive price over its load/unload rating, the IDEMA example, no wear effect), with drive power from a dated list and a price per TB. The access times download as JSON.
- The 30 s check stays for an instant view; with a day or more of history its disk economics use the measured gaps.
## 2026.12.05e
- A new result layout: one sentence with the answer, a chart of where the watts go (from the measured total through each reading to the part no reading explains), and every cause in one sortable table with where it is, whether it sets the floor now or waits, what fixing it saves now, the effort and how to undo it. Choosing a part of the chart lists only its causes; a row opens the full finding as before.
- The busy-workload finding's effort reads "Container or VM change" (it said Unraid setting).
- The README says when checks run by themselves (it still said nothing is sampled at install time).
## 2026.12.05d
- The Plugins page shows the plugin as Flux Capacitor, with a short description, like our other plugins (it showed unraid-flux-capacitor).
- Results arrive without a click: opening the page with no result starts a 30 s check and shows its progress; a check also runs by itself shortly after install or update, and 3 h after the array starts (set the hours with AUTO_CHECK_DELAY_H in the plugin's cfg file). That one waits while a parity check, a disk rebuild or the mover runs, so it measures the normal idle. Every result says when and how it was taken.
- Every technical word in the results has its explanation where it appears (click, tap or keyboard), with what kind of word it is, an example and why it matters here; the glossary stays at the end.
- Risk levels read calmly and say what could go wrong, how you would notice and how to undo it ("Undo: switch back or reboot"; "Care: touches the path to your disks").
- Devices say where they are: the board's slot or M.2 socket from its slot table, whether that is wired to the CPU or the chipset, and the ids Tools, System Devices shows. A slot table and the motherboard and BIOS names are at the top; a CPU-wired device gets a concrete test move to a free chipset slot when the board's data shows one.
- Realtek r8125: the fix now points to Tools, System Drivers (options r8125 aspm=1), and only when Linux has ASPM control and the port offers ASPM; otherwise it says the board or BIOS blocks it and the driver option would not help.
- SATA ports flagged hot-plug are listed one by one with their drive, controller and place; onboard ports get the BIOS switch, enclosure ports are marked expected, no action.
- The interrupt rate is explained: the average gap between wake-ups against the quiet time this CPU's deepest state needs, where the wake-ups come from, and a comparison with the cases we know.
- Command fixes have a "How to apply" block with this server's values, a copy button, how to keep it after a reboot, how to check it and how to undo it. Unraid pages named in the results are links.
## 2026.12.05c
- First public release, on GitHub. Install: Plugins, Install Plugin, with the address in the README; updates arrive through Plugins, Check for updates.
- A check that was stopped part-way (ex. its process was killed) no longer keeps "Run a check" disabled: after about 12 minutes the button is offered again.
- Source links open only web addresses (http and https); any other address is shown as text.
- A check that ends without a result now says so on the page, with the start of its error output, instead of showing only the earlier result.

## 2026.12.05b
- Optional: give your power supply model (or its efficiency points) and the power supply loss is read from that unit's measured efficiency at your real load, instead of the 13-20 % estimate. It only narrows the number: with nothing entered, or a model that is not in rules/psu-curves.json, the automatic estimate stays and no other finding changes. The list holds measured efficiency points from lab tests.

## 2026.12.05a
- Spin-down set to Never is found again: Unraid writes disk.cfg with Windows line ends, which the reader missed; the live value in var.ini is now read first.
- Idle drives are priced per drive from its datasheet: kWh and EUR a year, the share of the start/stop rating used, and drives that wrote nothing since boot. The real cost of spin-down is wear, not the spin-up surge, and the check now says so.
- Per disk, the check tests whether spin-down would only spin the disk up again: accessed in the window, untested, or unused since boot, with what spin-down would save for that disk. When access gaps over hours are supplied, it gives the median and p90 gap, spin-ups per day at the delay, and whether spin-down pays against the drive's start/stop rating.
- A BIOS that keeps ASPM is found even when the boot line has scrolled out of dmesg: the syslog files are read, and every root port reporting "ASPM not supported" counts as the same sign.
- SATA ports flagged hot-plug count only when a drive is on them; empty and dummy ports are no longer reported.
- Pulled drives that Unraid still lists as unassigned are no longer counted.
- A SAS HBA finding shows the payback of a swap to a low-power SATA card on its own draw alone.
- New notes outside the box: the power supply loss (estimated automatically; the model only narrows it) and the UPS's own draw.
- The UPS load is taken as this server's draw; a switch or KVM on the same UPS is mentioned as a small possibility.
- With spin-down Never, the running containers that would wake the disks once it is on are listed (low confidence).
- The parts budget uses each drive's datasheet idle and counts SATA SSDs.

## 2026.12.04b
- On a virtual machine the check says so and names no hardware blocker (the package state and the devices there are not real hardware).
- A rule pattern containing "/" no longer raises a PHP warning; a gawk warning in the disk reader is gone.

## 2026.12.04a
- First version. Settings, Flux Capacitor, "Why not lower?" samples the server for 10-120 s and shows, in order: what holds the CPU package out of deep sleep (the limiting blocker first, then the ones hidden behind it, which save 0 W until it is fixed), what keeps the disks spinning, what a fix is worth, and the watts no reading explains.
- Every finding gives the evidence it read, the effect, the reason in plain words with an example, the existing setting or tool that makes the change, and its sources.
- Reads only: no setting is changed, no SMART or other disk command is sent, and no kernel module is loaded. The result is kept in RAM until the next check or a reboot.
