<?php

namespace App\Support\Housekeeping;

use Carbon\Carbon;

/**
 * File retention primitives for housekeeping:files (2026-12-08). In V1 the server went down when logs
 * grew to ~100 GB; nothing on disk may grow without a bound.
 */
final class FileRetention
{
    /**
     * Cut $file down to its last $keepBytes when it is larger than $maxBytes. Done IN PLACE (truncate +
     * rewrite) so processes appending to it keep writing to the same file. Starts at a whole line.
     */
    public static function trimToTail(string $file, int $maxBytes, int $keepBytes): bool
    {
        clearstatcache(true, $file);
        if (! is_file($file) || filesize($file) <= $maxBytes) {
            return false;
        }
        $fh = @fopen($file, 'r+');
        if (! $fh) {
            return false;
        }
        flock($fh, LOCK_EX);
        clearstatcache(true, $file);
        $size = filesize($file);
        fseek($fh, max(0, $size - $keepBytes));
        $tail = (string) stream_get_contents($fh);
        $nl = strpos($tail, "\n");
        if ($nl !== false) {
            $tail = substr($tail, $nl + 1);
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, '[' . date('Y-m-d H:i:s') . '] housekeeping: file was ' . round($size / 1048576, 1)
            . " MB, kept the last " . round(strlen($tail) / 1048576, 1) . " MB\n" . $tail);
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return true;
    }

    /**
     * Delete files in $dir whose name matches $regex (a named group `date` = Y-m-d) once older than
     * $keepDays. With $keepMonths, the FIRST file of each month is kept that many months as well.
     *
     * @return string[] deleted paths
     */
    public static function pruneDated(string $dir, string $regex, int $keepDays, int $keepMonths = 0, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $files = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
            if (preg_match($regex, $name, $m) && isset($m['date'])) {
                try {
                    $files[] = ['path' => $dir . DIRECTORY_SEPARATOR . $name, 'date' => Carbon::parse($m['date'])->startOfDay(), 'name' => $name];
                } catch (\Throwable) {
                    // not a real date: leave it alone
                }
            }
        }
        usort($files, fn ($a, $b) => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);

        $dailyCutoff = $now->copy()->startOfDay()->subDays($keepDays);
        $monthlyCutoff = $now->copy()->startOfMonth()->subMonths($keepMonths);
        $firstOfMonth = [];
        $deleted = [];
        foreach ($files as $f) {
            $month = $f['date']->format('Y-m');
            $isFirst = ! isset($firstOfMonth[$month]);
            $firstOfMonth[$month] = true;

            if ($f['date']->gte($dailyCutoff)) {
                continue;
            }
            if ($keepMonths > 0 && $isFirst && $f['date']->gte($monthlyCutoff)) {
                continue;
            }
            if (@unlink($f['path'])) {
                $deleted[] = $f['path'];
            }
        }

        return $deleted;
    }

    /** @return array<string,int> path => bytes, for regular files directly in $dir matching $glob */
    public static function sizes(string $dir, string $glob = '*'): array
    {
        $out = [];
        foreach (glob(rtrim($dir, '/') . '/' . $glob) ?: [] as $path) {
            if (is_file($path)) {
                clearstatcache(true, $path);
                $out[$path] = (int) filesize($path);
            }
        }
        arsort($out);

        return $out;
    }
}
