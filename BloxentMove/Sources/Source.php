<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Others\BloxentMove\Files;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;
use Paymenter\Extensions\Others\BloxentMove\Refused;
use Throwable;

/** One kind of old shop. It only reads, and says everything in the same words, whatever shop it is. */
abstract class Source
{
    /** What moves, in this order: later things point to earlier ones. */
    public const array KINDS = ['currencies' => 'Currencies', 'people' => 'Customers', 'groups' => 'Categories', 'products' => 'Products', 'options' => 'Options', 'coupons' => 'Coupons', 'services' => 'Services', 'bills' => 'Bills', 'credits' => 'Credit', 'tickets' => 'Tickets'];

    public const array ALL = ['whmcs' => Whmcs::class, 'blesta' => Blesta::class, 'fossbilling' => Fossbilling::class, 'paymenter' => Paymenter::class, 'tables' => Tables::class];

    /** @var array<string, array<string, true>> */
    private array $has = [];

    /** @var array<string, int> */
    private array $sizes = [];

    final public function __construct(protected ?Connection $db = null)
    {
        $this->ready();
    }

    public static function make(string $source, ?Connection $db = null): self
    {
        return new (self::ALL[$source] ?? throw new Refused('There is no such shop.'))($db);
    }

    public static function of(Run $run): self
    {
        $is = self::make($run->source, Files::open($run));
        $is->check();

        return $is;
    }

    abstract public static function title(): string;

    /** Tables and the columns that must be there. @return array<string, list<string>> */
    abstract public function needs(): array;

    /** More tables that are read when they are there. @return list<string> */
    abstract public function more(): array;

    /** Columns rows are looked up by, for the small database of a file. @return array<string, list<string>> */
    abstract public function finds(): array;

    /** For each kind: queries and how one page of their rows is told in our words. @return list<array{Builder, callable}> */
    abstract protected function parts(string $kind): array;

    /** Something true for the whole old shop that the person should know. @return list<string> */
    public function hints(): array
    {
        return [];
    }

    protected function ready(): void {}

    public function fromTables(): bool
    {
        return false;
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return [];
    }

    /** @return list<string> */
    public function tables(): array
    {
        return [...array_keys($this->needs()), ...$this->more()];
    }

    public function check(): void
    {
        foreach ($this->needs() as $table => $columns) {
            $this->has($table) || throw new Refused('This is not '.static::title().": the table $table is missing.");
            foreach ($columns as $one) {
                $this->has($table, $one) || throw new Refused('This version of '.static::title()." is not known: $table has no column $one.");
            }
        }
    }

    public function has(string $table, ?string $column = null): bool
    {
        if (! isset($this->has[$table])) {
            try {
                $this->has[$table] = array_fill_keys($this->db->getSchemaBuilder()->getColumnListing($table), true);
            } catch (Throwable) {
                $this->has[$table] = [];
            }
        }

        return $column === null ? $this->has[$table] !== [] : isset($this->has[$table][$column]);
    }

    public function size(string $kind): int
    {
        return $this->sizes[$kind] ??= array_sum(array_map(fn (array $part): int => (clone $part[0])->count(), $this->parts($kind)));
    }

    /** @return list<array<string, mixed>> */
    public function read(string $kind, int $from, int $many): array
    {
        $all = [];
        foreach ($this->parts($kind) as $at => [$query, $tell]) {
            $size = $this->sizes["$kind-$at"] ??= (clone $query)->count();
            if ($from >= $size) {
                $from -= $size;

                continue;
            }
            $rows = $this->order($query, $query->from)->offset($from)->limit($many - count($all))->get()->map(fn ($row): array => (array) $row)->all();
            array_push($all, ...$tell($rows));
            $from = 0;
            if (count($all) >= $many) {
                break;
            }
        }

        return $all;
    }

    protected function table(string $table): Builder
    {
        return $this->db->table($table);
    }

    /** In the order they were made. In files every field is a text, so 10 would come before 9. */
    private function order(Builder $ask, string $table): Builder
    {
        if (! $this->has($table, 'id')) {
            return $ask;
        }

        return $this->db->getDriverName() === 'sqlite' ? $ask->orderByRaw('id + 0')->orderBy('id') : $ask->orderBy('id');
    }

    /** Rows that belong to these, in groups. @return array<string, list<array<string, mixed>>> */
    protected function of_(string $table, string $column, array $ids, ?callable $more = null): array
    {
        $all = [];
        if ($ids && $this->has($table)) {
            $ask = $this->order($this->table($table)->whereIn($column, array_values(array_unique(array_map(strval(...), $ids)))), $table);
            $more && $more($ask);
            foreach ($ask->get() as $row) {
                $all[(string) $row->{$column}][] = (array) $row;
            }
        }

        return $all;
    }

    /** One row for each of these. @return array<string, array<string, mixed>> */
    protected function one(string $table, array $ids, string $column = 'id'): array
    {
        return array_map(fn (array $rows): array => $rows[0], $this->of_($table, $column, $ids));
    }

    protected static function on(mixed $is): bool
    {
        return in_array(strtolower(trim((string) $is)), ['1', 'on', 'yes', 'true'], true);
    }

    /** A time, or nothing. Old shops write 0000-00-00 for nothing. */
    protected static function day(mixed $is): ?string
    {
        $is = trim((string) $is);
        if ($is === '' || str_starts_with($is, '0000') || str_starts_with($is, '-')) {
            return null;
        }
        try {
            $at = Carbon::parse($is);
        } catch (Throwable) {
            return null;
        }

        return $at->year < 1971 || $at->year > 2037 ? null : $at->toDateTimeString();
    }

    /** @return array{type: string, unit: ?string, count: ?int} */
    protected static function every(?int $count = null, ?string $unit = null): array
    {
        return $unit === null || ! $count ? ['type' => 'once', 'unit' => null, 'count' => null] : ['type' => 'again', 'unit' => $unit, 'count' => $count];
    }
}
