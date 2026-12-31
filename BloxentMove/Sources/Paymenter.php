<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

use App\Models\Category;
use App\Models\ConfigOption;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;

/** Another Paymenter, or this one when tables are taken out. */
class Paymenter extends Source
{
    public static function title(): string
    {
        return 'Paymenter';
    }

    public function needs(): array
    {
        return ['users' => ['id', 'email', 'first_name', 'last_name', 'password'], 'properties' => ['key', 'value', 'model_type', 'model_id'], 'currencies' => ['code', 'format'], 'categories' => ['id', 'name'], 'products' => ['id', 'category_id', 'name'], 'plans' => ['id', 'priceable_type', 'priceable_id', 'type', 'billing_period', 'billing_unit'], 'prices' => ['plan_id', 'currency_code', 'price', 'setup_fee'],
            'services' => ['id', 'user_id', 'product_id', 'plan_id', 'status', 'price', 'expires_at', 'currency_code'], 'invoices' => ['id', 'user_id', 'status', 'currency_code', 'due_at'], 'invoice_items' => ['id', 'invoice_id', 'price', 'quantity', 'reference_type', 'reference_id'], 'invoice_transactions' => ['id', 'invoice_id', 'amount']];
    }

    public function more(): array
    {
        return ['credits', 'coupons', 'coupon_products', 'config_options', 'config_option_products', 'service_configs', 'service_cancellations', 'invoice_snapshots', 'tickets', 'ticket_messages'];
    }

    public function finds(): array
    {
        return ['users' => ['id'], 'properties' => ['model_id'], 'plans' => ['id', 'priceable_id'], 'prices' => ['plan_id'], 'invoice_items' => ['invoice_id'], 'invoice_transactions' => ['invoice_id'], 'invoice_snapshots' => ['invoice_id'], 'ticket_messages' => ['ticket_id'], 'service_configs' => ['configurable_id'], 'service_cancellations' => ['service_id'], 'config_options' => ['parent_id'], 'config_option_products' => ['config_option_id'], 'coupon_products' => ['coupon_id']];
    }

