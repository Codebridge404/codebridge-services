<?php

namespace App\Support;

class SafeCsv
{
    public static function write($stream, array $cells): void
    {
        $safe = array_map(function ($cell) {
            if (is_string($cell) && ! is_numeric($cell)
                && preg_match('/^(?:[\t\r\n]|[\x00-\x20]*[=+\-@])/D', $cell)) {
                return "'".$cell;
            }

            return $cell;
        }, $cells);

        fputcsv($stream, $safe, escape: '');
    }
}
