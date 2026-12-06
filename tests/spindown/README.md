Spin-down settings as Unraid keeps them, for tests/spindown-test.php (example data, names generic).
never/: var.ini spindownDelay="0" (Never), every disks.ini section spindownDelay="-1" (Use default): what a server with spin-down off has.
mixed/: default Never, disk3 its own 30 minutes, the pool device archive its own 45 minutes.
reverse/: default 30 minutes, disk3 its own Never, disk2 its own "2" (= 2 hours).
flash/: no emhttp state (fallback): /boot/config/disk.cfg with CRLF (default Never, diskSpindownDelay.3 = 30) and
/boot/config/pools/archive.cfg diskSpindownDelay="1" (1 hour).
