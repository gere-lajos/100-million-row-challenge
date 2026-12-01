<?php

namespace App;

final class PerserV1
{
    public function parse(string $inputPath, string $outputPath): void
    {
        $fileSize = filesize($inputPath);
        $numWorkers = 2; // 2 vCPU on the benchmark server

        $boundaries = [0];
        $handle = fopen($inputPath, 'r');

        for ($i = 1; $i < $numWorkers; $i++) {
            fseek($handle, (int) ($fileSize * $i / $numWorkers));
            fgets($handle);
            $boundaries[] = ftell($handle);
        }

        $boundaries[] = $fileSize;
        fclose($handle);

        $tmpDir = sys_get_temp_dir();
        $children = [];

        for ($i = 0; $i < $numWorkers; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $data = $this->parseRange($inputPath, $boundaries[$i], $boundaries[$i + 1]);
                file_put_contents("$tmpDir/p100m_$i.dat", serialize($data));
                exit(0);
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $merged = [];

        for ($i = 0; $i < $numWorkers; $i++) {
            $file = "$tmpDir/p100m_$i.dat";
            $data = unserialize(file_get_contents($file));

            foreach ($data as $key => $count) {
                if (isset($merged[$key])) {
                    $merged[$key] += $count;
                } else {
                    $merged[$key] = $count;
                }
            }

            unlink($file);
        }

        $result = [];

        foreach ($merged as $key => $count) {
            $path = substr($key, 0, -10);
            $date = substr($key, -10);
            $result[$path][$date] = $count;
        }

        foreach ($result as &$dates) {
            ksort($dates);
        }

        unset($dates);

        file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
    }

    private function parseRange(string $inputPath, int $start, int $end): array
    {
        $data = [];
        $handle = fopen($inputPath, 'r');
        fseek($handle, $start);
        $remaining = $end - $start;
        $tail = '';

        while ($remaining > 0) {
            $readSize = min(4194304, $remaining);
            $chunk = fread($handle, $readSize);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $remaining -= strlen($chunk);

            if ($tail !== '') {
                $chunk = $tail . $chunk;
                $tail = '';
            }

            $lastNl = strrpos($chunk, "\n");

            if ($lastNl === false) {
                $tail = $chunk;
                continue;
            }

            $chunkLen = strlen($chunk);

            if ($lastNl < $chunkLen - 1) {
                $tail = substr($chunk, $lastNl + 1);
            }

            $pos = 0;

            while ($pos < $lastNl) {
                $nlPos = strpos($chunk, "\n", $pos);

                $date = substr($chunk, $nlPos - 25, 10);
                $pathStart = strpos($chunk, '/', $pos + 8);
                $path = substr($chunk, $pathStart, $nlPos - 26 - $pathStart);

                $key = $path . $date;

                if (isset($data[$key])) {
                    $data[$key]++;
                } else {
                    $data[$key] = 1;
                }

                $pos = $nlPos + 1;
            }
        }

        if ($tail !== '') {
            $len = strlen($tail);

            if ($len > 26) {
                $date = substr($tail, $len - 25, 10);
                $pathStart = strpos($tail, '/', 8);
                $path = substr($tail, $pathStart, $len - 26 - $pathStart);
                $key = $path . $date;

                if (isset($data[$key])) {
                    $data[$key]++;
                } else {
                    $data[$key] = 1;
                }
            }
        }

        fclose($handle);

        return $data;
    }
}
