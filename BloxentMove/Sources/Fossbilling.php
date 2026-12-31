<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

class Fossbilling extends Source
{
    private const array CYCLES = ['w' => [1, 'week'], 'm' => [1, 'month'], 'q' => [3, 'month'], 'b' => [6, 'month'], 'a' => [1, 'year'], 'bia' => [2, 'year'], 'tria' => [3, 'year']];

    private string $main = '';

    public static function title(): string
    {
        return 'FOSSBilling';
    }

    public function needs(): array
    {
        return ['client' => ['id', 'email', 'first_name', 'last_name', 'currency'], 'currency' => ['id', 'code', 'is_default'], 'product' => ['id', 'product_category_id', 'product_payment_id', 'title'], 'product_category' => ['id', 'title'], 'product_payment' => ['id', 'type', 'once_price', 'm_price', 'm_enabled'],
            'client_order' => ['id', 'client_id', 'product_id', 'title', 'currency', 'period', 'quantity', 'price', 'status', 'expires_at'], 'invoice' => ['id', 'client_id', 'nr', 'currency', 'status', 'taxrate'], 'invoice_item' => ['id', 'invoice_id', 'title', 'quantity', 'price', 'taxed']];
    }

    public function more(): array
    {
        return ['transaction', 'client_balance', 'promo', 'support_ticket', 'support_ticket_message', 'support_helpdesk'];
    }

    public function finds(): array
    {
        return ['client' => ['id'], 'product_payment' => ['id'], 'invoice_item' => ['invoice_id'], 'transaction' => ['invoice_id'], 'support_ticket_message' => ['support_ticket_id'], 'client_balance' => ['client_id']];
    }

    public function hints(): array
    {
        return config('settings.tax_type', 'inclusive') === 'exclusive' ? [] : ['FOSSBilling writes prices without tax, this shop with tax. What people pay for their services is counted over. Look at the prices of the products once more.'];
    }

    private function money(mixed $is): string
    {
        $this->main = $this->main ?: strtoupper((string) ($this->table('currency')->where('is_default', 1)->value('code') ?? $this->table('currency')->value('code')));

        return strtoupper(trim((string) $is)) ?: $this->main;
    }

    /** @return array{type: string, unit: ?string, count: ?int} */
    private static function period(mixed $is): array
    {
        return preg_match('/^(\d+)\s*([DWMY])$/i', trim((string) $is), $m) ? self::every((int) $m[1], ['D' => 'day', 'W' => 'week', 'M' => 'month', 'Y' => 'year'][strtoupper($m[2])]) : self::every();
    }

