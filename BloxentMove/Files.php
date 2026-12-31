<?php

namespace Paymenter\Extensions\Others\BloxentMove;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;
use Paymenter\Extensions\Others\BloxentMove\Sources\Source;
use PDO;
use Throwable;

/** Where the old shop is read from: its database, a dump of it, or tables. Files become a small database of their own, so everything is read the same way. */
class Files
{
    public static function folder(): string
    {
        $folder = storage_path('app/bxmove');
        is_dir($folder) || mkdir($folder, 0700, true);

        return $folder;
    }

    /** Files somebody put beside the shop because they are too big for a browser. @return array<string, string> */
    public static function waiting(): array
    {
        $all = [];
        foreach (glob(self::folder().'/*') ?: [] as $file) {
            if (is_file($file) && ! is_link($file) && preg_match('/^(?!out-|up-).*\.(sql|sql\.gz|zip)$/i', basename($file))) {
                $all[basename($file)] = basename($file).' ('.max(1, (int) round(filesize($file) / 1048576)).' MB)';
            }
        }

        return $all;
    }

    private static function store(Run $run): string
    {
        return self::folder()."/run-$run->id.sqlite";
    }

    public static function forget(Run $run): void
    {
        DB::purge("bxmove-$run->id");
        @unlink(self::store($run));
    }

    /** Nothing of somebody else's customers stays lying around when a move was broken off. */
    public static function sweep(): void
    {
        $runs = Run::pluck('id')->flip();
        foreach (preg_grep('/\/(out|up|run)-[^\/]+$/', glob(self::folder().'/*') ?: []) as $file) {
            $old = filemtime($file) < time() - 3600;
            $mine = preg_match('/^run-(\d+)\.sqlite/', basename($file), $is) && $runs->has((int) $is[1]);
            if (is_file($file)) {
                $old && ! $mine && @unlink($file);
            } elseif ($old && is_dir($file) && ! is_link($file) && glob("$file/*") === []) {
                @rmdir($file);
            }
        }
    }

