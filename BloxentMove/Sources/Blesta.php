<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

class Blesta extends Source
{
    public static function title(): string
    {
        return 'Blesta';
    }

    public function needs(): array
    {
        return ['clients' => ['id', 'user_id', 'status'], 'contacts' => ['id', 'client_id', 'contact_type', 'first_name', 'last_name', 'email'], 'packages' => ['id'], 'package_pricing' => ['id', 'package_id', 'pricing_id'], 'pricings' => ['id', 'term', 'period', 'price', 'setup_fee', 'currency'],
            'services' => ['id', 'client_id', 'pricing_id', 'qty', 'status', 'date_added', 'date_renews'], 'invoices' => ['id', 'client_id', 'date_billed', 'date_due', 'status', 'currency', 'total'], 'invoice_lines' => ['id', 'invoice_id', 'service_id', 'description', 'qty', 'amount'], 'transactions' => ['id', 'client_id', 'amount', 'currency', 'status'], 'transaction_applied' => ['transaction_id', 'invoice_id', 'amount']];
    }

    public function more(): array
    {
        return ['users', 'currencies', 'package_names', 'package_descriptions', 'package_groups', 'package_group_names', 'package_group', 'contact_numbers', 'coupons', 'coupon_amounts', 'coupon_packages', 'support_tickets', 'support_replies', 'support_departments', 'staff'];
    }

    public function finds(): array
    {
        return ['contacts' => ['client_id'], 'contact_numbers' => ['contact_id'], 'package_pricing' => ['id', 'package_id'], 'pricings' => ['id'], 'invoice_lines' => ['invoice_id'], 'transaction_applied' => ['invoice_id', 'transaction_id'], 'transactions' => ['id', 'client_id'], 'support_replies' => ['ticket_id'], 'package_group' => ['package_id']];
    }

    public function hints(): array
    {
        return ['Blesta mixes its own key into every password, so all customers choose a new one with "Forgot password".'];
    }

    /** @return array{type: string, unit: ?string, count: ?int} */
    private static function term(array $p): array
    {
        return in_array($p['period'] ?? '', ['day', 'week', 'month', 'year'], true) ? self::every((int) $p['term'], $p['period']) : self::every();
    }

    /** @return array<string, string> English names first, else the first there is. */
    private function names(string $table, string $of, array $ids, string $column = 'name'): array
    {
        return array_map(function (array $rows) use ($column): string {
            usort($rows, fn (array $a, array $b): int => (int) str_starts_with((string) $b['lang'], 'en') <=> (int) str_starts_with((string) $a['lang'], 'en'));

            return trim((string) ($rows[0][$column] ?? ''));
        }, $this->of_($table, $of, $ids));
    }

