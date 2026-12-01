<?php

namespace App;

final class ParserV3_backup
{
    private const int BUFFER_SIZE = 131_072;
    private const int DATE_LENGTH = 10;
    private const int DOMAIN_LENGTH = 19;
    private const int OVERHEAD_LENGTH = 34;
    private const int MIN_LINE_LENGTH = 35;

    public function parse(string $inputPath, string $outputPath): void
    {
        $fileSize = filesize($inputPath);

        $handle = fopen($inputPath, 'r');
        fseek($handle, $fileSize >> 1);
        fgets($handle);
        $splitPoint = ftell($handle);
        fclose($handle);

        $useIgbinary = function_exists('igbinary_serialize');
        $shmDir = is_dir('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $workerFile = $shmDir . '/p100m_0.dat';
        $pid = pcntl_fork();

        if ($pid === 0) {
            $data = $this->parseRange($inputPath, $splitPoint, $fileSize);
            file_put_contents($workerFile, $useIgbinary ? igbinary_serialize($data) : serialize($data));
            exit(0);
        }

        $merged = $this->parseRange($inputPath, 0, $splitPoint);

        pcntl_waitpid($pid, $status);

        $raw = file_get_contents($workerFile);
        $childData = $useIgbinary ? igbinary_unserialize($raw) : unserialize($raw);
        unlink($workerFile);

        foreach ($childData as $key => $count) {
            if (isset($merged[$key])) {
                $merged[$key] += $count;
            } else {
                $merged[$key] = $count;
            }
        }

        $result = [];

        foreach ($merged as $key => $count) {
            $path = substr($key, 0, -(self::DATE_LENGTH + 1));
            $date = substr($key, -self::DATE_LENGTH);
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
        $handle = fopen($inputPath, 'rb');
        stream_set_read_buffer($handle, 0);
        fseek($handle, $start);
        $remaining = $end - $start;
        $tail = '';

        while ($remaining > 0) {
            $chunk = fread($handle, $remaining > self::BUFFER_SIZE ? self::BUFFER_SIZE : $remaining);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $remaining -= strlen($chunk);
            $pos = 0;
            $batchKeys = [];

            if ($tail !== '') {
                $firstNl = strpos($chunk, "\n");

                if ($firstNl === false) {
                    $tail .= $chunk;
                    continue;
                }

                $line = $tail . substr($chunk, 0, $firstNl);
                $tail = '';
                $lineLen = strlen($line);

                if ($lineLen > self::MIN_LINE_LENGTH) {
                    $batchKeys[] = substr($line, self::DOMAIN_LENGTH, $lineLen - self::OVERHEAD_LENGTH);
                }

                $pos = $firstNl + 1;
            }

            $lastNl = strrpos($chunk, "\n");

            if ($lastNl === false || $lastNl < $pos) {
                $tail = ($pos === 0) ? $chunk : substr($chunk, $pos);
                continue;
            }

            if ($lastNl < strlen($chunk) - 1) {
                $tail = substr($chunk, $lastNl + 1);
            }

            while ($pos < $lastNl) {
                $nlPos = strpos($chunk, "\n", $pos);
                $batchKeys[] = substr($chunk, $pos + self::DOMAIN_LENGTH, $nlPos - $pos - self::OVERHEAD_LENGTH);
                $pos = $nlPos + 1;
            }

            $counts = array_count_values($batchKeys);

            foreach ($counts as $key => $count) {
                if (isset($data[$key])) {
                    $data[$key] += $count;
                } else {
                    $data[$key] = $count;
                }
            }
        }

        if ($tail !== '') {
            $len = strlen($tail);

            if ($len > self::MIN_LINE_LENGTH) {
                $key = substr($tail, self::DOMAIN_LENGTH, $len - self::OVERHEAD_LENGTH);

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
