<?php

$inputPath = $argv[1] ?? null;
$outputPath = $argv[2] ?? '/dev/null';

if (!$inputPath || !file_exists($inputPath)) {
    fwrite(STDERR, "Usage: php profile.php <input.csv> [output.json]\n");
    exit(1);
}

function fmt_time(float $ns): string {
    if ($ns >= 1e9) return sprintf('%.3fs', $ns / 1e9);
    if ($ns >= 1e6) return sprintf('%.2fms', $ns / 1e6);
    return sprintf('%.0fus', $ns / 1e3);
}

function fmt_bytes(int $b): string {
    if ($b >= 1073741824) return sprintf('%.2f GB', $b / 1073741824);
    if ($b >= 1048576) return sprintf('%.2f MB', $b / 1048576);
    if ($b >= 1024) return sprintf('%.2f KB', $b / 1024);
    return "$b B";
}

function fmt_pct(float $part, float $total): string {
    return $total > 0 ? sprintf('%.1f%%', $part / $total * 100) : '0.0%';
}

function profiledParseRange(string $inputPath, int $start, int $end): array
{
    $stats = [
        'fread_time_ns' => 0,
        'fread_calls' => 0,
        'fread_bytes' => 0,
        'process_time_ns' => 0,
        'tail_join_time_ns' => 0,
        'tail_joins' => 0,
        'lines_parsed' => 0,
        'unique_keys' => 0,
        'memory_start' => memory_get_usage(),
        'memory_peak' => 0,
        'total_time_ns' => 0,
        'chunks_processed' => 0,
        'strpos_scans' => 0,
        'substr_calls' => 0,
    ];

    $t_total_start = hrtime(true);

    $data = [];
    $handle = fopen($inputPath, 'rb');
    stream_set_read_buffer($handle, 0);
    stream_set_chunk_size($handle, 2097152);
    fseek($handle, $start);
    $remaining = $end - $start;
    $tail = '';

    while ($remaining > 0) {
        $t_read = hrtime(true);
        $chunk = fread($handle, $remaining > 2097152 ? 2097152 : $remaining);
        $stats['fread_time_ns'] += hrtime(true) - $t_read;
        $stats['fread_calls']++;

        $chunkLen = strlen($chunk);
        $remaining -= $chunkLen;
        $stats['fread_bytes'] += $chunkLen;
        $pos = 0;

        $t_proc = hrtime(true);

        if ($tail !== '') {
            $t_tail = hrtime(true);
            $firstNl = strpos($chunk, "\n");
            $stats['strpos_scans']++;

            if ($firstNl === false) {
                $tail .= $chunk;
                $stats['tail_join_time_ns'] += hrtime(true) - $t_tail;
                $stats['tail_joins']++;
                $stats['process_time_ns'] += hrtime(true) - $t_proc;
                $stats['chunks_processed']++;
                continue;
            }

            $line = $tail . substr($chunk, 0, $firstNl);
            $stats['substr_calls']++;
            $tail = '';
            $lineLen = strlen($line);

            if ($lineLen > 35) {
                $key = substr($line, 19, $lineLen - 34);
                $stats['substr_calls']++;
                if (isset($data[$key])) {
                    $data[$key]++;
                } else {
                    $data[$key] = 1;
                }
                $stats['lines_parsed']++;
            }

            $pos = $firstNl + 1;
            $stats['tail_join_time_ns'] += hrtime(true) - $t_tail;
            $stats['tail_joins']++;
        }

        $lastNl = strrpos($chunk, "\n");
        $stats['strpos_scans']++;

        if ($lastNl === false || $lastNl < $pos) {
            $tail = ($pos === 0) ? $chunk : substr($chunk, $pos);
            if ($pos > 0) $stats['substr_calls']++;
            $stats['process_time_ns'] += hrtime(true) - $t_proc;
            $stats['chunks_processed']++;
            continue;
        }

        if ($lastNl < $chunkLen - 1) {
            $tail = substr($chunk, $lastNl + 1);
            $stats['substr_calls']++;
        }

        while ($pos < $lastNl) {
            $nlPos = strpos($chunk, "\n", $pos);
            $stats['strpos_scans']++;
            $key = substr($chunk, $pos + 19, $nlPos - $pos - 34);
            $stats['substr_calls']++;
            if (isset($data[$key])) {
                $data[$key]++;
            } else {
                $data[$key] = 1;
            }
            $stats['lines_parsed']++;
            $pos = $nlPos + 1;
        }

        $stats['process_time_ns'] += hrtime(true) - $t_proc;
        $stats['chunks_processed']++;
    }

    if ($tail !== '') {
        $len = strlen($tail);
        if ($len > 35) {
            $key = substr($tail, 19, $len - 34);
            if (isset($data[$key])) {
                $data[$key]++;
            } else {
                $data[$key] = 1;
            }
            $stats['lines_parsed']++;
        }
    }

    fclose($handle);

    $stats['unique_keys'] = count($data);
    $stats['memory_peak'] = memory_get_usage(true);
    $stats['total_time_ns'] = hrtime(true) - $t_total_start;

    return ['data' => $data, 'stats' => $stats];
}