    /** The old shop, only for reading. */
    public static function open(Run $run): Connection
    {
        $name = "bxmove-$run->id";
        $is = $run->access ?? throw new Refused('The way to the old shop is forgotten. Begin a new move.');
        if (($is['way'] ?? '') === 'file') {
            is_file(self::store($run)) || throw new Refused('The file of the old shop is not there any more. Begin a new move.');
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => self::store($run), 'prefix' => '', 'foreign_key_constraints' => false]]);
        } else {
            config(["database.connections.$name" => ['driver' => 'mysql', 'host' => $is['host'], 'port' => (int) ($is['port'] ?: 3306), 'database' => $is['database'], 'username' => $is['user'], 'password' => $is['password'] ?? '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => false,
                'options' => [PDO::ATTR_TIMEOUT => 8]]]);
        }
        try {
            $db = DB::connection($name);
            $db->getPdo();
            ($is['way'] ?? '') === 'file' ? $db->statement('PRAGMA query_only = ON') : $db->statement('SET SESSION TRANSACTION READ ONLY');

            return $db;
        } catch (Throwable $e) {
            DB::purge($name);
            $said = $e->getMessage();
            throw new Refused(match (true) {
                str_contains($said, '[1045]') => 'The database does not take this name and password.',
                str_contains($said, '[1044]'), str_contains($said, '[1049]') => 'There is no database with this name, or this user may not read it.',
                str_contains($said, 'getaddrinfo') => 'There is no server with this address.',
                default => 'The database does not answer. Many hosts only let their own server in. Then take a dump instead.',
            });
        }
    }

    /** Reads an uploaded or waiting file into a small database. */
    public static function take(Run $run, string $file, Source $source): void
    {
        self::forget($run);
        $to = self::store($run);
        $db = new PDO("sqlite:$to", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        chmod($to, 0600);
        $db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF');
        $db->beginTransaction();
        try {
            $all = preg_match('/\.zip$/i', $file) ? self::zip($db, $file, $source) : self::dump($db, $file, $source->tables());
            $db->commit();
            foreach ($source->finds() as $table => $columns) {
                foreach (isset($all[$table]) ? array_intersect($columns, $all[$table]) : [] as $column) {
                    $db->exec('CREATE INDEX '.self::name("i_{$table}_$column").' ON '.self::name($table).' ('.self::name($column).')');
                }
            }
        } catch (Throwable $e) {
            $db = null;
            self::forget($run);
            throw $e instanceof Refused ? $e : new Refused('This file cannot be read. Is it a whole dump, made with mysqldump or phpMyAdmin?');
        }
        $all || throw new Refused('There is nothing of the old shop in this file.');
    }

    private static function name(string $is): string
    {
        return '"'.str_replace('"', '""', $is).'"';
    }

    /** @param list<string> $columns */
    private static function table(PDO $db, string $table, array $columns): void
    {
        $db->exec('DROP TABLE IF EXISTS '.self::name($table));
        $db->exec('CREATE TABLE '.self::name($table).' ('.implode(', ', array_map(fn (string $one): string => self::name($one).' TEXT', $columns)).')');
    }

    /** Our own tables, one CSV for each. @return array<string, list<string>> */
    private static function zip(PDO $db, string $file, Source $source): array
    {
        $source->fromTables() || throw new Refused('For this shop a dump is needed: a file that ends in .sql or .sql.gz.');
        $zip = new \ZipArchive;
        $zip->open($file) === true || throw new Refused('This is not a zip file.');
        $all = [];
        foreach ($source->tables() as $table) {
            $at = $zip->locateName("$table.csv", \ZipArchive::FL_NOCASE | \ZipArchive::FL_NODIR);
            if ($at === false) {
                continue;
            }
            $in = $zip->getStream($zip->getNameIndex($at));
            $first = (string) fgets($in);
            $first = str_starts_with($first, "\xEF\xBB\xBF") ? substr($first, 3) : $first;
            $by = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $columns = array_map(fn ($one): string => strtolower(trim((string) $one)), str_getcsv(rtrim($first, "\r\n"), $by, '"', ''));
            $known = $source->columns($table);
            if ($unknown = array_diff($columns, $known, [''])) {
                throw new Refused("$table.csv: there is no column \"".mb_substr((string) reset($unknown), 0, 40).'". Possible are '.implode(', ', $known).'.');
            }
            in_array('id', $columns, true) || throw new Refused("$table.csv needs a column \"id\".");
            count(array_unique($columns)) === count($columns) || throw new Refused("$table.csv has a column twice.");
            self::table($db, $table, $columns);
            $put = $db->prepare('INSERT INTO '.self::name($table).' VALUES ('.implode(',', array_fill(0, count($columns), '?')).')');
            for ($line = 2; ($row = fgetcsv($in, null, $by, '"', '')) !== false; $line++) {
                if ($row === [null]) {
                    continue;
                }
                count($row) === count($columns) || throw new Refused("$table.csv, line $line: ".count($row).' fields instead of '.count($columns).'.');
                foreach ($row as $value) {
                    mb_check_encoding((string) $value, 'UTF-8') || throw new Refused("$table.csv, line $line: save the file as UTF-8, please.");
                }
                // Table programs put this sign before formulas, and our own export does too.
                $put->execute(array_map(fn ($one) => $one === '' ? null : preg_replace("/^'(?=[=+\\-@\\t\\r])/", '', (string) $one), $row));
            }
            fclose($in);
            $all[$table] = $columns;
        }

        return $all;
    }

    /** Only the tables that are needed, statement by statement, without holding the file in memory. @return array<string, list<string>> */
    private static function dump(PDO $db, string $file, array $wanted): array
    {
        $in = str_ends_with(strtolower($file), '.gz') ? gzopen($file, 'rb') : fopen($file, 'rb');
        $in || throw new Refused('This file cannot be opened.');
        $all = [];
        foreach (self::statements($in, $wanted) as $one) {
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:`[^`]+`\.)?`?(\w+)`?\s*\(/i', $one, $is) && in_array($is[1], $wanted, true)) {
                preg_match_all('/^\s*`(\w+)`\s+\w/m', substr($one, strlen($is[0])), $columns);
                $columns[1] || throw new Refused("The table $is[1] in this file cannot be read.");
                self::table($db, $is[1], $all[$is[1]] = $columns[1]);
            } elseif (preg_match('/^(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO\s+(?:`[^`]+`\.)?`?(\w+)`?\s*(?:\(([^)]*)\))?\s*VALUES?\s*/i', $one, $is) && isset($all[$is[1]])) {
                $columns = trim($is[2] ?? '') === '' ? $all[$is[1]] : array_map(fn (string $c): string => trim($c, " `\n\r\t"), explode(',', $is[2]));
                array_diff($columns, $all[$is[1]]) && throw new Refused("The table $is[1] in this file cannot be read.");
                $put = $db->prepare('INSERT INTO '.self::name($is[1]).' ('.implode(',', array_map(self::name(...), $columns)).') VALUES ('.implode(',', array_fill(0, count($columns), '?')).')');
                foreach (self::rows($one, strlen($is[0])) as $row) {
                    count($row) === count($columns) || throw new Refused("The table $is[1] in this file cannot be read.");
                    $put->execute($row);
                }
            }
        }

        return $all;
    }

    /** @param resource $in @param list<string> $wanted @return \Generator<string> */
    private static function statements($in, array $wanted): \Generator
    {
        $now = '';
        $quote = null;
        $keep = false;
        while (($line = fgets($in)) !== false) {
            if ($now === '' && $quote === null) {
                $begin = ltrim($line);
                if ($begin === '' || str_starts_with($begin, '--') || str_starts_with($begin, '#')) {
                    continue;
                }
                // Others are only followed to their end, they are never kept.
                $keep = (bool) preg_match('/^(?:CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|INSERT(?:\s+IGNORE)?\s+INTO\s+|REPLACE\s+INTO\s+)(?:`[^`]+`\.)?`?(\w+)/i', $begin, $is) && in_array($is[1], $wanted, true);
                $line = $begin;
            }
            // Is the end of this line inside a text?
            for ($at = 0, $end = strlen($line); $at < $end;) {
                if ($quote === null) {
                    $at += strcspn($line, "'\"`", $at);
                    if ($at < $end) {
                        $quote = $line[$at++];
                    }
                } else {
                    $at += strcspn($line, $quote === '`' ? '`' : "\\$quote", $at);
                    if ($at < $end) {
                        $line[$at] === '\\' ? $at += 2 : [$quote, $at] = [null, $at + 1];
                    }
                }
            }
            $now = $keep ? $now.$line : ' ';
            if ($quote === null && str_ends_with(rtrim($line), ';')) {
                if ($keep) {
                    yield $now;
                }
                $now = '';
            }
        }
        if ($quote !== null || ($keep && trim($now) !== '')) {
            throw new Refused('The file ends in the middle. Is the dump whole?');
        }
    }

    /** The rows behind VALUES. @return \Generator<list<string|null>> */
    private static function rows(string $in, int $at): \Generator
    {
        $end = strlen($in);
        while ($at < $end) {
            $at += strspn($in, " \t\r\n,", $at);
            if ($at >= $end || $in[$at] !== '(') {
                return;
            }
            $at++;
            $row = [];
            while (true) {
                $at += strspn($in, " \t\r\n", $at);
                $at < $end || throw new Refused('The file ends in the middle. Is the dump whole?');
                preg_match('/_binary\s+/iA', $in, $m, 0, $at) && $at += strlen($m[0]);
                if ($in[$at] === "'" || $in[$at] === '"') {
                    $quote = $in[$at++];
                    $text = '';
                    while (true) {
                        $more = strcspn($in, "\\$quote", $at);
                        $text .= substr($in, $at, $more);
                        $at += $more;
                        $at < $end || throw new Refused('The file ends in the middle. Is the dump whole?');
                        if ($in[$at] === '\\') {
                            $sign = $in[$at + 1] ?? '';
                            $text .= match ($sign) {
                                'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'b' => "\x08", 'Z' => "\x1a", default => $sign
                            };
                            $at += 2;
                        } elseif (($in[$at + 1] ?? '') === $quote) {
                            $text .= $quote;
                            $at += 2;
                        } else {
                            $at++;
                            break;
                        }
                    }
                    $row[] = $text;
                } else {
                    $more = strcspn($in, ",)", $at);
                    $word = trim(substr($in, $at, $more));
                    $at += $more;
                    $row[] = strcasecmp($word, 'NULL') === 0 ? null : (preg_match('/^0x([0-9a-f]*)$/i', $word, $m) && strlen($m[1]) % 2 === 0 ? hex2bin($m[1]) : $word);
                }
                $at += strspn($in, " \t\r\n", $at);
                $sign = $in[$at++] ?? throw new Refused('The file ends in the middle. Is the dump whole?');
                if ($sign === ')') {
                    break;
                }
                $sign === ',' || throw new Refused('This file cannot be read. Make the dump with mysqldump or phpMyAdmin.');
            }
            yield $row;
        }
    }
}
