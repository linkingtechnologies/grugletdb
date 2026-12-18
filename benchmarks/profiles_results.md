# Storage profile comparison

5000 rows, 100 reads and 60 writes per class, 4 concurrent processes, median of 3 trials. PHP 8.3.31, SQLite 3.40.1, Linux-5.15.146.1-microsoft-standard-WSL2-x86_64-with-glibc2.36.

Every profile returned the same rows for every statement and the same final table.

The tables up to the automatic index choice were measured at commit 679dedb. Their concurrent load is mostly reads, one write every five statements; concurrent writes are measured in the group commit section.

- `unpacked`: historical unpacked engine (lsm-binary)
- `packed`: legacy packed profile (lsm-packed)
- `o1-unpacked`: ordered indexes without block packing
- `o1-packed`: ordered indexes with block packing
- `o1-group`: ordered, packed, group commit (fixed window, no byte budget)
- `o1`: default lsm-o1
- `sqlite`: SQLite WAL, synchronous=FULL

One machine, a virtual disk, short runs: the figures compare the profiles with each other and promise nothing elsewhere. SQLite runs in the Python process, GrugletDB in PHP. `-` is a figure the side does not expose.

## Median latency, ms (one statement, autocommit)

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| point by rowid | 0.643 | 0.665 | 0.529 | 0.564 | 0.551 | 0.597 | 0.006 |
| point by unique key | 0.834 | 0.779 | 0.769 | 0.702 | 0.699 | 0.7 | 0.005 |
| index range | 13.101 | 9.486 | 1.87 | 0.945 | 0.937 | 0.938 | 0.008 |
| order by limit | 12.434 | 8.799 | 1.698 | 0.825 | 0.82 | 0.833 | 0.007 |
| covering index | 12.265 | 8.52 | 3.835 | 2.885 | 2.883 | 2.847 | 0.028 |
| count | 12.016 | 8.381 | 1.618 | 0.934 | 0.934 | 0.939 | 0.007 |
| distinct | 54.407 | 54.519 | 29.538 | 27.621 | 27.56 | 27.503 | 0.181 |
| two indexes | 514.358 | 404.639 | 5.811 | 3.187 | 3.101 | 2.963 | 0.011 |
| insert | 13.237 | 13.501 | 13.419 | 13.145 | 14.565 | 14.603 | 1.666 |
| update | 13.456 | 15.724 | 13.85 | 13.929 | 16.255 | 16.21 | 1.763 |
| delete | 12.954 | 14.788 | 13.669 | 14.045 | 15.628 | 15.365 | 1.549 |
| first query after opening | 5.938 | 24.833 | 20.82 | 28.916 | 9.924 | 31.177 | 0.423 |

## 95th percentile, ms

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| point by rowid | 0.881 | 1.157 | 0.782 | 1.303 | 1.459 | 1.304 | 0.009 |
| point by unique key | 1.337 | 1.341 | 1.023 | 1.156 | 1.031 | 1.182 | 0.011 |
| index range | 40.477 | 12.157 | 2.9 | 1.698 | 1.346 | 1.615 | 0.014 |
| order by limit | 14.427 | 10.541 | 3.075 | 0.986 | 0.947 | 1.153 | 0.009 |
| covering index | 14.658 | 10.796 | 5.054 | 3.652 | 3.505 | 3.41 | 0.04 |
| count | 14.065 | 9.992 | 2.881 | 1.135 | 1.233 | 1.177 | 0.008 |
| distinct | 61.245 | 56.685 | 30.078 | 28.188 | 30.229 | 28.085 | 0.212 |
| two indexes | 529.882 | 418.742 | 8.503 | 5.362 | 5.27 | 5.276 | 0.019 |
| insert | 26.34 | 25.219 | 26.234 | 25.014 | 26.9 | 26.607 | 2.158 |
| update | 25.097 | 26.864 | 26.006 | 24.304 | 29.79 | 27.157 | 2.093 |
| delete | 17.085 | 19.999 | 18.162 | 19.463 | 23.975 | 21.24 | 1.932 |

## 99th percentile, ms

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| point by rowid | 1.123 | 1.452 | 0.91 | 2.179 | 2.184 | 2.331 | 0.017 |
| point by unique key | 1.678 | 2.54 | 1.226 | 1.506 | 1.824 | 1.67 | 0.033 |
| index range | 51.169 | 14.566 | 4.323 | 3.902 | 4.429 | 2.911 | 0.061 |
| order by limit | 15.357 | 12.148 | 3.257 | 1.141 | 1.033 | 1.678 | 0.038 |
| covering index | 15.47 | 11.25 | 5.65 | 4.053 | 3.68 | 3.681 | 0.054 |
| count | 15.376 | 10.64 | 2.935 | 1.324 | 1.323 | 1.378 | 0.032 |
| distinct | 61.245 | 56.685 | 30.078 | 28.188 | 30.229 | 28.085 | 0.212 |
| two indexes | 592.611 | 436.682 | 9.121 | 7.639 | 6.359 | 6.818 | 0.043 |
| insert | 32.095 | 28.383 | 29.266 | 33.19 | 31.341 | 30.487 | 3.827 |
| update | 321.411 | 177.884 | 322.963 | 189.785 | 185.705 | 175.719 | 3.463 |
| delete | 26.996 | 27.101 | 27.768 | 26.646 | 29.327 | 30.429 | 2.065 |