$t_wall_start = hrtime(true);

// --- Phase 1: Split point ---
$t0 = hrtime(true);
$fileSize = filesize($inputPath);
$handle = fopen($inputPath, 'rb');
stream_set_read_buffer($handle, 0);
fseek($handle, $fileSize >> 1);
fgets($handle);
$splitPoint = ftell($handle);
fclose($handle);
$t_split = hrtime(true) - $t0;

// --- Phase 2: Fork ---
$useIgbinary = function_exists('igbinary_serialize');
$shmDir = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
$workerFile = $shmDir . '/p100m_profile_0.dat';

$t0 = hrtime(true);
$pid = pcntl_fork();
$t_fork = hrtime(true) - $t0;

if ($pid === 0) {
    $result = profiledParseRange($inputPath, $splitPoint, $fileSize);
    $payload = ['data' => $result['data'], 'stats' => $result['stats']];
    file_put_contents($workerFile, $useIgbinary ? igbinary_serialize($payload) : serialize($payload));
    exit(0);
}

// --- Phase 3: Parent parseRange ---
$t0 = hrtime(true);
$parentResult = profiledParseRange($inputPath, 0, $splitPoint);
$t_parent_parse = hrtime(true) - $t0;
$merged = $parentResult['data'];
$parentStats = $parentResult['stats'];

// --- Phase 4: Wait for child ---
$t0 = hrtime(true);
pcntl_waitpid($pid, $status);
$t_wait = hrtime(true) - $t0;

// --- Phase 5: IPC read + deserialize ---
$t0 = hrtime(true);
$raw = file_get_contents($workerFile);
$t_ipc_read = hrtime(true) - $t0;
$ipcFileSize = strlen($raw);

$t0 = hrtime(true);
$childPayload = $useIgbinary ? igbinary_unserialize($raw) : unserialize($raw);
$t_deserialize = hrtime(true) - $t0;
unlink($workerFile);

$childData = $childPayload['data'];
$childStats = $childPayload['stats'];

// --- Phase 6: Merge ---
$t0 = hrtime(true);
foreach ($childData as $key => $count) {
    if (isset($merged[$key])) {
        $merged[$key] += $count;
    } else {
        $merged[$key] = $count;
    }
}
$t_merge = hrtime(true) - $t0;

// --- Phase 7: Result build ---
$t0 = hrtime(true);
$result = [];
foreach ($merged as $key => $count) {
    $result[substr($key, 0, -11)][substr($key, -10)] = $count;
}
$t_result_build = hrtime(true) - $t0;

// --- Phase 8: Sort ---
$t0 = hrtime(true);
foreach ($result as &$dates) {
    ksort($dates);
}
unset($dates);
$t_sort = hrtime(true) - $t0;

// --- Phase 9: JSON output ---
$t0 = hrtime(true);
file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
$t_json = hrtime(true) - $t0;

$t_wall_total = hrtime(true) - $t_wall_start;


// ===== REPORT =====
$sep = str_repeat('=', 70);
$sep2 = str_repeat('-', 70);

fwrite(STDERR, "\n$sep\n");
fwrite(STDERR, "  PARSER PROFILING REPORT\n");
fwrite(STDERR, "$sep\n\n");

fwrite(STDERR, "Input:  $inputPath (" . fmt_bytes($fileSize) . ")\n");
fwrite(STDERR, "Output: $outputPath\n");
fwrite(STDERR, "Split:  " . fmt_bytes($splitPoint) . " / " . fmt_bytes($fileSize - $splitPoint) . "\n");
fwrite(STDERR, "IPC:    " . ($useIgbinary ? 'igbinary' : 'serialize') . " (" . fmt_bytes($ipcFileSize) . ")\n");
fwrite(STDERR, "\n");

// Phase timing table
fwrite(STDERR, "$sep2\n");
fwrite(STDERR, "  PHASE TIMING (wall clock)\n");
fwrite(STDERR, "$sep2\n");
$phases = [
    ['Split point calc', $t_split],
    ['Fork', $t_fork],
    ['Parent parseRange', $t_parent_parse],
    ['Wait for child', $t_wait],
    ['IPC file read', $t_ipc_read],
    ['Deserialize', $t_deserialize],
    ['Merge', $t_merge],
    ['Result build (substr)', $t_result_build],
    ['Sort (ksort)', $t_sort],
    ['JSON encode + write', $t_json],
];

$maxLabel = 0;
foreach ($phases as $p) {
    $maxLabel = max($maxLabel, strlen($p[0]));
}

