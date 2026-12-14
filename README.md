# Flux Capacitor for Unraid

Explains why an Unraid server does not idle lower, and what each fix is worth. It reads only: it changes no setting
and sends no disk command. Every finding names the existing Unraid setting, plugin, BIOS option or hardware change
that would fix it, with sources.

Flux Capacitor shows where your server's power goes, part by part; for tracking use over days and months, Home
Assistant's Energy dashboard or Grafana with Prometheus or InfluxDB work well alongside it.

## Install

Plugins, Install Plugin, paste:

```
https://raw.githubusercontent.com/luuvasara/unraid-flux-capacitor/main/unraid-flux-capacitor.plg
```

Requires Unraid 6.12 or later. Updates come through Plugins, **Check for updates**. Flux Capacitor is not in
Community Applications yet; install it with the address above.

Each version is also on the [Releases page](https://github.com/luuvasara/unraid-flux-capacitor/releases), with its
changes, package, `.md5` and `.plg`.

A first check runs by itself shortly after install or update, and another 3 h after the array starts (the hours are set
by AUTO_CHECK_DELAY_H in the plugin's cfg file); that one waits while a parity check, a disk rebuild or the mover runs.
Opening **Settings, Flux Capacitor** with no result starts a 30 s check; **Run a check** samples again. Results are kept
in RAM until the next check or a reboot.

The background history, on by default, samples once a minute what wakes nothing (each hard disk's I/O counters, its
spin state as Unraid keeps it, interrupts, package C-states) and keeps 14 days. The page then scores each hard disk's
wake rate against the drive's break-even and shows what each spin-down delay would mean in energy and wear. It can be
switched off on the page.

Flux Capacitor counts how often a disk wakes, not what wakes it. When the separate
[Disk Talkers](https://forums.unraid.net/topic/198305-plugin-disk-talkers/) plugin is installed and its data is fresh,
the page shows next to each disk's wake rate the sources Disk Talkers attributes to its newest spin-ups and its awake
time, labelled as Disk Talkers' attribution. Without it, one note above the wake-rate table says it can add that detail.

If the UPS also powers other devices (a modem, a router, a switch), give their watts under **Optional: other devices
on the UPS**. They are your estimates; a plug-in power meter gives the figure. The breakdown shows them as their own
rows marked "your estimate" and takes them off the UPS reading before this server's share is worked out.

Prices are settings on the page (Optional: your prices): the electricity price per kWh, the drive price per TB and a
currency label. The defaults are the EU average electricity price and an example drive price.

## What the page shows

1. One sentence: what the server draws, how deep the CPU package sleeps and what holds it.
2. Where the watts go: a chart from the measured total through each reading (CPU package, disks, cards, power supply
   loss) to the part no reading explains. Choosing a part lists only its causes in the table.
3. Every cause in one table, the limiting one first: where it is, whether it sets the package floor now or waits
   behind it (a waiting one saves 0 W until the one above is fixed), what fixing it saves now, the effort and how to
   undo it. A row opens the full finding: the evidence it read, the effect, the reason with an example, the existing
   setting or tool that makes the change, and its sources.
4. Below the table: spin-down disk by disk against its wear, the board and its slots, and notes on reading the numbers.

## Screenshots

The screenshots show example data.

| Example server, light theme | Example server with a BIOS package limit, dark theme |
|---|---|
| ![Example server, light theme](docs/screenshots/example-a-light.png) | ![Example server with a BIOS package limit, dark theme](docs/screenshots/example-b-dark.png) |
| **Before the first check** | **About tab** |
| ![Before the first check, dark theme](docs/screenshots/first-run-dark.png) | ![About tab, light theme](docs/screenshots/about-light.png) |

## Sources

Every finding links the source it rests on and quotes it. A quote marked [SRC] states the fact; [INF] marks an
inference from it that the source does not state. `rules/psu-curves.json` holds measured efficiency curves for about 56
power supplies (the optional power supply form), with a median curve per efficiency class as the fallback.

## Read-only

- A check reads procfs, sysfs, Unraid's state files in RAM and its settings files on the flash drive, and the output
  of lspci, ethtool, the UPS daemon and the Docker and VM lists. It sends no SMART or other disk command and lists no
  folder of the array or the pools, so it wakes no disk.
- It changes no setting and loads no kernel module.
- The result is kept in RAM until the next check or a reboot.
- The background history reads the same kind of sources once a minute and keeps them in RAM. Once a day and when the
  array stops it writes one compressed snapshot of a few KB to the plugin's folder on the flash drive, so a reboot
  keeps it; it never writes to an array or pool disk.
- When Disk Talkers is installed, the page reads its data file in RAM (`/tmp/disk.talkers/state.json`). It never
  writes that file, starts or stops Disk Talkers or calls its control API.
- The other file it writes on the flash drive is its settings file, when you save one of the optional settings (power
  supply, other devices on the UPS, your prices) or switch the history off. Removing the plugin removes both.

## Command line

```
/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-collect --window 30 > facts.json
/usr/local/emhttp/plugins/unraid-flux-capacitor/scripts/flux-capacitor analyze facts.json --text
```

`flux-collect` prints the facts it read as JSON; `flux-capacitor analyze` turns them into the findings (`--json`
for machine-readable output).

## Building and testing

```
./build.sh               # packages/unraid-flux-capacitor-<version>-x86_64-1.txz + .md5, fills &md5; in the .plg
tests/run-tests.sh       # the test suite
```

## Support

Bugs and feature requests: [issues](https://github.com/luuvasara/unraid-flux-capacitor/issues).

## License

GPL-2.0, see [LICENSE](LICENSE). Quotes in the findings belong to their authors and are linked to their sources.
