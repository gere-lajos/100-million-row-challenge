# Optimization Knowhow

## Architecture

The parser uses `pcntl_fork` to split the ~7.5GB CSV file into N equal byte-ranges. Each worker parses its range independently into a flat `int[]` counts array indexed by `(pathId * dateCount) + dateId`. Workers serialize results via `pack('V*', ...)` to temp files. Parent merges by `unpack('V*', ...)` + foreach addition, then writes JSON output.

## Target Environment

- Mac Mini M1, 8 cores (4 performance + 4 efficiency), 12GB available RAM
- PHP 8.5, native execution (no Docker)
- Benchmark: 1 warmup run + 5 measured runs, average reported
- Validation: byte-exact match (`data:verify`)

## What Worked

### Comma-based stride parsing (newline search -> comma search)
Previous approach found newlines to delimit lines, then computed slug/date positions relative to the newline. New approach finds the comma separator directly:
```php
$sep = strpos($chunk, ',', $p);
$counts[$pathIds[substr($chunk, $p, $sep - $p)] + $dateIds[substr($chunk, $sep + 3, 8)]]++;
$p = $sep + 52; // stride: comma(1) + timestamp(25) + newline(1) + prefix(25)
```
The comma is closer to the search start (only slug_len bytes away) vs newline (slug_len + 26 bytes away). The fixed stride of 52 advances directly to the next line's slug start without needing to find the line end. On M4 Pro, this gave ~10% speedup in the hot loop.

### 6x loop unrolling
Processing 6 rows per iteration in the inner loop. Reduces PHP bytecode interpreter overhead (fewer branch evaluations, loop counter updates per row). With a fence of `$lastNl - 600`, the unrolled loop safely handles all but the last ~7 lines, which fall through to a cleanup loop. 4x -> 6x gave marginal improvement. 8x showed no further gain (diminishing returns / instruction cache pressure).

### Non-blocking merge (WNOHANG)
After the parent finishes parsing, polls children with `pcntl_waitpid($cpid, $status, WNOHANG)` to find any already-finished worker. Merges its results immediately instead of blocking on workers in order. Falls back to blocking wait if no worker is ready. Overlaps merge work with slower workers' completion.

### Dynamic worker count via nproc/sysctl
Uses `sysctl -n hw.ncpu` (macOS) or `nproc` (Linux) to detect available cores. On M1 this gives 8 workers, on M4 Pro gives 14. Previous hard-coded 10 workers was suboptimal for both environments. The #1 solution (alexandre-daubois) uses this approach.

### Precomputed date ID hashtable (8-char keys, "YY-MM-DD")
PHP hashtable lookup for short string keys is extremely fast. 7.6x faster than computing the date ID arithmetically with ord()/multiplication. The hashtable approach wins because PHP's internal hash implementation is C-level optimized, while userland arithmetic has interpreter overhead per operation.

### Pre-multiplied pathIds (stores `pathCount * dateCount` offset directly)
Avoids a multiplication per line in the hot loop. The pathIds hashtable stores the base offset into the flat counts array, so the inner loop only does `$pathIds[$slug] + $dateIds[$date]` (one addition) instead of `$pathIds[$slug] * $dateCount + $dateIds[$date]`.

### Flat counts array with `array_fill(0, n, 0)`
Faster than nested arrays or SplFixedArray. Integer-indexed PHP arrays with sequential keys are internally packed arrays, which are cache-friendly and fast to iterate.

### Single-expression hot loop line
```php
$counts[$pathIds[substr($chunk, $p, $sep - $p)] + $dateIds[substr($chunk, $sep + 3, 8)]]++;
```
Minimizes local variable assignments. Each assignment in PHP has overhead (refcount management, etc.). Inlining everything into one expression is measurably faster.

### Dense IPC via single pack/unpack + temp files
`file_put_contents($path, pack('V*', ...$counts))` — one C-level pack + one C-level write. Previous batched approach (foreach loop building 8192-element batches, 53 fwrite calls) added ~10ms per child from PHP loop overhead. The single-call approach eliminates the PHP loop entirely.

### `gc_disable()`
Prevents garbage collector from running during parsing. The parser allocates many small strings (substr results) that are immediately discarded. GC pauses are unnecessary here.

### `stream_set_read_buffer($handle, 0)`
Disables PHP's internal read buffer. Since we already read in large chunks (4MB), the extra buffering layer just adds overhead.

### Leftover carry instead of seek-back
Instead of seeking back to the last newline in each chunk (which requires a syscall), carry the partial line as a `$leftover` string and prepend it to the next chunk's first line. Avoids `fseek` per chunk iteration.

### Data-driven date discovery from 16MB warmup
Reads 16MB to discover all URL slugs and dates actually present in the data. Eliminates `Visit::all()` overhead (~270 object instantiations) and avoids pre-generating all possible dates (2557 -> ~2190 actual dates). Smaller dateCount = smaller counts array = smaller IPC files = faster merge.

### Chunk-based reading
Read 4MB chunks. Avoids per-line syscalls (fgets). Much faster than line-by-line reading.

