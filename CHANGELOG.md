# Changelog

Copied by the build from the <CHANGES> block of unraid-flux-capacitor.plg; edit the .plg, not this file.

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