## Throughput, statements per second

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| point by rowid | 1496.6 | 1333.5 | 1814.2 | 1414.5 | 1406.9 | 1385.8 | 171914 |
| point by unique key | 1136.2 | 1171 | 1311.8 | 1392.1 | 1401.6 | 1341.1 | 121517 |
| index range | 63.9 | 101.6 | 493.1 | 871.5 | 916 | 923.3 | 98319.3 |
| order by limit | 80.5 | 110.5 | 540.1 | 1181.9 | 1200.2 | 1134.2 | 113480 |
| covering index | 81.7 | 114.6 | 245.1 | 335.8 | 337.5 | 341.9 | 33113.6 |
| count | 82.6 | 117.4 | 540 | 1044.2 | 1039.5 | 1039.2 | 121902 |
| distinct | 17.9 | 18.2 | 33.8 | 36.1 | 36.1 | 36.3 | 5412.6 |
| two indexes | 1.9 | 2.5 | 162.1 | 290.2 | 295.1 | 310.6 | 79205.1 |
| insert | 62.8 | 61.6 | 61.8 | 62.2 | 57.3 | 58.5 | 563.1 |
| update | 50.7 | 51.5 | 49.7 | 56.1 | 47.6 | 49.8 | 524.7 |
| delete | 74 | 63.9 | 69.5 | 66.4 | 60.5 | 61.8 | 615.9 |
| load, rows per second | 1023.2 | 659.8 | 988.7 | 1221.2 | 742.1 | 737.9 | 41551.5 |
| concurrent, statements per second | 367.8 | 298.6 | 342.1 | 306.4 | 384.9 | 300.6 | 1970.5 |

## Concurrency

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| p95 ms | 45.764 | 43.754 | 46.189 | 44.83 | 41.509 | 42.491 | 1.978 |
| p99 ms | 63.723 | 55.238 | 64.84 | 61.704 | 50.117 | 54.242 | 4.005 |
| commit conflicts retried | 0 | 0 | 0 | 0 | 0 | 0 | - |
| file syncs | 406 | 365 | 406 | 404 | 371 | 385 | - |
| directory syncs | 311 | 251 | 311 | 314 | 236 | 251 | - |

## Resources

| Measure | unpacked | packed | o1-unpacked | o1-packed | o1-group | o1 | sqlite |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| bytes after load | 5.88284e+06 | 5.96419e+06 | 5.98447e+06 | 6.02966e+06 | 6.02786e+06 | 6.02775e+06 | 757760 |
| files after load | 494 | 178 | 496 | 182 | 183 | 183 | 1 |
| objects after load | 487 | 170 | 489 | 175 | 175 | 175 | 0 |
| bytes at the end | 8.82763e+06 | 4.3886e+06 | 8.97399e+06 | 4.27763e+06 | 8.99594e+06 | 4.28107e+06 | 778240 |
| files at the end | 1500 | 234 | 1503 | 250 | 1017 | 251 | 1 |
| write amplification of the load | 15.05 | 15.25 | 15.31 | 15.42 | 15.42 | 15.42 | - |
| file syncs of the load | 523 | 211 | 525 | 211 | 211 | 211 | - |
| directory syncs of the load | 353 | 153 | 353 | 153 | 153 | 153 | - |
| compactions during the load | 1 | 1 | 1 | 1 | 1 | 1 | - |
| compaction input bytes during the load | 1.95493e+06 | 1.95504e+06 | 1.99472e+06 | 1.99483e+06 | - | 1.99483e+06 | - |
| block reads, point by rowid | 51 | 22 | 60 | 24 | 24 | 24 | - |
| cache hits, point by rowid | 249 | 29 | 162 | 36 | 37 | 37 | - |
| peak resident KiB | 45096 | 46876 | 42804 | 44824 | 44852 | 44836 | 22480 |

## Automatic index choice, before and after

Default `lsm-o1`, same workload and seed, commit 7028075 against 679dedb, median latency in ms. Only `two indexes` has more than one usable index: its first declared one matches 95% of the rows.