## What Did NOT Work

### preg_match_all batch extraction
Replaced the strpos/substr hot loop with `preg_match_all('#/blog/([^,]+),20(\d\d-\d\d-\d\d)#', $chunk, $matches)`. The idea was to do all scanning/extraction in a single C-level regex call. Result: **2.2x slower** (3.87s vs 1.71s locally). The bottleneck is the massive array allocation: preg_match_all creates 3 arrays of ~55K strings per 4MB chunk. PHP's array/string allocation overhead for 165K short strings per chunk completely dominates any gains from batch scanning.

### READ_CHUNK = 16MB or 8MB (vs 4MB) on M4 Pro
Tested 2MB, 4MB, 8MB, 16MB chunk sizes on M4 Pro. Results were within noise. 4MB is the sweet spot on M4 Pro. However, on M1, 160KB chunks are dramatically faster (xHeaven proved this: 2.999s vs 3.45s+ with larger chunks). The difference is M1's smaller L2 (12MB shared) vs M4 Pro's larger L2 (16MB+). **Do not trust M4 Pro chunk size benchmarks for M1 optimization.** On M4 Pro, 160KB chunks are ~80% slower than 4MB due to overhead without L2 cache pressure benefits.

### Bucket string accumulation (per-path `$buckets[$id] .= $twoByteStr`)
Microbenchmarked at **37% slower** than direct `$counts[$offset]++` in isolation. However, at full scale with 100M rows, the bucket approach wins when combined with `array_count_values(unpack('v*', ...))` because: (1) string append is sequential/cache-friendly vs random-access array increment, (2) `array_count_values` is a single C-level call processing the entire bucket. Both xHeaven (#1) and our current solution use buckets. The microbenchmark was misleading because the counts array (~511K entries, ~2MB) doesn't fit in L1, causing random-access cache misses at scale.

### Sparse IPC (only serialize non-zero entries)
Wrote `pack('VV', index, value)` pairs for non-zero counts only. File size dropped significantly, but the parent merge loop had to call `unpack('Vidx/Vval', $raw, $offset)` per entry in a PHP loop. Per-call unpack overhead in a loop is much slower than a single bulk `unpack('V*', ...)`. The dense approach processes the entire array in one C-level call.

### Socket-pair IPC (stream_socket_pair)
Replaced temp files with Unix socket pairs. Avoids filesystem, but `fread` in a loop to collect 2MB of data is slower than a single `file_get_contents`. The socket approach also adds `fclose` coordination overhead. Temp files on macOS SSD are effectively memory-backed (unified memory) so the "filesystem overhead" is minimal.

### array_values() + for-loop merge
Tried converting the 1-indexed unpack result to 0-indexed with `array_values()` then using a for-loop. The `array_values()` call copies the entire array, adding ~10% overhead. Current approach uses `for ($i = 0; $i < $totalCells; $i++) { $counts[$i] += $childCounts[$i + 1]; }` which avoids the copy by offsetting by 1 in the child counts (unpack returns 1-indexed).

### Arithmetic date ID computation
Computing `dateId = monthOffsets[(year << 4) | month] + day - 1` using character arithmetic (`ord()`, multiplication, bit shift). 7.6x slower than hashtable lookup. PHP's interpreter overhead per arithmetic operation is high; the hashtable lookup is a single C-level call with an optimized hash function for short strings.

### SplFixedArray for counts
Would break `pack('V*', ...$array)` splat syntax since SplFixedArray is not a native array. Also, for integer-indexed sequential arrays, PHP's internal packed array representation is already optimal.

### shmop (shared memory)
macOS default `kern.sysv.shmmax` is 4MB, too small for our ~2MB-per-worker needs (would need reconfiguration). Not portable and likely similarly limited on the benchmark server. Not worth the complexity.

### Docker benchmarking
Docker Desktop on macOS limits to 2 CPUs by default via cgroup. Results are not representative of the native 8-core benchmark server. The benchmark workflow SSHs into the server and runs PHP natively.

## Performance Breakdown (approximate, WORKERS=nproc, M4 Pro)

| Phase | Share |
|-------|-------|
| Parse (parallel I/O + string ops) | ~88% |
| Merge (unpack + foreach addition) | ~8% |
| JSON write | ~2% |
| Setup (date table, slug discovery, boundaries) | ~2% |

Parse dominates. Merge is the next target but hard to optimize further in pure PHP since `unpack` + foreach is already a tight C-level-backed loop.

## Key Numbers

- Dataset: ~7.5GB, 100M rows
- Line format: `https://stitcher.io/blog/{slug},{YYYY-MM-DDTHH:MM:SS+00:00}`
- URL prefix: 25 chars (`https://stitcher.io/blog/`)
- Comma stride: 52 bytes (comma + 25-char timestamp + newline + 25-char prefix)
- Date extraction: `substr($chunk, $sep + 3, 8)` -> "YY-MM-DD" (8 chars)
- Slug extraction: `substr($chunk, $p, $sep - $p)` where $p is slug start, $sep is comma
- ~200 unique slugs, ~2190 actual dates (discovered from data, fewer than the 2557 possible)
- Max slug length: 47 chars ("building-a-custom-language-in-tempest-highlight")
- Counts array size: ~200 * 2190 = ~438,000 integers (~1.7MB packed)
- IPC file size per worker: ~1.7MB
- Fence margin: 600 bytes (6x max line length from slug start = 6 * 99)

### 8x loop unrolling (vs 6x)
Tested 8x unrolling with fence margin of 800. No measurable improvement over 6x. Likely due to instruction cache pressure — larger unrolled loop body doesn't fit as well in L1 instruction cache.

## Competitive Analysis

### xHeaven (#1, 2.999s — broke 3s barrier)
- Newline-based parsing (same approach as ours before comma switch)
- Bucket string accumulation with 2-byte dateIdChars (same as ours)
- 6x loop unrolling (same as ours)
- 12 hardcoded workers
- 2MB discover chunk + Visit::all() fallback (same as ours)
- **160KB read chunks** — this is the key differentiator vs field (everyone else uses 2-4MB)
- Single `file_put_contents(pack('V*', ...$wCounts))` for IPC (no batching)
- Sequential blocking merge (no WNOHANG)
- Seek-back for partial lines (same as ours)
- JSON: array collection + implode(",\n", $dateEntries) vs our string concat

### Why 160KB chunks matter on M1
M1 has 8 cores (4P+4E), L1-D 128KB/P-core, L2 12MB shared. With 12 workers and 4MB chunks, ~8 active workers hold 32MB+ in combined working set — far exceeding L2. strpos/substr scan through data that's constantly evicted from cache. With 160KB chunks, the active working set fits in L2 (~1.3MB per worker × 8 = ~10.4MB < 12MB). Each chunk nearly fits in L1-D (128KB P-core). This is an M1-specific win — on M4 Pro (16MB+ L2, 14 cores with less contention), 160KB is actually ~80% SLOWER than 4MB.

### Comma-based parsing with buckets (REVERTED — M1 regression)
```php
$sep = strpos($chunk, ',', $p);
$buckets[$pathIds[substr($chunk, $p, $sep - $p)]] .= $dateChars[substr($chunk, $sep + 3, 8)];
$p = $sep + 52;
```
$p tracks slug start (position 25 in each chunk). Compared to newline-based (5 arithmetic ops per line), comma-based needs only 3 arithmetic ops: `$sep - $p`, `$sep + 3`, `$sep + 52`. Saves 3 PHP opcodes per line. On M4 Pro with 4MB chunks, measured **~19% improvement** (1.45s -> 1.17s). However, on M1 with 160KB chunks, measured **~9% REGRESSION** (2.999s xHeaven -> 3.269s us). The M1's Zend Engine dispatch or branch prediction handles newline-based parsing more efficiently. **Do not use comma-based parsing on M1.**

### parallel extension (threads instead of pcntl_fork)
Available on the benchmark server (requires ZTS PHP). Each `parallel\Runtime` gets its own PHP interpreter — no shared memory between threads. Analysis:
- **Input data**: $pathIds (~200 entries) and $dateChars (~2190 entries) must be PHP-serialized per thread. With fork, these are shared via COW (zero copy until modified). Serialization cost: ~100KB × 12 threads = ~1.2MB overhead that fork avoids entirely.
- **Return data**: `Future::value()` PHP-serializes the 438K integer array. Current approach: `pack('v*', ...)` + `file_put_contents` is a single C-level pack + one write (~876KB binary). PHP serialization of 438K integers is significantly slower than binary pack/unpack.
- **Thread creation**: Lighter than fork (no page table duplication). But fork's COW sharing of lookup tables more than compensates.
- **Verdict**: Unlikely to improve performance. The 88% parsing phase is identical regardless of threading model. The 8% IPC phase would likely be slower with PHP serialization vs binary pack/unpack. macOS unified memory makes temp files essentially memory-backed, neutralizing the "no filesystem" advantage.

### Leftover carry (re-evaluated for M1)
KNOWHOW lists leftover carry as working, but platform not specified. With 160KB chunks on M1: 7.5GB / 12 workers / 160KB = ~3,900 chunks per worker. Extra ~160KB string concatenation per chunk × 3,900 = ~156ms overhead vs fseek syscall at ~2μs × 3,900 = ~7.8ms. The concatenation creates a second ~160KB allocation per iteration (fread already allocates one). **Likely slower than fseek-back on M1 with 160KB chunks.** May only benefit larger chunk sizes (4MB+) where syscall cost is proportionally larger relative to chunk processing time.

## Ideas Not Yet Tested

- FFI to call C for the hot loop (would bypass PHP interpreter overhead entirely) - prohibited by rules
- Custom PHP extension for the parse loop - prohibited by rules
- mmap via FFI instead of fread chunks - prohibited by rules
- Overlapping I/O and compute (read next chunk while processing current) - PHP has no async file I/O
- nproc + 2 workers on M1 (oversubscription to hide E-core latency) - can't test locally, need benchmark server
