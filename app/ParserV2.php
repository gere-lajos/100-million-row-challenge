<?php

namespace App;

final class ParserV2
{
    private const int NUM_WORKERS = 2;
    private const int BUFFER_SIZE = 4_194_304;
    private const int DATE_LENGTH = 10;
    private const int SUFFIX_LENGTH = 25;
    private const int PATH_SUFFIX_LENGTH = 26;
    private const int LINE_PREFIX_MIN = 8;

    public function parse(string $inputPath, string $outputPath): void
    {
        $boundaries = $this->calculateChunkBoundaries($inputPath);
        $this->forkWorkers($inputPath, $boundaries);
        $merged = $this->mergeWorkerResults();
        $result = $this->buildGroupedResult($merged);

        file_put_contents($outputPath, json_encode($result, JSON_PRETTY_PRINT));
    }

    private function calculateChunkBoundaries(string $inputPath): array
    {
        $fileSize = filesize($inputPath);
        $boundaries = [0];
        $handle = fopen($inputPath, 'r');

        for ($i = 1; $i < self::NUM_WORKERS; $i++) {
            fseek($handle, (int) ($fileSize * $i / self::NUM_WORKERS));
            fgets($handle);
            $boundaries[] = ftell($handle);
        }

        $boundaries[] = $fileSize;
        fclose($handle);

        return $boundaries;
    }

    private function forkWorkers(string $inputPath, array $boundaries): void
    {
        $children = [];

        for ($i = 0; $i < self::NUM_WORKERS; $i++) {
            $pid = pcntl_fork();

            if ($pid === 0) {
                $data = $this->parseRange($inputPath, $boundaries[$i], $boundaries[$i + 1]);
                file_put_contents($this->workerFilePath($i), serialize($data));
                exit(0);
            }

            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
    }

    private function mergeWorkerResults(): array
    {
        $merged = [];

        for ($i = 0; $i < self::NUM_WORKERS; $i++) {
            $file = $this->workerFilePath($i);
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

        return $merged;
    }

    private function buildGroupedResult(array $merged): array
    {
        $result = [];

        foreach ($merged as $key => $count) {
            $path = substr($key, 0, -self::DATE_LENGTH);
            $date = substr($key, -self::DATE_LENGTH);
            $result[$path][$date] = $count;
        }

        foreach ($result as &$dates) {
            ksort($dates);
        }

        unset($dates);

        return $result;
    }

    private function workerFilePath(int $index): string
    {
        return sys_get_temp_dir() . "/p100m_$index.dat";
    }

    private function parseRange(string $inputPath, int $start, int $end): array
    {
        $data = [];
        $handle = fopen($inputPath, 'r');
        fseek($handle, $start);
        $remaining = $end - $start;
        $tail = '';

        while ($remaining > 0) {
            $chunk = fread($handle, min(self::BUFFER_SIZE, $remaining));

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

                $date = substr($chunk, $nlPos - self::SUFFIX_LENGTH, self::DATE_LENGTH);
                $pathStart = strpos($chunk, '/', $pos + self::LINE_PREFIX_MIN);
                $path = substr($chunk, $pathStart, $nlPos - self::PATH_SUFFIX_LENGTH - $pathStart);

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

            if ($len > self::PATH_SUFFIX_LENGTH) {
                $date = substr($tail, $len - self::SUFFIX_LENGTH, self::DATE_LENGTH);
                $pathStart = strpos($tail, '/', self::LINE_PREFIX_MIN);
                $path = substr($tail, $pathStart, $len - self::PATH_SUFFIX_LENGTH - $pathStart);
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