| Statement | before | after |
| --- | ---: | ---: |
| point by rowid | 0.544 | 0.597 |
| point by unique key | 0.7 | 0.7 |
| index range | 0.932 | 0.938 |
| order by limit | 0.815 | 0.833 |
| covering index | 2.857 | 2.847 |
| count | 0.935 | 0.939 |
| distinct | 27.534 | 27.503 |
| two indexes | 774.888 | 2.963 |
| insert | 14.578 | 14.603 |
| update | 16.362 | 16.21 |
| delete | 15.635 | 15.365 |

## Group commit under concurrent writes, before and after

Commit 679dedb against this change, both sources in every trial: `profiles.py --writes 60 --repeat 9 --profiles o1-packed o1 --baseline <src of 679dedb>`. The processes share 320 inserts and read nothing. `o1-packed` has no group commit and is the control: its source paths are the same before and after. Medians of 9 trials; the last column is the median of the trial by trial ratios of `lsm-o1`.

| Measure | o1-packed before | o1-packed after | o1 before | o1 after | o1 after / before |
| --- | ---: | ---: | ---: | ---: | ---: |
| load in batches of 100, rows per second | 837 | 898 | 524 | 849 | 1.50 |
| 4 processes, inserts per second | 57.8 | 53.2 | 67.1 | 68.2 | 1.01 |
| 16 processes, inserts per second | 49.3 | 57.7 | 52.9 | 73.1 | 1.38 |
| 16 processes, p50 ms | 236 | 225 | 245 | 145 | 0.65 |
| 16 processes, p99 ms | 748 | 581 | 719 | 451 | 0.47 |
| one writer, insert p50 ms | 16.3 | 17.2 | 16.0 | 14.5 | 0.86 |
| one writer, update p50 ms | 16.7 | 17.4 | 17.8 | 15.5 | 0.85 |
| one writer, delete p50 ms | 15.8 | 18.4 | 16.7 | 15.5 | 0.93 |

Two changes: a writer whose commit a leader has published no longer waits for the queue gate just to remove its own files, and the leader no longer looks up again what was read on the very state the group extends. With 16 processes the default gained in 7 trials of 9; with 4 no difference can be told from the noise; a lone writer's statements were shorter in at least 8 trials of 9, and the load was faster in all 9, because a leader no longer looks up every key of a batch a second time. Single trials at 16 processes on this machine ranged from under 30 to over 130 inserts per second, so only alternated runs are comparable.

The same comparison on a GitHub-hosted runner, by the manual workflow (run 49172470934: 19a701c against 679dedb, 5 trials, PHP 8.4.28, SQLite 3.46.1, Linux 7.0.0 on Azure). The last column is the ratio of the two medians of `lsm-o1`.

| Measure | o1-packed before | o1-packed after | o1 before | o1 after | o1 after / before |
| --- | ---: | ---: | ---: | ---: | ---: |
| load in batches of 100, rows per second | 3890 | 3907 | 2726 | 3730 | 1.37 |
| 4 processes, inserts per second | 228.8 | 225.7 | 245.0 | 240.1 | 0.98 |
| 16 processes, inserts per second | 189.6 | 192.3 | 308.3 | 336.1 | 1.09 |
| 16 processes, p50 ms | 63.1 | 63.0 | 38.5 | 36.2 | 0.94 |
| 16 processes, p99 ms | 150 | 156 | 93 | 76 | 0.81 |
| one writer, insert p50 ms | 3.46 | 3.53 | 3.83 | 3.54 | 0.92 |
| one writer, update p50 ms | 3.99 | 3.88 | 4.29 | 3.97 | 0.93 |
| one writer, delete p50 ms | 3.86 | 3.84 | 4.22 | 3.90 | 0.92 |

Both machines agree on the direction and differ on the size, which depends on what a file sync costs: a single insert takes about 15 ms on the local virtual disk and 3.5 ms on the runner. The control moved by at most 2% in the insert rates and the load on the runner, and by up to 17% locally.

## What these runs show

- Ordered indexes answer ranges, `ORDER BY ... LIMIT` and `count(*)` about ten times faster than the legacy format; block packing about halves that again and writes a third of the files.
- Choosing the index from the data removes the two-index worst case and leaves single-index statements within the noise of the runs.
- Group commit needs writers that overlap, and what it gives depends on the disk. With inserts only, `lsm-o1` did 1.3 times the inserts per second of the same layout without it on the local disk, with 4 and with 16 processes, and 1.06 and 1.75 times on the runner. The mostly read load of the tables above cannot show this: its four processes seldom commit at the same time.
- SQLite is far ahead: about 9 times faster per write, over 100 times per read, and 5 to 8 times smaller on disk. Write amplification of the load is about 15.
- Not covered: ADOdb, HTTP and Camila Framework paths (their own benchmarks), real disks, large databases.
