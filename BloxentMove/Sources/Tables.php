<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

/** Our own tables: for shops nobody else reads, and what we give out ourselves. */
class Tables extends Source
{
    private const array EVERY = ['type', 'unit', 'count'];

    public const array SHAPE = [
        'currencies' => ['id', 'code', 'name', 'prefix', 'suffix', 'format'],
        'people' => ['id', 'email', 'first_name', 'last_name', 'password', 'company_name', 'phone', 'address', 'address2', 'city', 'state', 'zip', 'country', 'tax_id', 'created'],
        'groups' => ['id', 'name', 'description', 'parent', 'sort'],
        'products' => ['id', 'group', 'name', 'description', 'hidden', 'stock', 'quantity', 'sort'],
        'prices' => ['id', 'product', 'choice', 'name', ...self::EVERY, 'currency', 'price', 'setup'],
        'options' => ['id', 'name', 'key', 'type', 'hidden', 'sort', 'products'],
        'choices' => ['id', 'option', 'name', 'key', 'sort'],
        'coupons' => ['id', 'code', 'type', 'value', 'times', 'most', 'used', 'each', 'starts', 'ends', 'products', 'narrow'],
        'services' => ['id', 'person', 'product', 'label', ...self::EVERY, 'currency', 'price', 'net', 'quantity', 'state', 'ends', 'created', 'leaving', 'why'],
        'picks' => ['id', 'service', 'option', 'choice'],
        'bills' => ['id', 'number', 'person', 'currency', 'state', 'created', 'due', 'paid', 'total', 'tax', 'tax_name', 'tax_rate', 'tax_country'],
        'lines' => ['id', 'bill', 'text', 'price', 'quantity', 'service'],
        'payments' => ['id', 'bill', 'amount', 'fee', 'reference', 'at', 'refunded', 'credit'],
        'credits' => ['id', 'person', 'currency', 'amount'],
        'tickets' => ['id', 'person', 'subject', 'state', 'priority', 'department', 'service', 'created'],
        'messages' => ['id', 'ticket', 'team', 'name', 'text', 'at'],
    ];

    /** What lies inside of what: name in the row, table, column. */
    public const array INSIDE = ['products' => ['prices' => ['prices', 'product']], 'options' => ['choices' => ['choices', 'option']], 'services' => ['picks' => ['picks', 'service']], 'bills' => ['lines' => ['lines', 'bill'], 'payments' => ['payments', 'bill']], 'tickets' => ['messages' => ['messages', 'ticket']]];

    public static function title(): string
    {
        return 'tables';
    }

    public function needs(): array
    {
        return [];
    }

    public function more(): array
    {
        return array_keys(self::SHAPE);
    }

    public function fromTables(): bool
    {
        return true;
    }

    public function columns(string $table): array
    {
        return self::SHAPE[$table] ?? [];
    }

    public function finds(): array
    {
        return ['prices' => ['product', 'choice'], 'choices' => ['option'], 'picks' => ['service'], 'lines' => ['bill'], 'payments' => ['bill'], 'messages' => ['ticket']];
    }

    protected function parts(string $kind): array
    {
        return $this->has($kind) ? [[$this->table($kind), fn (array $rows): array => $this->rows($kind, $rows)]] : [];
    }

    private function rows(string $kind, array $rows): array
    {
        $ids = array_column($rows, 'id');
        $inside = array_map(fn (array $is): array => $this->of_($is[0], $is[1], $ids), self::INSIDE[$kind] ?? []);
        $prices = $kind === 'options' ? $this->of_('prices', 'choice', array_column(array_merge(...array_values($inside['choices']) ?: [[]]), 'id')) : [];

        return array_map(function (array $r) use ($kind, $inside, $prices): array {
            $r += array_fill_keys(self::SHAPE[$kind], null);
            foreach ($inside as $name => $all) {
                $r[$name] = array_map(fn (array $one): array => $this->clean($one + array_fill_keys(self::SHAPE[self::INSIDE[$kind][$name][0]], null)), $all[(string) $r['id']] ?? []);
            }
            foreach ($kind === 'options' ? array_keys($r['choices']) : [] as $at) {
                $r['choices'][$at]['prices'] = array_map(fn (array $one): array => $this->clean($one + array_fill_keys(self::SHAPE['prices'], null)), $prices[(string) $r['choices'][$at]['id']] ?? []);
            }
            isset(self::SHAPE[$kind]) && in_array($kind, ['options', 'coupons'], true) && $r['products'] = array_values(array_filter(array_map(trim(...), explode('|', (string) $r['products'])), fn (string $one): bool => $one !== ''));
            $kind === 'coupons' && $r['narrow'] = self::on($r['narrow']) || $r['products'] !== [];

            return $this->clean($r);
        }, $rows);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function clean(array $r): array
    {
        foreach (['created', 'due', 'paid', 'starts', 'ends', 'at'] as $one) {
            array_key_exists($one, $r) && $r[$one] = self::day($r[$one]);
        }
        foreach (['hidden', 'net', 'team', 'credit'] as $one) {
            array_key_exists($one, $r) && $r[$one] = self::on($r[$one]);
        }
        foreach (['price', 'setup', 'amount', 'fee', 'refunded', 'value', 'tax', 'tax_rate'] as $one) {
            array_key_exists($one, $r) && $r[$one] = (float) $r[$one];
        }
        array_key_exists('total', $r) && $r['total'] = is_numeric($r['total']) ? (float) $r['total'] : null;
        array_key_exists('stock', $r) && $r['stock'] = is_numeric($r['stock']) ? (int) $r['stock'] : null;
        array_key_exists('unit', $r) && $r = (in_array($r['unit'], ['day', 'week', 'month', 'year'], true) ? self::every(max(1, (int) $r['count']), $r['unit']) : ['type' => $r['type'] === 'free' ? 'free' : 'once', 'unit' => null, 'count' => null]) + $r;

        return $r;
    }
}
