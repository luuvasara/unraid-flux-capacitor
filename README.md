# Flux Capacitor for Unraid

Explains why an Unraid server does not idle lower, and what each fix is worth. It reads only: it changes no setting
and sends no disk command. Every finding names the existing Unraid setting, plugin, BIOS option or hardware change
that would fix it, with sources.

## Install

Plugins, Install Plugin, paste:

```
https://raw.githubusercontent.com/luuvasara/unraid-flux-capacitor/main/unraid-flux-capacitor.plg
```

Requires Unraid 6.12 or later. Updates come through Plugins, **Check for updates**. Flux Capacitor is not in
Community Applications yet; install it with the address above.

Each version is also on the [Releases page](https://github.com/luuvasara/unraid-flux-capacitor/releases), with its
changes, package, `.md5` and `.plg`.

Nothing is sampled at install time or at boot. Open **Settings, Flux Capacitor** and press **Run a check**.

## What the page shows

1. What holds the CPU package out of deep sleep: the limiting blocker first (a BIOS limit, the workload, a device
   without ASPM), then the blockers hidden behind it, which save 0 W until the one above is fixed.
2. What keeps the disks spinning (spin-down settings, reconstruct write, wakers), and what spin-down is worth for each
   drive against its wear.
3. Device draw, and the watts no reading explains (wall or UPS minus what is measured).

Each finding gives the evidence it read, the effect, the reason with an example, the existing setting or tool that
makes the change, and its sources.

## Screenshots

The screenshots show example data.

| Example server, light theme | Example server with a BIOS package limit, dark theme |
|---|---|
| ![Example server, light theme](docs/screenshots/example-a-light.png) | ![Example server with a BIOS package limit, dark theme](docs/screenshots/example-b-dark.png) |
| **Before the first check** | **About tab** |
| ![Before the first check, dark theme](docs/screenshots/first-run-dark.png) | ![About tab, light theme](docs/screenshots/about-light.png) |

## Sources

Every finding links the source it rests on and quotes it. A quote marked [SRC] states the fact; [INF] marks an
inference from it that the source does not state. Each power supply in `rules/psu-curves.json` names where its
efficiency points come from.

## Read-only

- A check reads procfs, sysfs, Unraid's state files in RAM and its settings files on the flash drive, and the output
  of lspci, ethtool, the UPS daemon and the Docker and VM lists. It sends no SMART or other disk command and lists no
  folder of the array or the pools, so it wakes no disk.
- It changes no setting and loads no kernel module.
- The result is kept in RAM until the next check or a reboot.
- The only file it writes on the flash drive is its own settings file, and only when you save the optional power
  supply form. Removing the plugin removes it.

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