    /** @return array{type: string, unit: ?string, count: ?int} */
    private static function plan(array $p): array
    {
        return match ($p['type'] ?? '') { 'free' => ['type' => 'free', 'unit' => null, 'count' => null], 'recurring' => self::every((int) $p['billing_period'], $p['billing_unit']), default => self::every() };
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function prices(string $model, array $ids): array
    {
        $plans = $this->of_('plans', 'priceable_id', $ids, fn ($q) => $q->where('priceable_type', $model));
        $prices = $this->of_('prices', 'plan_id', array_column(array_merge(...array_values($plans) ?: [[]]), 'id'));

        return array_map(function (array $all) use ($prices): array {
            $out = [];
            foreach ($all as $p) {
                foreach ($prices[(string) $p['id']] ?? ($p['type'] === 'free' ? [[]] : []) as $one) {
                    $out[] = self::plan($p) + ['name' => $p['name'] ?? '', 'currency' => $one['currency_code'] ?? null, 'price' => (float) ($one['price'] ?? 0), 'setup' => (float) ($one['setup_fee'] ?? 0)];
                }
            }

            return $out;
        }, $plans);
    }

    protected function parts(string $kind): array
    {
        return match ($kind) {
            'currencies' => [[$this->table('currencies'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['code'], 'code' => $r['code'], 'name' => $r['name'] ?? $r['code'], 'prefix' => $r['prefix'], 'suffix' => $r['suffix'], 'format' => $r['format']], $rows)]],
            'people' => [[$this->table('users'), $this->people(...)]],
            // A category stands behind the one it lies in.
            'groups' => [[$this->table('categories')->whereNull('parent_id'), $this->groups(...)], [$this->table('categories')->whereNotNull('parent_id'), $this->groups(...)]],
            'products' => [[$this->table('products'), $this->products(...)]],
            'options' => $this->has('config_options') && $this->has('config_option_products') ? [[$this->table('config_options')->whereNull('parent_id'), $this->options(...)]] : [],
            'coupons' => $this->has('coupons') ? [[$this->table('coupons'), $this->coupons(...)]] : [],
            'services' => [[$this->table('services'), $this->services(...)]],
            'bills' => [[$this->table('invoices'), $this->bills(...)]],
            'credits' => $this->has('credits') ? [[$this->table('credits')->whereRaw('amount + 0 > 0'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['user_id'], 'currency' => $r['currency_code'], 'amount' => (float) $r['amount']], $rows)]] : [],
            'tickets' => $this->has('tickets') && $this->has('ticket_messages') ? [[$this->table('tickets'), $this->tickets(...)]] : [],
            default => [],
        };
    }

    private function people(array $rows): array
    {
        $more = $this->of_('properties', 'model_id', array_column($rows, 'id'), fn ($q) => $q->where('model_type', User::class));

        return array_map(function (array $r) use ($more): array {
            $is = array_column($more[(string) $r['id']] ?? [], 'value', 'key');

            return ['id' => $r['id'], 'email' => $r['email'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'password' => $r['password'], 'created' => self::day($r['created_at'] ?? null)] + array_map(fn (string $key): string => (string) ($is[$key] ?? ''), ['company_name' => 'company_name', 'phone' => 'phone', 'address' => 'address', 'address2' => 'address2', 'city' => 'city', 'state' => 'state', 'zip' => 'zip', 'country' => 'country', 'tax_id' => 'tax_id']);
        }, $rows);
    }

    private function groups(array $rows): array
    {
        return array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['name'], 'description' => $r['description'] ?? '', 'parent' => $r['parent_id'] ?? null, 'sort' => $r['sort'] ?? 0], $rows);
    }

    private function products(array $rows): array
    {
        $prices = $this->prices(Product::class, array_column($rows, 'id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'group' => $r['category_id'], 'name' => $r['name'], 'description' => $r['description'] ?? '', 'hidden' => self::on($r['hidden'] ?? ''), 'stock' => is_numeric($r['stock'] ?? null) ? (int) $r['stock'] : null, 'quantity' => $r['allow_quantity'] ?? 'disabled', 'sort' => $r['sort'] ?? 0, 'prices' => $prices[(string) $r['id']] ?? []], $rows);
    }

    private function options(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$products, $choices] = [$this->of_('config_option_products', 'config_option_id', $ids), $this->of_('config_options', 'parent_id', $ids)];
        $prices = $this->prices(ConfigOption::class, array_column(array_merge(...array_values($choices) ?: [[]]), 'id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['name'], 'key' => $r['env_variable'] ?? null, 'type' => $r['type'] ?? 'select', 'hidden' => self::on($r['hidden'] ?? ''), 'sort' => $r['sort'] ?? 0, 'products' => array_column($products[(string) $r['id']] ?? [], 'product_id'),
            'choices' => array_map(fn (array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'key' => $c['env_variable'] ?? null, 'sort' => $c['sort'] ?? 0, 'prices' => $prices[(string) $c['id']] ?? []], $choices[(string) $r['id']] ?? [])], $rows);
    }

    private function coupons(array $rows): array
    {
        $products = $this->of_('coupon_products', 'coupon_id', array_column($rows, 'id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'code' => $r['code'], 'type' => match (true) { ($r['applies_to'] ?? '') === 'setup_fee' && (float) $r['value'] >= 100 && $r['type'] === 'percentage' => 'setup', $r['type'] === 'percentage' => 'percent', $r['type'] === 'fixed' => 'fixed', default => '' }, 'value' => (float) $r['value'], 'times' => (int) ($r['recurring'] ?? 0), 'most' => (int) ($r['max_uses'] ?? 0) ?: null, 'used' => 0, 'each' => (int) ($r['max_uses_per_user'] ?? 0) ?: null,
            'starts' => self::day($r['starts_at'] ?? null), 'ends' => self::day($r['expires_at'] ?? null), 'products' => $ids = array_column($products[(string) $r['id']] ?? [], 'product_id'), 'narrow' => $ids !== []], $rows);
    }

    private function services(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$plans, $picks, $leaving] = [$this->one('plans', array_column($rows, 'plan_id')), $this->of_('service_configs', 'configurable_id', $ids, fn ($q) => $q->where('configurable_type', Service::class)), $this->one('service_cancellations', $ids, 'service_id')];

        return array_map(fn (array $r): array => self::plan($plans[(string) $r['plan_id']] ?? []) + ['id' => $r['id'], 'person' => $r['user_id'], 'product' => $r['product_id'], 'currency' => $r['currency_code'], 'price' => (float) $r['price'], 'net' => false, 'quantity' => max(1, (int) ($r['quantity'] ?? 1)), 'state' => $r['status'], 'label' => $r['label'] ?? '', 'ends' => self::day($r['expires_at']), 'created' => self::day($r['created_at'] ?? null),
            'leaving' => isset($leaving[(string) $r['id']]) ? ($leaving[(string) $r['id']]['type'] === 'end_of_period' ? 'end' : 'now') : null, 'why' => $leaving[(string) $r['id']]['reason'] ?? '', 'picks' => array_map(fn (array $p): array => ['option' => $p['config_option_id'], 'choice' => $p['config_value_id']], $picks[(string) $r['id']] ?? [])], $rows);
    }

    private function bills(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$lines, $paid, $fixed] = [$this->of_('invoice_items', 'invoice_id', $ids), $this->of_('invoice_transactions', 'invoice_id', $ids, fn ($q) => $q->when($this->has('invoice_transactions', 'status'), fn ($q) => $q->where('status', 'succeeded'))), $this->one('invoice_snapshots', $ids, 'invoice_id')];

        return array_map(function (array $r) use ($lines, $paid, $fixed): array {
            $mine = $lines[(string) $r['id']] ?? [];
            $total = round(array_sum(array_map(fn (array $l): float => (float) $l['price'] * (int) $l['quantity'], $mine)), 2);
            $rate = (float) ($fixed[(string) $r['id']]['tax_rate'] ?? 0);

            return ['id' => $r['id'], 'number' => $r['number'] ?? '', 'person' => $r['user_id'], 'currency' => $r['currency_code'], 'state' => match ($r['status']) { 'paid', 'cancelled', 'draft' => $r['status'], default => 'open' }, 'created' => self::day($r['created_at'] ?? null), 'due' => self::day($r['due_at']), 'paid' => null,
                'total' => $total, 'tax' => round($total - $total / (1 + $rate / 100), 2), 'tax_name' => $fixed[(string) $r['id']]['tax_name'] ?? 'Tax', 'tax_rate' => $rate, 'tax_country' => $fixed[(string) $r['id']]['tax_country'] ?? null,
                'lines' => array_map(fn (array $l): array => ['text' => $l['description'] ?? '', 'price' => (float) $l['price'], 'quantity' => (int) $l['quantity'], 'service' => $l['reference_type'] === Service::class ? $l['reference_id'] : null], $mine),
                'payments' => array_map(fn (array $p): array => ['amount' => (float) $p['amount'], 'fee' => (float) ($p['fee'] ?? 0), 'reference' => $p['transaction_id'] ?? null, 'way' => '', 'at' => self::day($p['created_at'] ?? null), 'refunded' => (float) ($p['refunded_amount'] ?? 0), 'credit' => self::on($p['is_credit_transaction'] ?? '')], $paid[(string) $r['id']] ?? [])];
        }, $rows);
    }

    private function tickets(array $rows): array
    {
        $messages = $this->of_('ticket_messages', 'ticket_id', array_column($rows, 'id'));
        $names = $this->one('users', array_column(array_merge(...array_values($messages) ?: [[]]), 'user_id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['user_id'], 'subject' => $r['subject'], 'state' => $r['status'], 'priority' => $r['priority'] ?? '', 'department' => $r['department'] ?? '', 'service' => $r['service_id'] ?? null, 'created' => self::day($r['created_at'] ?? null),
            'messages' => array_map(fn (array $m): array => ['text' => $m['message'], 'team' => (string) $m['user_id'] !== (string) $r['user_id'], 'name' => trim(($names[(string) $m['user_id']]['first_name'] ?? '').' '.($names[(string) $m['user_id']]['last_name'] ?? '')), 'at' => self::day($m['created_at'] ?? null)], $messages[(string) $r['id']] ?? [])], $rows);
    }
}
