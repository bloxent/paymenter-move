<?php

namespace Paymenter\Extensions\Others\BloxentMove\Sources;

use Illuminate\Support\Arr;

class Whmcs extends Source
{
    /** Name in a service, column of the price, column of the setup price, months. */
    private const array CYCLES = ['monthly' => ['monthly', 'msetupfee', 1], 'quarterly' => ['quarterly', 'qsetupfee', 3], 'semi-annually' => ['semiannually', 'ssetupfee', 6], 'annually' => ['annually', 'asetupfee', 12], 'biennially' => ['biennially', 'bsetupfee', 24], 'triennially' => ['triennially', 'tsetupfee', 36]];

    /** @var array<string, string> */
    private array $codes = [];

    private string $main = '';

    private bool $net = false;

    private bool $taxed = false;

    public static function title(): string
    {
        return 'WHMCS';
    }

    public function needs(): array
    {
        return ['tblclients' => ['id', 'firstname', 'lastname', 'email', 'currency', 'credit'], 'tblcurrencies' => ['id', 'code'], 'tblproductgroups' => ['id', 'name'], 'tblproducts' => ['id', 'gid', 'name', 'paytype'], 'tblpricing' => ['type', 'currency', 'relid', 'monthly', 'triennially', 'msetupfee'],
            'tblhosting' => ['id', 'userid', 'packageid', 'regdate', 'nextduedate', 'billingcycle', 'domainstatus', 'amount'], 'tblinvoices' => ['id', 'userid', 'date', 'duedate', 'subtotal', 'credit', 'tax', 'status'], 'tblinvoiceitems' => ['id', 'invoiceid', 'type', 'relid', 'description', 'amount'], 'tblaccounts' => ['id', 'invoiceid', 'amountin', 'amountout', 'fees', 'transid', 'date']];
    }

    public function more(): array
    {
        return ['tblusers', 'tblusers_clients', 'tblconfiguration', 'tblpromotions', 'tbldomains', 'tblhostingaddons', 'tbltickets', 'tblticketreplies', 'tblticketdepartments', 'tblcancelrequests', 'tblproductconfigoptions', 'tblproductconfigoptionssub', 'tblproductconfiglinks', 'tblhostingconfigoptions'];
    }

    public function finds(): array
    {
        return ['tblclients' => ['id'], 'tblusers' => ['id'], 'tblusers_clients' => ['client_id'], 'tblpricing' => ['relid'], 'tblinvoiceitems' => ['invoiceid'], 'tblaccounts' => ['invoiceid'], 'tblticketreplies' => ['tid'], 'tblcancelrequests' => ['relid'], 'tblhostingconfigoptions' => ['relid'], 'tblproductconfigoptionssub' => ['configid'], 'tblproductconfiglinks' => ['gid'], 'tblhosting' => ['id']];
    }

    private function begin(): void
    {
        if ($this->codes) {
            return;
        }
        foreach ($this->table('tblcurrencies')->get() as $one) {
            $this->codes[(string) $one->id] = strtoupper(trim((string) $one->code));
            self::on($one->default ?? '') && $this->main = strtoupper(trim((string) $one->code));
        }
        $this->main = $this->main ?: (string) reset($this->codes);
        if ($this->has('tblconfiguration')) {
            $is = $this->table('tblconfiguration')->whereIn('setting', ['TaxEnabled', 'TaxType'])->pluck('value', 'setting');
            $this->taxed = self::on($is['TaxEnabled'] ?? '');
            $this->net = $this->taxed && ($is['TaxType'] ?? '') === 'Exclusive';
        }
    }

    public function hints(): array
    {
        $this->begin();
        $all = [];
        $this->net && ! in_array(config('settings.tax_type', 'inclusive'), ['exclusive'], true) && $all[] = 'Your old shop writes prices without tax, this one with tax. What people pay for their services is counted over. Look at the prices of the products once more.';
        if ($this->has('tblcustomfields')) {
            $all[] = 'Own fields of WHMCS are not moved.';
        }

        return $all;
    }