foreach ($phases as $p) {
    $label = str_pad($p[0], $maxLabel + 2);
    fwrite(STDERR, sprintf("  %s %10s  %s\n", $label, fmt_time($p[1]), fmt_pct($p[1], $t_wall_total)));
}

fwrite(STDERR, "\n  " . str_pad('TOTAL WALL TIME', $maxLabel + 2) . fmt_time($t_wall_total) . "\n");
fwrite(STDERR, "\n");

// Parent vs child comparison
fwrite(STDERR, "$sep2\n");
fwrite(STDERR, "  parseRange BREAKDOWN (per worker)\n");
fwrite(STDERR, "$sep2\n");

$workers = ['Parent' => $parentStats, 'Child' => $childStats];
foreach ($workers as $name => $s) {
    $overhead = $s['total_time_ns'] - $s['fread_time_ns'] - $s['process_time_ns'];
    fwrite(STDERR, "\n  [$name]\n");
    fwrite(STDERR, sprintf("    Total time:        %s\n", fmt_time($s['total_time_ns'])));
    fwrite(STDERR, sprintf("    fread I/O time:    %s  (%s of worker total)\n",
        fmt_time($s['fread_time_ns']), fmt_pct($s['fread_time_ns'], $s['total_time_ns'])));
    fwrite(STDERR, sprintf("    Processing time:   %s  (%s of worker total)\n",
        fmt_time($s['process_time_ns']), fmt_pct($s['process_time_ns'], $s['total_time_ns'])));
    fwrite(STDERR, sprintf("    Tail join time:    %s  (%s of worker total)\n",
        fmt_time($s['tail_join_time_ns']), fmt_pct($s['tail_join_time_ns'], $s['total_time_ns'])));
    fwrite(STDERR, sprintf("    Overhead (other):  %s  (%s of worker total)\n",
        fmt_time($overhead), fmt_pct($overhead, $s['total_time_ns'])));
    fwrite(STDERR, "\n");
    fwrite(STDERR, sprintf("    fread calls:       %s\n", number_format($s['fread_calls'])));
    fwrite(STDERR, sprintf("    Bytes read:        %s\n", fmt_bytes($s['fread_bytes'])));
    fwrite(STDERR, sprintf("    Avg fread size:    %s\n", $s['fread_calls'] > 0 ? fmt_bytes((int)($s['fread_bytes'] / $s['fread_calls'])) : 'N/A'));
    fwrite(STDERR, sprintf("    Chunks processed:  %s\n", number_format($s['chunks_processed'])));
    fwrite(STDERR, sprintf("    Lines parsed:      %s\n", number_format($s['lines_parsed'])));
    fwrite(STDERR, sprintf("    Unique keys:       %s\n", number_format($s['unique_keys'])));
    fwrite(STDERR, sprintf("    Tail joins:        %s\n", number_format($s['tail_joins'])));
    fwrite(STDERR, "\n");
    fwrite(STDERR, sprintf("    strpos/strrpos:    %s calls\n", number_format($s['strpos_scans'])));
    fwrite(STDERR, sprintf("    substr calls:      %s calls\n", number_format($s['substr_calls'])));
    fwrite(STDERR, "\n");

    $linesPerSec = $s['total_time_ns'] > 0 ? $s['lines_parsed'] / ($s['total_time_ns'] / 1e9) : 0;
    $bytesPerSec = $s['total_time_ns'] > 0 ? $s['fread_bytes'] / ($s['total_time_ns'] / 1e9) : 0;
    fwrite(STDERR, sprintf("    Throughput:        %s lines/sec\n", number_format($linesPerSec, 0)));
    fwrite(STDERR, sprintf("    I/O throughput:    %s/sec\n", fmt_bytes((int)$bytesPerSec)));
    fwrite(STDERR, sprintf("    Avg ns/line:       %s\n",
        $s['lines_parsed'] > 0 ? number_format($s['total_time_ns'] / $s['lines_parsed'], 1) . ' ns' : 'N/A'));
    fwrite(STDERR, sprintf("    Memory (peak):     %s\n", fmt_bytes($s['memory_peak'])));
}

// Combined stats
fwrite(STDERR, "\n$sep2\n");
fwrite(STDERR, "  COMBINED STATS\n");
fwrite(STDERR, "$sep2\n");
$totalLines = $parentStats['lines_parsed'] + $childStats['lines_parsed'];
$totalUniqueP = $parentStats['unique_keys'];
$totalUniqueC = $childStats['unique_keys'];
$totalMergedKeys = count($merged);
$totalResultGroups = count($result);

