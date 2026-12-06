Captured text for the metric parsers.

- `mac/`: captured on the Mac with `vm_stat`, `sysctl -n vm.swapusage|vm.loadavg|hw.memsize`,
  `df -Pk`, `ps -A -o %cpu=` and `ps -o rss= -p`, on 2026-12-06.
- `linux/`: written by hand in the exact format of Linux 5.15's `/proc/meminfo`, `/proc/stat`,
  `/proc/loadavg`, `/proc/<pid>/status`, `/proc/cpuinfo`, `/proc/version` and `df -Pk`, and of
  `powershell.exe …| ConvertTo-Json` (UTF-8, CRLF). PLAN.md E1 asks for captures from the attic
  laptop: replace these with real ones when Pavel has run the capture there (`cat` of each file
  inside WSL); the tests don't change if the format is the same.