    /** WHMCS keeps signs like & and ' in the way pages write them. */
    private static function text(mixed $is): string
    {
        return trim(html_entity_decode((string) $is, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array{type: string, unit: ?string, count: ?int} */
    private static function cycle(mixed $is): array
    {
        $months = self::CYCLES[strtolower(trim((string) $is))][2] ?? null;

        return match (true) {
            $months === null => self::every(),
            $months % 12 === 0 => self::every(intdiv($months, 12), 'year'),
            default => self::every($months, 'month'),
        };
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function prices(string $type, array $ids, array $kinds = []): array
    {
        $all = [];
        foreach ($this->of_('tblpricing', 'relid', $ids, fn ($q) => $q->where('type', $type)) as $of => $rows) {
            foreach ($rows as $row) {
                $code = $this->codes[(string) $row['currency']] ?? null;
                $kind = $kinds[$of] ?? 'recurring';
                if ($code === null || $kind === 'free') {
                    continue;
                }
                if ($kind === 'onetime') {
                    (float) $row['monthly'] >= 0 && $all[$of][] = self::every() + ['currency' => $code, 'price' => (float) $row['monthly'], 'setup' => max(0, (float) $row['msetupfee'])];

                    continue;
                }
                foreach (self::CYCLES as $name => [$price, $setup]) {
                    // Below zero means: not for sale this way.
                    isset($row[$price]) && (float) $row[$price] >= 0 && $all[$of][] = self::cycle($name) + ['currency' => $code, 'price' => (float) $row[$price], 'setup' => max(0, (float) ($row[$setup] ?? 0))];
                }
            }
        }
        foreach ($kinds as $of => $kind) {
            $kind === 'free' && $all[$of] = [['type' => 'free', 'unit' => null, 'count' => null, 'currency' => null, 'price' => 0, 'setup' => 0]];
        }

        return $all;
    }

    /** What they are asked with: the names of options are written as VALUE|What people read. */
    private static function name(string $is): array
    {
        $parts = explode('|', self::text($is), 2);

        return [trim($parts[1] ?? $parts[0]), isset($parts[1]) ? trim($parts[0]) : null];
    }

    protected function parts(string $kind): array
    {
        $this->begin();

        return match ($kind) {
            'currencies' => [[$this->table('tblcurrencies'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['code'], 'prefix' => self::text($r['prefix'] ?? ''), 'suffix' => self::text($r['suffix'] ?? ''),
                'format' => match ((string) ($r['format'] ?? '')) { '1' => '1 000.00', '2' => '1,000.00', '4' => '1 000,00', default => '1.000,00' }], $rows)]],
            'people' => [[$this->table('tblclients'), $this->people(...)]],
            'groups' => [[$this->table('tblproductgroups'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'name' => self::text($r['name']), 'description' => self::text($r['tagline'] ?? ''), 'sort' => $r['order'] ?? 0], $rows)]],
            'products' => [[$this->table('tblproducts'), $this->products(...)]],
            'options' => $this->has('tblproductconfigoptions') && $this->has('tblproductconfigoptionssub') && $this->has('tblproductconfiglinks') ? [[$this->table('tblproductconfigoptions'), $this->options(...)]] : [],
            'coupons' => $this->has('tblpromotions') ? [[$this->table('tblpromotions'), $this->coupons(...)]] : [],
            'services' => array_values(array_filter([
                [$this->table('tblhosting'), $this->services(...)],
                $this->has('tblhostingaddons') ? [$this->table('tblhostingaddons'), $this->addons(...)] : null,
                $this->has('tbldomains') ? [$this->table('tbldomains'), $this->domains(...)] : null,
            ])),
            'bills' => [[$this->table('tblinvoices'), $this->bills(...)]],
            'credits' => [[$this->table('tblclients')->whereRaw('credit + 0 > 0'), fn (array $rows): array => array_map(fn (array $r): array => ['id' => $r['id'], 'person' => $r['id'], 'currency' => $this->codes[(string) $r['currency']] ?? $this->main, 'amount' => (float) $r['credit']], $rows)]],
            'tickets' => $this->has('tbltickets') && $this->has('tblticketreplies') ? [[$this->table('tbltickets')->when($this->has('tbltickets', 'merged_ticket_id'), fn ($q) => $q->where(fn ($q) => $q->whereNull('merged_ticket_id')->orWhere('merged_ticket_id', 0))), $this->tickets(...)]] : [],
            default => [],
        };
    }

    private function people(array $rows): array
    {
        $ids = array_column($rows, 'id');
        $owners = $this->has('tblusers') ? array_map(fn (array $all): array => $all[0], $this->of_('tblusers_clients', 'client_id', $ids, fn ($q) => $q->where('owner', 1))) : [];
        $users = $this->one('tblusers', array_column($owners, 'auth_user_id'));

        return array_map(function (array $r) use ($owners, $users): array {
            $user = $users[(string) ($owners[(string) $r['id']]['auth_user_id'] ?? '')] ?? [];

            return ['id' => $r['id'], 'email' => $r['email'], 'first_name' => self::text($r['firstname']), 'last_name' => self::text($r['lastname']), 'password' => strcasecmp((string) ($user['email'] ?? $r['email']), (string) $r['email']) === 0 ? ($user['password'] ?? $r['password'] ?? null) : null,
                'company_name' => self::text($r['companyname'] ?? ''), 'phone' => self::text($r['phonenumber'] ?? ''), 'address' => self::text($r['address1'] ?? ''), 'address2' => self::text($r['address2'] ?? ''), 'city' => self::text($r['city'] ?? ''), 'state' => self::text($r['state'] ?? ''), 'zip' => self::text($r['postcode'] ?? $r['zip'] ?? ''),
                'country' => $r['country'] ?? '', 'tax_id' => self::text($r['tax_id'] ?? ''), 'created' => self::day($r['datecreated'] ?? null) ?? self::day($r['created_at'] ?? null)];
        }, $rows);
    }

    private function products(array $rows): array
    {
        $kinds = array_column(array_map(fn (array $r): array => ['id' => (string) $r['id'], 'is' => strtolower((string) $r['paytype'])], $rows), 'is', 'id');
        $prices = $this->prices('product', array_keys($kinds), $kinds);

        return array_map(fn (array $r): array => ['id' => $r['id'], 'group' => $r['gid'], 'name' => self::text($r['name']), 'description' => self::text($r['description'] ?? ''), 'hidden' => self::on($r['hidden'] ?? '') || self::on($r['retired'] ?? ''), 'stock' => self::on($r['stockcontrol'] ?? '') ? max(0, (int) ($r['qty'] ?? 0)) : null,
            'quantity' => match ((string) ($r['allowqty'] ?? '')) { '1' => 'separated', '3' => 'combined', default => 'disabled' }, 'sort' => $r['order'] ?? 0, 'prices' => $prices[(string) $r['id']] ?? []], $rows);
    }

    private function options(array $rows): array
    {
        $groups = $this->of_('tblproductconfiglinks', 'gid', array_column($rows, 'gid'));
        $choices = $this->of_('tblproductconfigoptionssub', 'configid', array_column($rows, 'id'));
        $prices = $this->prices('configoptions', array_column(array_merge(...array_values($choices) ?: [[]]), 'id'));

        return array_map(function (array $r) use ($groups, $choices, $prices): array {
            [$name, $key] = self::name((string) $r['optionname']);

            return ['id' => $r['id'], 'name' => $name, 'key' => $key, 'type' => match ((string) $r['optiontype']) { '2' => 'radio', '3' => 'checkbox', '4' => 'number', default => 'select' }, 'hidden' => self::on($r['hidden'] ?? ''), 'sort' => $r['order'] ?? 0,
                'products' => array_column($groups[(string) $r['gid']] ?? [], 'pid'), 'choices' => array_map(function (array $c) use ($prices): array {
                    [$name, $key] = self::name((string) $c['optionname']);

                    return ['id' => $c['id'], 'name' => $name, 'key' => $key, 'sort' => $c['sortorder'] ?? 0, 'prices' => $prices[(string) $c['id']] ?? []];
                }, $choices[(string) $r['id']] ?? [])];
        }, $rows);
    }

    private function coupons(array $rows): array
    {
        return array_map(function (array $r): array {
            $products = array_filter(array_map(trim(...), explode(',', (string) ($r['appliesto'] ?? ''))), fn (string $one): bool => $one !== '');
            $most = (int) ($r['maxuses'] ?? 0);

            return ['id' => $r['id'], 'code' => self::text($r['code']), 'type' => match ($r['type'] ?? '') { 'Percentage' => 'percent', 'Fixed Amount' => 'fixed', 'Free Setup' => 'setup', default => '' }, 'value' => (float) ($r['value'] ?? 0), 'times' => self::on($r['recurring'] ?? '') ? (int) ($r['recurfor'] ?? 0) : 1,
                'most' => $most ?: null, 'used' => (int) ($r['uses'] ?? 0), 'each' => self::on($r['onceperclient'] ?? '') ? 1 : null, 'starts' => self::day($r['startdate'] ?? null), 'ends' => self::day($r['expirationdate'] ?? null), 'products' => array_values(array_filter($products, ctype_digit(...))), 'narrow' => $products !== []];
        }, $rows);
    }

    private static function state(mixed $is): string
    {
        return match (strtolower(trim((string) $is))) {
            'active', 'grace', 'grace period' => 'active',
            'suspended' => 'suspended',
            'pending', 'pending registration', 'pending transfer' => 'pending',
            default => 'cancelled',
        };
    }

    /** @return array<string, string> the currency of each customer */
    private function money(array $ids): array
    {
        return array_map(fn (array $r): string => $this->codes[(string) $r['currency']] ?? $this->main, $this->one('tblclients', $ids));
    }

    private function services(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$money, $leaving, $picks] = [$this->money(array_column($rows, 'userid')), $this->of_('tblcancelrequests', 'relid', $ids), $this->of_('tblhostingconfigoptions', 'relid', $ids)];

        return array_map(fn (array $r): array => self::cycle($r['billingcycle']) + ['id' => $r['id'], 'person' => $r['userid'], 'product' => $r['packageid'], 'currency' => $money[(string) $r['userid']] ?? $this->main, 'price' => max(0, (float) $r['amount']), 'net' => $this->net, 'quantity' => max(1, (int) ($r['qty'] ?? 1)),
            'state' => self::state($r['domainstatus']), 'label' => self::text($r['domain'] ?? ''), 'ends' => self::day($r['nextduedate']), 'created' => self::day($r['regdate']), 'leaving' => ($l = Arr::last($leaving[(string) $r['id']] ?? [])) === null ? null : (($l['type'] ?? '') === 'End of Billing Period' ? 'end' : 'now'), 'why' => self::text($l['reason'] ?? ''),
            'picks' => array_map(fn (array $p): array => ['option' => $p['configid'], 'choice' => $p['optionid']], $picks[(string) $r['id']] ?? [])], $rows);
    }

    private function addons(array $rows): array
    {
        $of = $this->one('tblhosting', array_column($rows, 'hostingid'));
        $who = fn (array $r): string => (string) (($r['userid'] ?? 0) ?: ($of[(string) $r['hostingid']]['userid'] ?? ''));
        $money = $this->money(array_map($who, $rows));

        return array_map(fn (array $r): array => self::cycle($r['billingcycle'] ?? '') + ['id' => 'A'.$r['id'], 'person' => $who($r), 'product' => null, 'thing' => 'Additions', 'currency' => $money[$who($r)] ?? $this->main, 'price' => max(0, (float) ($r['recurring'] ?? 0)), 'net' => $this->net, 'quantity' => max(1, (int) ($r['qty'] ?? 1)),
            'state' => self::state($r['status'] ?? ''), 'label' => self::text($r['name'] ?? '') ?: 'Addition', 'ends' => self::day($r['nextduedate'] ?? null), 'created' => self::day($r['regdate'] ?? null)], $rows);
    }

    private function domains(array $rows): array
    {
        $money = $this->money(array_column($rows, 'userid'));

        return array_map(fn (array $r): array => self::every(max(1, (int) ($r['registrationperiod'] ?? 1)), 'year') + ['id' => 'D'.$r['id'], 'person' => $r['userid'], 'product' => null, 'thing' => 'Domains', 'currency' => $money[(string) $r['userid']] ?? $this->main, 'price' => max(0, (float) ($r['recurringamount'] ?? 0)), 'net' => $this->net,
            'quantity' => 1, 'state' => self::state($r['status'] ?? ''), 'label' => self::text($r['domain'] ?? '') ?: 'Domain', 'ends' => self::day($r['nextduedate'] ?? null) ?? self::day($r['expirydate'] ?? null), 'created' => self::day($r['registrationdate'] ?? null)], $rows);
    }

    private function bills(array $rows): array
    {
        $ids = array_column($rows, 'id');
        [$lines, $paid, $money] = [$this->of_('tblinvoiceitems', 'invoiceid', $ids), $this->of_('tblaccounts', 'invoiceid', $ids), $this->money(array_column($rows, 'userid'))];

        return array_map(function (array $r) use ($lines, $paid, $money): array {
            $id = (string) $r['id'];
            $tax = (float) $r['tax'] + (float) ($r['tax2'] ?? 0);
            $payments = [];
            $back = [];
            foreach ($paid[$id] ?? [] as $p) {
                if ((float) $p['amountin'] > 0) {
                    $payments[(string) $p['id']] = ['amount' => (float) $p['amountin'], 'fee' => (float) $p['fees'], 'reference' => $p['transid'], 'way' => $p['gateway'] ?? '', 'at' => self::day($p['date']), 'refunded' => 0.0, 'credit' => false];
                }
                (float) $p['amountout'] > 0 && $back[] = $p;
            }
            foreach ($back as $p) {
                $of = isset($payments[(string) ($p['refundid'] ?? '')]) ? (string) $p['refundid'] : array_key_first($payments);
                $of !== null && $payments[$of]['refunded'] = min($payments[$of]['amount'], $payments[$of]['refunded'] + (float) $p['amountout']);
            }
            (float) $r['credit'] > 0 && $payments[] = ['amount' => (float) $r['credit'], 'fee' => 0, 'reference' => null, 'way' => '', 'at' => self::day($r['datepaid'] ?? null), 'refunded' => 0, 'credit' => true];

            return ['id' => $id, 'number' => self::text($r['invoicenum'] ?? ''), 'person' => $r['userid'], 'currency' => $money[(string) $r['userid']] ?? $this->main, 'state' => match (strtolower((string) $r['status'])) { 'paid', 'refunded' => 'paid', 'cancelled' => 'cancelled', 'draft' => 'draft', default => 'open' },
                'created' => self::day($r['date']), 'due' => self::day($r['duedate']), 'paid' => self::day($r['datepaid'] ?? null), 'total' => round((float) $r['subtotal'] + $tax, 2), 'tax' => round($tax, 2), 'tax_name' => 'Tax', 'tax_rate' => (float) ($r['taxrate'] ?? 0) + (float) ($r['taxrate2'] ?? 0),
                'lines' => array_map(fn (array $l): array => ['text' => self::text($l['description']), 'price' => (float) $l['amount'], 'quantity' => 1, 'service' => match (true) { ! (int) $l['relid'] => null, $l['type'] === 'Hosting' => $l['relid'], $l['type'] === 'Addon' => 'A'.$l['relid'], str_starts_with((string) $l['type'], 'Domain') => 'D'.$l['relid'], default => null }], $lines[$id] ?? []),
                'payments' => array_values($payments)];
        }, $rows);
    }

    private function tickets(array $rows): array
    {
        $replies = $this->of_('tblticketreplies', 'tid', array_column($rows, 'id'));
        $rooms = $this->one('tblticketdepartments', array_column($rows, 'did'));

        return array_map(fn (array $r): array => ['id' => $r['id'], 'person' => (int) $r['userid'] ?: null, 'email' => $r['email'] ?? null, 'subject' => self::text($r['title']), 'state' => match (strtolower((string) $r['status'])) { 'closed' => 'closed', 'answered' => 'replied', default => 'open' }, 'priority' => strtolower((string) ($r['urgency'] ?? '')), 'department' => self::text($rooms[(string) $r['did']]['name'] ?? ''),
            'service' => ($s = (string) ($r['service'] ?? '')) !== '' && $s[0] === 'S' ? substr($s, 1) : ($s !== '' && $s[0] === 'D' ? $s : null), 'created' => self::day($r['date']),
            'messages' => array_map(fn (array $m): array => ['text' => self::text($m['message'] ?? ''), 'team' => trim((string) ($m['admin'] ?? '')) !== '', 'name' => self::text($m['admin'] ?? ''), 'at' => self::day($m['date'] ?? null)], [$r, ...($replies[(string) $r['id']] ?? [])])], $rows);
    }
}