    protected function parts(string $kind): array
    {
        return match ($kind) {
            'currencies' => $this->has('currencies') ? [[$this->table('currencies'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['code'], 'code' => $r['code'], 'name' => $r['code'], 'prefix' => $r['prefix'] ?? '', 'suffix' => $r['suffix'] ?? '', 'format' => match ($r['format'] ?? '') { '#.###,##' => '1.000,00', '# ###,##' => '1 000,00', '# ###.##' => '1 000.00', default => '1,000.00' }], $rows)]] : [],
            'people' => [[$this->table('clients'), $this->people(...)]],
            'groups' => $this->has('package_groups') ? [[$this->table('package_groups')->when($this->has('package_groups', 'type'), fn ($q) => $q->where('type', 'standard')), function (array $rows): array {
                $names = $this->names('package_group_names', 'package_group_id', array_column($rows, 'id'));

                return array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $names[(string) $r['id']] ?? $r['name'] ?? '', 'description' => '', 'sort' => 0], $rows);
            }]] : [],
            'products' => [[$this->table('packages'), $this->products(...)]],
            'coupons' => $this->has('coupons') && $this->has('coupon_amounts') ? [[$this->table('coupons'), $this->coupons(...)]] : [],
            'services' => [[$this->table('services'), $this->services(...)]],
            'bills' => [[$this->table('invoices'), $this->bills(...)]],
            'credits' => [[$this->table('clients'), $this->credits(...)]],
            'tickets' => $this->has('support_tickets') && $this->has('support_replies') ? [[$this->table('support_tickets'), $this->tickets(...)]] : [],
            default => [],
        };
    }

    private function people(array $rows): array
    {
        $contacts = array_map(fn (array $all): array => $all[0], $this->of_('contacts', 'client_id', array_column($rows, 'id'), fn ($q) => $q->where('contact_type', 'primary')));
        $phones = $this->one('contact_numbers', array_column($contacts, 'id'), 'contact_id');

        return array_map(function (array $r) use ($contacts, $phones): array {
            $c = $contacts[(string) $r['id']] ?? [];

            return ['id' => $r['id'], 'email' => $c['email'] ?? '', 'first_name' => $c['first_name'] ?? '', 'last_name' => $c['last_name'] ?? '', 'password' => null, 'company_name' => $c['company'] ?? '', 'phone' => $phones[(string) ($c['id'] ?? '')]['number'] ?? '', 'address' => $c['address1'] ?? '', 'address2' => $c['address2'] ?? '',
                'city' => $c['city'] ?? '', 'state' => $c['state'] ?? '', 'zip' => $c['zip'] ?? '', 'country' => $c['country'] ?? '', 'tax_id' => '', 'created' => self::day($c['date_added'] ?? null)];
        }, $rows);
    }

    /** What a price number means. @return array<string, array<string, mixed>> */
    private function prices(array $ids, string $by = 'id'): array
    {
        $links = $this->of_('package_pricing', $by, $ids);
        $prices = $this->one('pricings', array_column(array_merge(...array_values($links) ?: [[]]), 'pricing_id'));

        return array_map(fn (array $all): array => array_values(array_filter(array_map(fn (array $l): ?array => isset($prices[(string) $l['pricing_id']]) ? ['package' => $l['package_id']] + $prices[(string) $l['pricing_id']] : null, $all))), $links);
    }

    private function products(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$names, $words, $prices, $groups] = [$this->names('package_names', 'package_id', $ids), $this->names('package_descriptions', 'package_id', $ids, 'html'), $this->prices($ids, 'package_id'), $this->one('package_group', $ids, 'package_id')];

        return array_map(fn (array $r): array => ['id' => $r['id'], 'group' => $groups[(string) $r['id']]['package_group_id'] ?? null, 'name' => $names[(string) $r['id']] ?? $r['name'] ?? '', 'description' => $words[(string) $r['id']] ?? $r['description_html'] ?? '', 'hidden' => ($r['status'] ?? 'active') !== 'active' || self::on($r['hidden'] ?? ''), 'stock' => is_numeric($r['qty'] ?? null) ? max(0, (int) $r['qty']) : null,
            'quantity' => 'disabled', 'sort' => 0, 'prices' => array_map(fn (array $p): array => self::term($p) + ['currency' => $p['currency'], 'price' => (float) $p['price'], 'setup' => (float) $p['setup_fee']], $prices[(string) $r['id']] ?? [])], $rows);
    }

    private function coupons(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$sums, $packages] = [$this->one('coupon_amounts', $ids, 'coupon_id'), $this->of_('coupon_packages', 'coupon_id', $ids)];

        return array_map(function (array $r) use ($sums, $packages): array {
            $sum = $sums[(string) $r['id']] ?? [];
            $products = array_column($packages[(string) $r['id']] ?? [], 'package_id');

            return ['id' => $r['id'], 'code' => $r['code'], 'type' => match ($sum['type'] ?? '') { 'percent' => 'percent', 'amount' => 'fixed', default => '' }, 'value' => (float) ($sum['amount'] ?? 0), 'times' => self::on($r['recurring'] ?? '') ? 0 : 1, 'most' => (int) ($r['max_qty'] ?? 0) ?: null, 'used' => (int) ($r['used_qty'] ?? 0), 'each' => null,
                'starts' => self::day($r['start_date'] ?? null), 'ends' => ($r['status'] ?? 'active') === 'active' ? self::day($r['end_date'] ?? null) : now()->subDay()->toDateTimeString(), 'products' => $products, 'narrow' => $products !== []];
        }, $rows);
    }

    private function services(array $rows): array
    {
        $prices = $this->prices(array_column($rows, 'pricing_id'));

        return array_map(function (array $r) use ($prices): array {
            $p = $prices[(string) $r['pricing_id']][0] ?? [];
            $own = is_numeric($r['override_price'] ?? null);

            return self::term($p) + ['id' => $r['id'], 'person' => $r['client_id'], 'product' => $p['package'] ?? null, 'thing' => 'Other services', 'currency' => ($own ? ($r['override_currency'] ?? null) : null) ?: ($p['currency'] ?? ''), 'price' => (float) ($own ? $r['override_price'] : (($p['price_renews'] ?? null) ?? $p['price'] ?? 0)), 'net' => true, 'quantity' => max(1, (int) $r['qty']),
                'state' => match ($r['status']) { 'active' => 'active', 'suspended' => 'suspended', 'canceled' => 'cancelled', default => 'pending' }, 'label' => '', 'ends' => self::day($r['date_renews']), 'created' => self::day($r['date_added']), 'leaving' => $r['status'] !== 'canceled' && self::day($r['date_canceled'] ?? null) ? 'end' : null];
        }, $rows);
    }

    private function bills(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$lines, $paid] = [$this->of_('invoice_lines', 'invoice_id', $ids), $this->of_('transaction_applied', 'invoice_id', $ids)];
        $moves = $this->one('transactions', array_column(array_merge(...array_values($paid) ?: [[]]), 'transaction_id'));

        return array_map(function (array $r) use ($lines, $paid, $moves): array {
            $mine = $lines[(string) $r['id']] ?? [];
            $net = array_sum(array_map(fn (array $l): float => (float) $l['qty'] * (float) $l['amount'], $mine));
            $tax = max(0, round((float) $r['total'] - $net, 2));
            $payments = [];
            foreach ($paid[(string) $r['id']] ?? [] as $p) {
                $t = $moves[(string) $p['transaction_id']] ?? [];
                ($t['status'] ?? '') === 'approved' && $payments[] = ['amount' => (float) $p['amount'], 'fee' => 0, 'reference' => $t['transaction_id'] ?? null, 'way' => '', 'at' => self::day($p['date'] ?? null) ?? self::day($t['date_added'] ?? null), 'refunded' => 0, 'credit' => false];
            }

            return ['id' => $r['id'], 'number' => str_replace('{num}', (string) ($r['id_value'] ?? $r['id']), (string) ($r['id_format'] ?? '{num}')), 'person' => $r['client_id'], 'currency' => $r['currency'], 'state' => match (true) { $r['status'] === 'void' => 'cancelled', $r['status'] === 'draft' => 'draft', self::day($r['date_closed'] ?? null) !== null => 'paid', default => 'open' },
                'created' => self::day($r['date_billed']), 'due' => self::day($r['date_due']), 'paid' => self::day($r['date_closed'] ?? null), 'total' => (float) $r['total'], 'tax' => $tax, 'tax_name' => 'Tax', 'tax_rate' => $net > 0 ? round($tax / $net * 100, 2) : 0,
                'lines' => array_map(fn (array $l): array => ['text' => $l['description'], 'price' => (float) $l['amount'], 'quantity' => (float) $l['qty'], 'service' => $l['service_id'] ?: null], $mine), 'payments' => $payments];
        }, $rows);
    }

    /** What was paid and is not used on a bill yet. */
    private function credits(array $rows): array
    {
        $moves = $this->of_('transactions', 'client_id', array_column($rows, 'id'), fn ($q) => $q->where('status', 'approved'));
        $used = $this->of_('transaction_applied', 'transaction_id', array_column(array_merge(...array_values($moves) ?: [[]]), 'id'));
        $all = [];
        foreach ($rows as $r) {
            $left = [];
            foreach ($moves[(string) $r['id']] ?? [] as $t) {
                $left[$t['currency']] = ($left[$t['currency']] ?? 0) + (float) $t['amount'] - array_sum(array_map(floatval(...), array_column($used[(string) $t['id']] ?? [], 'amount')));
            }
            foreach ($left ?: ['' => 0] as $code => $sum) {
                $all[] = ['id' => $r['id'].($code === '' ? '' : "-$code"), 'person' => $r['id'], 'currency' => (string) $code, 'amount' => round($sum, 2)];
            }
        }

        return $all;
    }

    private function tickets(array $rows): array
    {
        $replies = $this->of_('support_replies', 'ticket_id', array_column($rows, 'id'), fn ($q) => $q->when($this->has('support_replies', 'type'), fn ($q) => $q->where('type', 'reply')));
        $rooms = $this->one('support_departments', array_column($rows, 'department_id'));
        $staff = $this->one('staff', array_column(array_merge(...array_values($replies) ?: [[]]), 'staff_id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['client_id'], 'email' => $r['email'] ?? null, 'subject' => $r['summary'], 'state' => match ($r['status']) { 'closed', 'trash' => 'closed', 'awaiting_reply' => 'replied', default => 'open' }, 'priority' => match ($r['priority'] ?? '') { 'emergency', 'critical', 'high' => 'high', 'low' => 'low', default => 'medium' },
            'department' => $rooms[(string) $r['department_id']]['name'] ?? '', 'service' => ($r['service_id'] ?? null) ?: null, 'created' => self::day($r['date_added']), 'messages' => array_map(fn (array $m): array => ['text' => $m['details'], 'team' => (int) ($m['staff_id'] ?? 0) > 0, 'name' => trim(($staff[(string) ($m['staff_id'] ?? '')]['first_name'] ?? '').' '.($staff[(string) ($m['staff_id'] ?? '')]['last_name'] ?? '')), 'at' => self::day($m['date_added'])], $replies[(string) $r['id']] ?? [])], $rows);
    }
}