fwrite(STDERR, sprintf("  Total lines parsed:   %s\n", number_format($totalLines)));
fwrite(STDERR, sprintf("  Parent unique keys:   %s\n", number_format($totalUniqueP)));
fwrite(STDERR, sprintf("  Child unique keys:    %s\n", number_format($totalUniqueC)));
fwrite(STDERR, sprintf("  Merged unique keys:   %s\n", number_format($totalMergedKeys)));
fwrite(STDERR, sprintf("  Result groups:        %s\n", number_format($totalResultGroups)));
fwrite(STDERR, sprintf("  Peak memory (main):   %s\n", fmt_bytes(memory_get_peak_usage(true))));

// Bottleneck analysis
fwrite(STDERR, "\n$sep2\n");
fwrite(STDERR, "  BOTTLENECK ANALYSIS\n");
fwrite(STDERR, "$sep2\n\n");

$parseTotal = $t_parent_parse + $t_wait;
$ioTotal = $parentStats['fread_time_ns'] + $childStats['fread_time_ns'];
$cpuTotal = $parentStats['process_time_ns'] + $childStats['process_time_ns'];
$ipcTotal = $t_ipc_read + $t_deserialize;
$postTotal = $t_merge + $t_result_build + $t_sort + $t_json;

fwrite(STDERR, sprintf("  Parse (both workers):  %s  (%s of wall)\n",
    fmt_time($parseTotal), fmt_pct($parseTotal, $t_wall_total)));
fwrite(STDERR, sprintf("    -> I/O (fread):      %s  (combined both workers)\n", fmt_time($ioTotal)));
fwrite(STDERR, sprintf("    -> CPU (processing): %s  (combined both workers)\n", fmt_time($cpuTotal)));
fwrite(STDERR, sprintf("  IPC (read+deser):      %s  (%s of wall)\n",
    fmt_time($ipcTotal), fmt_pct($ipcTotal, $t_wall_total)));
fwrite(STDERR, sprintf("  Post-processing:       %s  (%s of wall)\n",
    fmt_time($postTotal), fmt_pct($postTotal, $t_wall_total)));
fwrite(STDERR, sprintf("    -> Merge:            %s\n", fmt_time($t_merge)));
fwrite(STDERR, sprintf("    -> Result build:     %s\n", fmt_time($t_result_build)));
fwrite(STDERR, sprintf("    -> Sort:             %s\n", fmt_time($t_sort)));
fwrite(STDERR, sprintf("    -> JSON:             %s\n", fmt_time($t_json)));

fwrite(STDERR, "\n  CPU vs I/O ratio in hot loop:\n");
$parentIoRatio = $parentStats['total_time_ns'] > 0 ? $parentStats['fread_time_ns'] / $parentStats['total_time_ns'] : 0;
$parentCpuRatio = $parentStats['total_time_ns'] > 0 ? $parentStats['process_time_ns'] / $parentStats['total_time_ns'] : 0;
$childIoRatio = $childStats['total_time_ns'] > 0 ? $childStats['fread_time_ns'] / $childStats['total_time_ns'] : 0;
$childCpuRatio = $childStats['total_time_ns'] > 0 ? $childStats['process_time_ns'] / $childStats['total_time_ns'] : 0;

fwrite(STDERR, sprintf("    Parent: %.0f%% I/O, %.0f%% CPU\n", $parentIoRatio * 100, $parentCpuRatio * 100));
fwrite(STDERR, sprintf("    Child:  %.0f%% I/O, %.0f%% CPU\n", $childIoRatio * 100, $childCpuRatio * 100));

if ($parentIoRatio > 0.5 || $childIoRatio > 0.5) {
    fwrite(STDERR, "\n  >> DIAGNOSIS: I/O BOUND - fread dominates. Consider larger buffers,\n");
    fwrite(STDERR, "     mmap, or more workers to overlap I/O with CPU.\n");
} elseif ($parentCpuRatio > 0.7) {
    fwrite(STDERR, "\n  >> DIAGNOSIS: CPU BOUND - string processing dominates. Optimize\n");
    fwrite(STDERR, "     strpos/substr calls, key extraction, or try alternate parsing.\n");
} else {
    fwrite(STDERR, "\n  >> DIAGNOSIS: Mixed I/O + CPU. Both contribute significantly.\n");
}

$substrPerLine = $totalLines > 0 ? ($parentStats['substr_calls'] + $childStats['substr_calls']) / $totalLines : 0;
$strposPerLine = $totalLines > 0 ? ($parentStats['strpos_scans'] + $childStats['strpos_scans']) / $totalLines : 0;

fwrite(STDERR, sprintf("\n  Per-line function call overhead:\n"));
fwrite(STDERR, sprintf("    strpos/strrpos per line: %.2f calls\n", $strposPerLine));
fwrite(STDERR, sprintf("    substr per line:         %.2f calls\n", $substrPerLine));

fwrite(STDERR, "\n$sep\n");
fwrite(STDERR, "  END REPORT\n");
fwrite(STDERR, "$sep\n\n");
