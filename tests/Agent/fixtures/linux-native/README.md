Captured on a native Linux machine (Ubuntu, kernel 7.0, 4 threads / 2 cores, no WSL) on 2026-12-06 with
`head -60` of each file, so `meminfo` and `stat` are trimmed (the huge `intr` line is dropped), and
`cpuinfo` holds only the first two processors it showed (both core 0 of 2: the tests expect 1 core
and 2 threads for it, not the machine's real 2 and 4).