    protected function parts(string $kind): array
    {
        return match ($kind) {
            'currencies' => [[$this->table('currency'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['title'] ?? $r['code'], 'prefix' => '', 'suffix' => ' '.$r['code'], 'format' => '1,000.00'], $rows)]],
            'people' => [[$this->table('client'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'email' => $r['email'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'password' => $r['pass'] ?? null, 'company_name' => $r['company'] ?? '', 'phone' => trim((($r['phone_cc'] ?? '') ? '+'.$r['phone_cc'].' ' : '').($r['phone'] ?? '')),
                'address' => $r['address_1'] ?? '', 'address2' => $r['address_2'] ?? '', 'city' => $r['city'] ?? '', 'state' => $r['state'] ?? '', 'zip' => $r['postcode'] ?? '', 'country' => $r['country'] ?? '', 'tax_id' => $r['company_vat'] ?? '', 'created' => self::day($r['created_at'] ?? null)], $rows)]],
            'groups' => [[$this->table('product_category'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['title'], 'description' => $r['description'] ?? '', 'sort' => $r['priority'] ?? 0], $rows)]],
            'products' => [[$this->table('product'), $this->products(...)]],
            'coupons' => $this->has('promo') ? [[$this->table('promo'), $this->coupons(...)]] : [],
            'services' => [[$this->table('client_order'), fn (array $rows): array => array_map(fn (array $r): array => self::period($r['period']) + ['id' => $r['id'], 'person' => $r['client_id'], 'product' => $r['product_id'], 'currency' => $this->money($r['currency']), 'price' => max(0, (float) $r['price']), 'net' => true, 'quantity' => max(1, (int) $r['quantity']),
                'state' => match ($r['status']) { 'active' => 'active', 'suspended' => 'suspended', 'pending_setup', 'failed_setup', 'failed_renew' => 'pending', default => 'cancelled' }, 'label' => $r['title'], 'ends' => self::day($r['expires_at']), 'created' => self::day($r['created_at'] ?? null)], $rows)]],
            'bills' => [[$this->table('invoice'), $this->bills(...)]],
            'credits' => $this->has('client_balance') ? [[$this->table('client'), $this->credits(...)]] : [],
            'tickets' => $this->has('support_ticket') && $this->has('support_ticket_message') ? [[$this->table('support_ticket'), $this->tickets(...)]] : [],
            default => [],
        };
    }

    private function products(array $rows): array
    {
        $pay = $this->one('product_payment', array_column($rows, 'product_payment_id'));

        return array_map(function (array $r) use ($pay): array {
            $p = $pay[(string) $r['product_payment_id']] ?? ['type' => 'none'];
            $prices = [];
            if ($p['type'] === 'free') {
                $prices[] = ['type' => 'free', 'unit' => null, 'count' => null, 'currency' => null, 'price' => 0, 'setup' => 0];
            } elseif ($p['type'] === 'once') {
                $prices[] = self::every() + ['currency' => $this->money(''), 'price' => (float) $p['once_price'], 'setup' => (float) ($p['once_setup_price'] ?? 0)];
            } else {
                foreach (self::CYCLES as $at => [$count, $unit]) {
                    self::on($p["{$at}_enabled"] ?? '') && $prices[] = self::every($count, $unit) + ['currency' => $this->money(''), 'price' => (float) $p["{$at}_price"], 'setup' => (float) ($p["{$at}_setup_price"] ?? 0)];
                }
            }

            return ['id' => $r['id'], 'group' => $r['product_category_id'], 'name' => $r['title'], 'description' => $r['description'] ?? '', 'hidden' => self::on($r['hidden'] ?? '') || ($r['status'] ?? 'enabled') === 'disabled', 'stock' => self::on($r['stock_control'] ?? '') ? max(0, (int) ($r['quantity_in_stock'] ?? 0)) : null,
                'quantity' => self::on($r['allow_quantity_select'] ?? '') ? 'combined' : 'disabled', 'sort' => $r['priority'] ?? 0, 'prices' => $prices];
        }, $rows);
    }

    private function coupons(array $rows): array
    {
        return array_map(function (array $r): array {
            $products = array_values(array_filter((array) json_decode((string) ($r['products'] ?? ''), true), is_numeric(...)));
            $type = match ($r['type']) { 'percentage' => 'percent', 'absolute' => 'fixed', default => '' };

            return ['id' => $r['id'], 'code' => $r['code'], 'type' => $type !== '' && (float) $r['value'] <= 0 && self::on($r['freesetup'] ?? '') ? 'setup' : $type, 'value' => (float) $r['value'], 'times' => self::on($r['recurring'] ?? '') ? 0 : 1, 'most' => (int) ($r['maxuses'] ?? 0) ?: null, 'used' => (int) ($r['used'] ?? 0), 'each' => self::on($r['once_per_client'] ?? '') ? 1 : null,
                'starts' => self::day($r['start_at'] ?? null), 'ends' => self::on($r['active'] ?? '1') ? self::day($r['end_at'] ?? null) : now()->subDay()->toDateTimeString(), 'products' => $products, 'narrow' => $products !== []];
        }, $rows);
    }

    private function bills(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$lines, $paid] = [$this->of_('invoice_item', 'invoice_id', $ids), $this->of_('transaction', 'invoice_id', $ids)];

        return array_map(function (array $r) use ($lines, $paid): array {
            [$net, $of] = [0.0, 0.0];
            foreach ($lines[(string) $r['id']] ?? [] as $l) {
                $net += $sum = (float) $l['price'] * (int) $l['quantity'];
                self::on($l['taxed'] ?? '') && $of += $sum;
            }
            $tax = round($of * (float) $r['taxrate'] / 100, 2);
            $payments = array_map(fn (array $p): array => ['amount' => (float) $p['amount'], 'fee' => 0, 'reference' => $p['txn_id'] ?? null, 'way' => '', 'at' => self::day($p['created_at'] ?? null), 'refunded' => 0, 'credit' => false], array_filter($paid[(string) $r['id']] ?? [], fn (array $p): bool => ($p['status'] ?? '') === 'processed' && (float) $p['amount'] > 0));
            (float) ($r['credit'] ?? 0) > 0 && $payments[] = ['amount' => (float) $r['credit'], 'fee' => 0, 'reference' => null, 'way' => '', 'at' => self::day($r['paid_at'] ?? null), 'refunded' => 0, 'credit' => true];

            return ['id' => $r['id'], 'number' => trim(($r['serie'] ?? '').($r['nr'] ?? '')), 'person' => $r['client_id'], 'currency' => $this->money($r['currency']), 'state' => match ($r['status']) { 'paid', 'refunded' => 'paid', 'canceled', 'cancelled' => 'cancelled', default => self::on($r['approved'] ?? '1') ? 'open' : 'draft' }, 'gone' => $r['status'] === 'refunded',
                'created' => self::day($r['created_at'] ?? null), 'due' => self::day($r['due_at'] ?? null), 'paid' => self::day($r['paid_at'] ?? null), 'total' => round($net + $tax, 2), 'tax' => $tax, 'tax_name' => ($r['taxname'] ?? '') ?: 'Tax', 'tax_rate' => $of ? (float) $r['taxrate'] : 0,
                'lines' => array_map(fn (array $l): array => ['text' => $l['title'], 'price' => (float) $l['price'], 'quantity' => max(1, (int) $l['quantity']), 'service' => ($l['type'] ?? '') === 'order' ? $l['rel_id'] : null], $lines[(string) $r['id']] ?? []), 'payments' => array_values($payments)];
        }, $rows);
    }

    private function credits(array $rows): array
    {
        $moves = $this->of_('client_balance', 'client_id', array_column($rows, 'id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['id'], 'currency' => $this->money($r['currency']), 'amount' => round(array_sum(array_map(floatval(...), array_column($moves[(string) $r['id']] ?? [], 'amount'))), 2)], $rows);
    }

    private function tickets(array $rows): array
    {
        $messages = $this->of_('support_ticket_message', 'support_ticket_id', array_column($rows, 'id'));
        $rooms = $this->one('support_helpdesk', array_column($rows, 'support_helpdesk_id'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['client_id'], 'email' => $r['author_email'] ?? null, 'subject' => $r['subject'], 'state' => match ($r['status']) { 'closed' => 'closed', 'on_hold' => 'replied', default => 'open' }, 'priority' => '', 'department' => $rooms[(string) $r['support_helpdesk_id']]['name'] ?? '', 'service' => ($r['rel_type'] ?? '') === 'order' ? $r['rel_id'] : null,
            'created' => self::day($r['created_at']), 'messages' => array_map(fn (array $m): array => ['text' => $m['content'], 'team' => (int) ($m['admin_id'] ?? 0) > 0, 'name' => '', 'at' => self::day($m['created_at'])], $messages[(string) $r['id']] ?? [])], $rows);
    }
}
