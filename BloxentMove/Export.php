<?php

namespace Paymenter\Extensions\Others\BloxentMove;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\BloxentMove\Sources\Paymenter;
use Paymenter\Extensions\Others\BloxentMove\Sources\Source;
use Paymenter\Extensions\Others\BloxentMove\Sources\Tables;
use ZipArchive;

/** Everything of this shop as tables, for any program, and for a move into another Paymenter. */
class Export
{
    /** @param list<string> $kinds @return string the path of a zip */
    public static function make(array $kinds, bool $passwords): string
    {
        $source = new Paymenter(DB::connection());
        $folder = Files::folder().'/out-'.bin2hex(random_bytes(8));
        mkdir($folder, 0700);
        [$files, $ids] = [[], []];
        $write = function (string $table, array $row) use ($folder, &$files, &$ids): void {
            if (! isset($files[$table])) {
                $files[$table] = fopen("$folder/$table.csv", 'wb');
                fwrite($files[$table], "\xEF\xBB\xBF");
                fputcsv($files[$table], Tables::SHAPE[$table], ',', '"', '', "\r\n");
            }
            $row['id'] ??= $ids[$table] = ($ids[$table] ?? 0) + 1;
            fputcsv($files[$table], array_map(fn (string $column): string => self::cell($row[$column] ?? null), Tables::SHAPE[$table]), ',', '"', '', "\r\n");
        };
        try {
            foreach (array_intersect(array_keys(Source::KINDS), $kinds) as $kind) {
                for ($at = 0; $rows = $source->read($kind, $at, 200); $at += 200) {
                    foreach ($rows as $row) {
                        $passwords || $kind !== 'people' || $row['password'] = null;
                        $write($kind, $row);
                        foreach (Tables::INSIDE[$kind] ?? [] as $name => [$table, $of]) {
                            foreach ($row[$name] ?? [] as $one) {
                                $write($table, [$of => $row['id']] + $one);
                                foreach ($table === 'choices' ? $one['prices'] : [] as $price) {
                                    $write('prices', ['choice' => $one['id']] + $price);
                                }
                            }
                        }
                    }
                }
            }
            $zip = new ZipArchive;
            $zip->open("$folder.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($files as $table => $file) {
                fclose($file);
                $zip->addFile("$folder/$table.csv", "$table.csv");
            }
            $files || throw new Refused('There is nothing to take out.');
            $zip->close();

            return "$folder.zip";
        } finally {
            array_map(unlink(...), glob("$folder/*.csv") ?: []);
            @rmdir($folder);
        }
    }

    /** Empty tables with their names, to fill in by hand. */
    public static function empty(): string
    {
        $file = Files::folder().'/out-'.bin2hex(random_bytes(8)).'.zip';
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (Tables::SHAPE as $table => $columns) {
            $zip->addFromString("$table.csv", "\xEF\xBB\xBF".implode(',', $columns)."\r\n");
        }
        $zip->close();

        return $file;
    }

    private static function cell(mixed $is): string
    {
        $is = is_bool($is) ? ($is ? '1' : '0') : (is_array($is) ? implode('|', $is) : (string) $is);

        // A table program would read these as a formula.
        return ! is_numeric($is) && preg_match('/^[=+\-@\t\r]/', $is) ? "'$is" : $is;
    }
}
