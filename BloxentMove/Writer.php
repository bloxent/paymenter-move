<?php

namespace Paymenter\Extensions\Others\BloxentMove;

use App\Models\Category;
use App\Models\ConfigOption;
use App\Models\Coupon;
use App\Models\Credit;
use App\Models\Currency;
use App\Models\CustomProperty;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Service;
use App\Models\TaxRate;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;

/** Puts one thing of the old shop into this one. Nothing here sends a letter, makes a server or takes money: events stay silent. */
class Writer
{
    /** What is known about old things: a row, or false when there is none. @var array<string, object|false> */
    private array $links = [];

    /** Not written yet. @var array<string, array<string, mixed>> */
    private array $new = [];

    /** @var list<array<string, mixed>> */
    private array $said = [];

    /** A password nobody knows, not even this shop. */
    private ?string $nobody = null;

    /** @var array<string, string|null> */
    private array $marks = [];

    /** @var array<string, bool> */
    private array $currencies = [];

    /** @var array<string, int> */
    private array $plans = [];

    /** @var array<string, array<string, mixed>> */
    private array $copies = [];

    public function __construct(private Run $run, private bool $dry) {}

    /** One question for a whole page of rows instead of some for each. @param list<array<string, mixed>> $rows */
    public function ahead(string $kind, array $rows): void
    {
        count($this->links) > 20000 && $this->links = [];
        count($this->copies) > 2000 && $this->copies = [];
        $ask = [$kind => array_column($rows, 'id'), 'people' => $kind === 'people' ? array_column($rows, 'id') : array_column($rows, 'person'), 'services' => $kind === 'bills' ? array_column(array_merge(...array_column($rows, 'lines')), 'service') : ($kind === 'services' ? array_column($rows, 'id') : array_column($rows, 'service'))];
        foreach ($ask as $of => $olds) {
            $olds = array_values(array_unique(array_filter(array_map(fn ($one): string => trim((string) $one), $olds), fn (string $one): bool => $one !== '' && $one !== '0' && ! isset($this->links["$of $one"]))));
            foreach (array_chunk($olds, 1000) as $some) {
                foreach ($some as $one) {
                    $this->links["$of $one"] = false;
                }
                foreach (DB::table('ext_bxmove_links')->where(['run_id' => $this->run->id, 'kind' => $of])->whereIn('old', $some)->get(['old', 'new', 'made', 'mark', 'seen']) as $is) {
                    $this->links["$of $is->old"] = $is;
                }
            }
        }
    }

    public function row(string $kind, string $old): ?object
    {
        $this->links["$kind $old"] ??= DB::table('ext_bxmove_links')->where(['run_id' => $this->run->id, 'kind' => $kind, 'old' => $old])->first(['old', 'new', 'made', 'mark', 'seen']) ?? false;

        return $this->links["$kind $old"] ?: null;
    }

    /** What became of something. Null: it did not move. An empty text: it would move. */
    public function find(string $kind, mixed $old): ?string
    {
        $old = trim((string) $old);
        if ($old === '' || $old === '0') {
            return null;
        }

        return ($is = $this->row($kind, $old)) === null ? null : (string) $is->new;
    }

    public function link(string $kind, string $old, ?string $new, bool $made, ?string $mark = null): void
    {
        $old = Str::limit($old, 100, '');
        $this->new["$kind $old"] = ['run_id' => $this->run->id, 'kind' => $kind, 'old' => $old, 'new' => $new, 'made' => $made, 'mark' => $mark, 'seen' => null];
        $this->links["$kind $old"] = (object) $this->new["$kind $old"];
        $kind === 'people' && $this->marks[$mark] = $new;
    }

    /** What the old thing looked like when it was brought. */
    public function seen(string $kind, string $old, string $seen): void
    {
        if (isset($this->new["$kind $old"])) {
            $this->new["$kind $old"]['seen'] = $seen;
            $this->links["$kind $old"]->seen = $seen;
        }
    }

    public function note(string $kind, string $old, string $text, string $weight = 'note'): void
    {
        $this->said[] = ['run_id' => $this->run->id, 'kind' => $kind, 'old' => Str::limit($old, 100, ''), 'weight' => $weight, 'text' => Str::limit($text, 297)];
    }

    public function flush(): void
    {
        foreach (array_chunk(array_values($this->new), 500) as $some) {
            DB::table('ext_bxmove_links')->upsert($some, ['run_id', 'kind', 'old'], ['new', 'made', 'mark', 'seen']);
        }
        foreach (array_chunk($this->said, 500) as $some) {
            DB::table('ext_bxmove_notes')->insert($some);
        }
        [$this->new, $this->said, $this->marks] = [[], [], []];
    }

    /** @return array{int, int} */
    public function here(): array
    {
        return [count($this->new), count($this->said)];
    }

    /** This one did not go well: forget what was to be written since then. @param array{int, int} $here */
    public function drop(array $here): void
    {
        foreach (array_splice($this->new, $here[0]) as $key => $is) {
            unset($this->links[$key]);
            unset($this->marks[$is['mark'] ?? '']);
        }
        $this->said = array_slice($this->said, 0, $here[1]);
    }

    /** @param array<string, mixed> $row @return bool made here, or already in this shop */
    public function put(string $kind, array $row, ?string $again = null): bool
    {
        return match ($kind) {
            'currencies' => $this->currency($row),
            'people' => $this->person($row),
            'groups' => $this->group($row),
            'products' => $this->product($row),
            'options' => $this->option($row),
            'coupons' => $this->coupon($row),
            'services' => $this->service($row, $again),
            'bills' => $this->bill($row, $again),
            'credits' => $this->credit($row, $again),
            'tickets' => $this->ticket($row, $again),
        };
    }

    private static function cut(mixed $is, int $most = 255): string
    {
        $is = (string) $is;

        return mb_substr(trim(mb_check_encoding($is, 'UTF-8') ? $is : mb_convert_encoding($is, 'UTF-8', 'Windows-1252')), 0, $most);
    }

    /** What something looked like when it moved in. Later this says whether somebody has worked with it. */
    public static function mark(string $kind, string $new): ?string
    {
        return match ($kind) {
            'services' => ($s = DB::table('services')->find($new)) ? implode('|', [$s->status, $s->price, $s->expires_at, $s->product_id, $s->plan_id, $s->quantity]) : null,
            'bills' => ($i = DB::selectOne('select status, (select count(*) from invoice_items where invoice_id = i.id) as `lines`, (select sum(price) from invoice_items where invoice_id = i.id) as price, (select count(*) from invoice_transactions where invoice_id = i.id) as payments, (select sum(amount) from invoice_transactions where invoice_id = i.id) as paid from invoices i where id = ?', [$new])) ? implode('|', [$i->status, $i->lines, (float) $i->price, $i->payments, (float) $i->paid]) : null,
            'tickets' => ($t = DB::table('tickets')->find($new)) ? $t->status.'|'.DB::table('ticket_messages')->where('ticket_id', $new)->count() : null,
            default => null,
        };
    }

    private function hasCurrency(string $code): bool
    {
        return $this->currencies[$code] ??= Currency::where('code', $code)->exists() || $this->find('currencies', "=$code") !== null;
    }

    private function money(mixed $code): string
    {
        $code = strtoupper(trim((string) $code));
        $this->hasCurrency($code) || throw new Left($code === '' ? 'It has no currency.' : "The currency $code is not known here.");

        return $code;
    }

    private function currency(array $r): bool
    {
        $code = strtoupper(trim((string) $r['code']));
        preg_match('/^[A-Z]{3}$/', $code) || throw new Left('A currency needs three letters, like EUR.');
        $made = ! Currency::where('code', $code)->exists();
        if ($made && ! $this->dry) {
            Currency::create(['code' => $code, 'name' => self::cut($r['name'] ?: $code), 'prefix' => mb_substr((string) $r['prefix'], 0, 20) ?: null, 'suffix' => mb_substr((string) $r['suffix'], 0, 20) ?: null, 'format' => in_array($r['format'], ['1.000,00', '1,000.00', '1 000,00', '1 000.00'], true) ? $r['format'] : '1.000,00']);
        }
        $this->link('currencies', "=$code", $code, false);
        $this->link('currencies', (string) $r['id'], $code, $made);

        return $made;
    }

    /** Countries stand in Paymenter by their name, old shops write two letters. */
    public static function country(mixed $is): string
    {
        $is = trim((string) $is);

        return (string) (((array) config('app.countries'))[strtoupper($is)] ?? $is);
    }

    /** Only a password this shop can check is worth keeping. */
    public static function password(mixed $is): ?string
    {
        $is = (string) $is;

        return config('hashing.driver', 'bcrypt') === 'bcrypt' && preg_match('/^\$2[aby]\$(\d\d)\$[.\/A-Za-z0-9]{53}$/', $is, $m) && (int) $m[1] >= 8 && (int) $m[1] <= 15 ? '$2y$'.substr($is, 4) : null;
    }

    private function person(array $r): bool
    {
        $id = (string) $r['id'];
        $email = mb_strtolower(trim((string) $r['email']));
        filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255 || throw new Left($email === '' ? 'There is no e-mail address.' : 'This e-mail address is not right: '.mb_substr($email, 0, 80));
        $mark = sha1($email);
        $twin = array_key_exists($mark, $this->marks) ? (object) ['new' => $this->marks[$mark]] : DB::table('ext_bxmove_links')->where(['run_id' => $this->run->id, 'kind' => 'people', 'mark' => $mark])->first(['new']);
        $there = DB::table('users')->where('email', $email)->value('id') ?? $twin?->new;
        if ($there !== null || $twin !== null) {
            $this->link('people', $id, $there === null ? null : (string) $there, false, $mark);
            $this->note('people', $id, "$email has an account here already. Both become one, name and password stay as they are here.");

            return false;
        }
        $password = $this->run->choice('passwords', true) ? self::password($r['password'] ?? null) : null;
        if ($password === null) {
            $this->run->add('people', 'fresh');
            $this->note('people', $id, $email, 'fresh');
        }
        if ($this->dry) {
            $this->link('people', $id, null, true, $mark);

            return true;
        }
        $at = $r['created'] ?? now()->toDateTimeString();
        $new = DB::table('users')->insertGetId(['first_name' => self::cut($r['first_name']) ?: null, 'last_name' => self::cut($r['last_name']) ?: null, 'email' => $email, 'password' => $password ?? $this->nobody ??= password_hash(Str::random(48), PASSWORD_BCRYPT, ['cost' => 10]), 'email_verified_at' => $this->run->choice('verified', true) ? now() : null, 'created_at' => $at, 'updated_at' => now()]);
        $all = [];
        foreach (['company_name' => 'Company Name', 'phone' => 'Phone', 'address' => 'Address', 'address2' => 'Address 2', 'city' => 'City', 'state' => 'State', 'zip' => 'ZIP', 'country' => 'Country', 'tax_id' => 'Tax ID'] as $key => $name) {
            $value = $key === 'country' ? self::country($r[$key] ?? '') : self::cut($r[$key] ?? '');
            $value !== '' && $all[] = ['key' => $key, 'name' => $name, 'value' => $value, 'custom_property_id' => $this->field($key, $name), 'model_type' => User::class, 'model_id' => $new, 'created_at' => $at, 'updated_at' => $at];
        }
        $all && DB::table('properties')->insert($all);
        $this->link('people', $id, (string) $new, true, $mark);

        return true;
    }

    /** @var array<string, int> */
    private array $fields = [];

    /** Paymenter only shows what has a field. Missing ones are made, and nobody has to fill them in. */
    private function field(string $key, string $name): int
    {
        return $this->fields[$key] ??= CustomProperty::where('model', User::class)->where('key', $key)->value('id') ?? CustomProperty::create(['key' => $key, 'name' => $name, 'model' => User::class, 'type' => 'string', 'non_editable' => false, 'required' => false, 'show_on_invoice' => in_array($key, ['company_name', 'address', 'city', 'zip', 'country', 'tax_id'], true), 'validation' => 'string|max:255'])->id;
    }

    private static function sort(mixed $is): int
    {
        return max(0, min(255, (int) $is));
    }

    private static function slug(string $table, string $name): string
    {
        $begin = $slug = Str::slug(mb_substr($name, 0, 200)) ?: 'group';
        for ($n = 2; DB::table($table)->where('slug', $slug)->exists(); $n++) {
            $slug = "$begin-$n";
        }

        return $slug;
    }

    private function group(array $r): bool
    {
        $name = self::cut($r['name']) ?: 'Products';
        $in = ($r['parent'] ?? null) ? $this->find('groups', $r['parent']) : null;
        ($r['parent'] ?? null) && $in === null && $this->note('groups', (string) $r['id'], "\"$name\" now stands at the top, the category around it was not found.");
        $there = Category::where('name', $name)->where('parent_id', $in ?: null)->value('id');
        $there === null && ! $this->dry && $new = Category::create(['name' => $name, 'slug' => self::slug('categories', $name), 'description' => (string) ($r['description'] ?? '') ?: null, 'parent_id' => $in ?: null, 'sort' => self::sort($r['sort'] ?? 0)])->id;
        $this->link('groups', (string) $r['id'], $there !== null ? (string) $there : ($this->dry ? null : (string) $new), $there === null);

        return $there === null;
    }

    /** A category or product for what had none. */
    private function spare(string $kind, string $name): string
    {
        $key = "~$name";
        if (($is = $this->find($kind, $key)) !== null) {
            return $is;
        }
        if ($this->dry) {
            $this->link($kind, $key, null, true);

            return '';
        }
        $new = $kind === 'groups' ? Category::create(['name' => $name, 'slug' => self::slug('categories', $name)])->id : Product::create(['name' => $name, 'slug' => self::slug('products', $name), 'category_id' => $this->spare('groups', 'From the old shop'), 'hidden' => true])->id;
        $this->link($kind, $key, (string) $new, true);

        return (string) $new;
    }

    /** @param list<array<string, mixed>> $prices */
    private function prices(string $model, int $id, array $prices): void
    {
        foreach ($prices as $p) {
            if ($p['type'] !== 'free' && ! $this->hasCurrency(strtoupper((string) $p['currency']))) {
                continue;
            }
            $plan = $this->plan($model, $id, $p, trim((string) ($p['name'] ?? '')));
            $p['type'] !== 'free' && DB::table('prices')->where(['plan_id' => $plan, 'currency_code' => strtoupper((string) $p['currency'])])->doesntExist() && DB::table('prices')->insert(['plan_id' => $plan, 'currency_code' => strtoupper((string) $p['currency']), 'price' => round((float) $p['price'], 2), 'setup_fee' => round((float) ($p['setup'] ?? 0), 2) ?: null]);
        }
    }

    /** How often somebody pays. Without a price for new customers it is not offered to anybody. */
    private function plan(string $model, int $id, array $p, string $name = ''): int
    {
        $type = ['again' => 'recurring', 'free' => 'free'][$p['type']] ?? 'one-time';
        $is = ['priceable_type' => $model, 'priceable_id' => $id, 'type' => $type, 'billing_unit' => $type === 'recurring' ? $p['unit'] : null, 'billing_period' => $type === 'recurring' ? $p['count'] : null];
        $key = implode('|', $is);
        if (isset($this->plans[$key])) {
            return $this->plans[$key];
        }
        $ask = Plan::query();
        foreach ($is as $column => $value) {
            $value === null ? $ask->whereNull($column) : $ask->where($column, $value);
        }
        if ($type !== 'recurring') {
            $ask = Plan::where('priceable_type', $model)->where('priceable_id', $id)->where('type', $type);
        }

        // One that is made just now may still be taken back, so only the others are remembered.
        if (($there = $ask->value('id')) !== null) {
            return $this->plans[$key] = $there;
        }

        return Plan::forceCreate($is + ['name' => mb_substr($name, 0, 255) ?: match ($type) { 'free' => 'Free', 'one-time' => 'Once', default => $p['count'] === 1 ? ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'][$p['unit']] : "Every $p[count] $p[unit]s" }, 'sort' => 0])->id;
    }

    private function product(array $r): bool
    {
        $name = self::cut($r['name']) ?: 'Product '.$r['id'];
        $in = $this->find('groups', $r['group'] ?? null) ?? $this->spare('groups', 'From the old shop');
        $there = $in === '' ? null : Product::where('name', $name)->where('category_id', $in)->value('id');
        if ($there !== null) {
            $this->link('products', (string) $r['id'], (string) $there, false);
            $this->note('products', (string) $r['id'], "\"$name\" is in this category already. Prices stay as they are here.");

            return false;
        }
        if ($this->dry) {
            $this->link('products', (string) $r['id'], null, true);

            return true;
        }
        $new = Product::create(['category_id' => $in, 'name' => $name, 'slug' => self::slug('products', $name), 'description' => (string) ($r['description'] ?? '') ?: null, 'stock' => $r['stock'] ?? null, 'sort' => self::sort($r['sort'] ?? 0), 'hidden' => (bool) $r['hidden'], 'allow_quantity' => in_array($r['quantity'] ?? '', ['separated', 'combined'], true) ? $r['quantity'] : 'disabled']);
        $this->prices(Product::class, $new->id, $r['prices'] ?? []);
        $this->link('products', (string) $r['id'], (string) $new->id, true);

        return true;
    }

    private function option(array $r): bool
    {
        $products = array_filter(array_map(fn ($one): ?string => $this->find('products', $one), $r['products'] ?? []), fn (?string $one): bool => $one !== null);
        $products || throw new Left('No product uses it.');
        if (! $this->dry) {
            $new = ConfigOption::create(['name' => self::cut($r['name']) ?: 'Option', 'env_variable' => self::cut($r['key'] ?? '') ?: null, 'type' => in_array($r['type'], ['select', 'radio', 'checkbox', 'number', 'text', 'slider'], true) ? $r['type'] : 'select', 'hidden' => (bool) $r['hidden'], 'sort' => self::sort($r['sort'] ?? 0)]);
            foreach (array_unique($products) as $one) {
                DB::table('config_option_products')->insert(['config_option_id' => $new->id, 'product_id' => $one]);
            }
        }
        foreach ($r['choices'] ?? [] as $c) {
            if (! $this->dry) {
                $one = ConfigOption::create(['name' => self::cut($c['name']) ?: 'Choice', 'env_variable' => self::cut($c['key'] ?? '') ?: null, 'parent_id' => $new->id, 'sort' => self::sort($c['sort'] ?? 0)]);
                $this->prices(ConfigOption::class, $one->id, $c['prices'] ?? []);
            }
            $this->link('choices', (string) $c['id'], $this->dry ? null : (string) $one->id, true);
        }
        $this->link('options', (string) $r['id'], $this->dry ? null : (string) $new->id, true);

        return true;
    }

    private function coupon(array $r): bool
    {
        $code = self::cut($r['code']);
        $code !== '' || throw new Left('It has no code.');
        in_array($r['type'], ['percent', 'fixed', 'setup'], true) || throw new Left("\"$code\" does something Paymenter does not know, like a price of its own.");
        $left = $r['most'] ? $r['most'] - $r['used'] : null;
        $left === null || $left > 0 || throw new Left("\"$code\" is used up.");
        $products = array_filter(array_map(fn ($one): ?string => $this->find('products', $one), $r['products'] ?? []), fn (?string $one): bool => $one !== null);
        // Never wider than it was.
        ($r['narrow'] ?? false) && ! $products && throw new Left("\"$code\" is only for products that did not move.");
        if (Coupon::where('code', $code)->exists()) {
            $this->link('coupons', (string) $r['id'], (string) Coupon::where('code', $code)->value('id'), false);
            $this->note('coupons', (string) $r['id'], "\"$code\" is here already and stays as it is.");

            return false;
        }
        if (! $this->dry) {
            $new = Coupon::create(['code' => $code, 'type' => $r['type'] === 'fixed' ? 'fixed' : 'percentage', 'applies_to' => $r['type'] === 'setup' ? 'setup_fee' : 'all', 'value' => $r['type'] === 'setup' ? 100 : round((float) $r['value'], 2), 'recurring' => max(0, (int) $r['times']), 'max_uses' => $left, 'max_uses_per_user' => $r['each'] ?: null, 'starts_at' => $r['starts'], 'expires_at' => $r['ends']]);
            foreach (array_unique($products) as $one) {
                DB::table('coupon_products')->insert(['coupon_id' => $new->id, 'product_id' => $one]);
            }
        }
        $this->link('coupons', (string) $r['id'], $this->dry ? null : (string) $new->id, true);

        return true;
    }

    /** @var array<string, float> */
    private array $rates = [];

    /** The tax somebody pays in this shop, in percent. */
    private function rate(string $person): float
    {
        if (! config('settings.tax_enabled')) {
            return 0;
        }
        $is = (string) DB::table('properties')->where(['model_type' => User::class, 'model_id' => $person, 'key' => 'country'])->value('value');

        return $this->rates[$is] ??= (float) (TaxRate::whereIn('country', array_filter([$is, array_search($is, (array) config('app.countries'), true) ?: null, 'all']))->orderByRaw("country = 'all'")->value('rate') ?? 0);
    }

    private function who(string $kind, array $r): string
    {
        $is = $this->find('people', $r['person'] ?? null);
        if ($is === null && ($r['email'] ?? '') !== '') {
            $is = DB::table('users')->where('email', mb_strtolower(trim($r['email'])))->value('id');
        }

        return $is === null ? throw new Left('Its customer did not move.') : (string) $is;
    }

    private function service(array $r, ?string $again): bool
    {
        [$who, $code] = [$this->who('services', $r), $this->money($r['currency'])];
        $state = in_array($r['state'], ['active', 'suspended', 'pending', 'cancelled'], true) ? $r['state'] : throw new Left('Its state is not known: '.mb_substr((string) $r['state'], 0, 40));
        $product = $this->find('products', $r['product'] ?? null);
        if ($product === null) {
            $name = ($r['thing'] ?? '') ?: 'Other services';
            $product = $this->spare('products', $name);
            ($r['product'] ?? null) && $this->note('services', (string) $r['id'], "Its product did not move, so it stands under \"$name\".");
        }
        $state === 'active' && $r['type'] === 'again' && ! $r['ends'] && $this->note('services', (string) $r['id'], 'It is active and has no day until which it is paid. Give it one, else no bill comes.');
        if ($this->dry) {
            $this->link('services', (string) $r['id'], null, true);

            return true;
        }
        $calm = (int) $this->run->choice('calm', 14);
        $is = ['product_id' => $product, 'plan_id' => $this->plan(Product::class, (int) $product, $r), 'user_id' => $who, 'currency_code' => $code, 'price' => round((float) $r['price'] * ($r['net'] ? 1 + $this->rate($who) / 100 : 1), 2), 'quantity' => $r['quantity'] ?: 1, 'status' => $state, 'label' => self::cut($r['label']) ?: null, 'expires_at' => $r['type'] === 'again' ? $r['ends'] : null];
        if ($again !== null) {
            DB::table('services')->where('id', $again)->update($is + ['updated_at' => now()]);
            $new = $again;
        } else {
            $new = DB::table('services')->insertGetId($is + ['suspend_hold_until' => $calm && $state === 'active' ? now()->addDays($calm)->toDateString() : null, 'created_at' => $r['created'] ?? now(), 'updated_at' => now()]);
        }
        $again !== null && DB::table('service_configs')->where(['configurable_type' => Service::class, 'configurable_id' => $new])->delete();
        foreach ($r['picks'] ?? [] as $p) {
            [$option, $choice] = [$this->find('options', $p['option']), $this->find('choices', $p['choice'])];
            $option && $choice && DB::table('service_configs')->insert(['configurable_type' => Service::class, 'configurable_id' => $new, 'config_option_id' => $option, 'config_value_id' => $choice, 'created_at' => now(), 'updated_at' => now()]);
        }
        $again !== null && DB::table('service_cancellations')->where('service_id', $new)->delete();
        ($r['leaving'] ?? null) && $state !== 'cancelled' && DB::table('service_cancellations')->insert(['service_id' => $new, 'type' => $r['leaving'] === 'end' ? 'end_of_period' : 'immediate', 'reason' => self::cut($r['why'] ?? '') ?: null, 'created_at' => now(), 'updated_at' => now()]);
        $this->link('services', (string) $r['id'], (string) $new, true, self::mark('services', (string) $new));

        return true;
    }

    /** Lines whose sum is the total to the cent, with the tax inside, as Paymenter counts. @return list<array{text: string, price: float, quantity: int, service: mixed}> */
    public static function lines(array $r): array
    {
        $all = [];
        foreach ($r['lines'] ?? [] as $l) {
            [$price, $many] = [(float) $l['price'], (float) $l['quantity']];
            $whole = $many >= 1 && floor($many) === $many && round($price, 2) === round($price, 6);
            $all[] = ['text' => self::cut($l['text']) ?: 'Line', 'price' => round($whole ? $price : $price * $many, 2), 'quantity' => $whole ? (int) $many : 1, 'service' => $l['service'] ?? null];
        }
        $sum = fn (array $all): float => round(array_sum(array_map(fn (array $l): float => $l['price'] * $l['quantity'], $all)), 2);
        $total = $r['total'] === null ? $sum($all) : round((float) $r['total'], 2);
        $tax = round((float) ($r['tax'] ?? 0), 2);
        // The old lines were without tax.
        if ($tax > 0 && ($now = $sum($all)) > 0 && abs($now + $tax - $total) < 0.02 + 0.01 * count($all)) {
            foreach ($all as &$l) {
                $l['price'] = round($l['price'] * $total / $now, 2);
            }
            unset($l);
        }
        $off = round($total - $sum($all), 2);
        if ($off != 0.0) {
            $small = abs($off) <= 0.05 * max(1, array_sum(array_column($all, 'quantity')));
            $at = $small ? array_key_last(array_filter($all, fn (array $l): bool => $l['quantity'] === 1)) : null;
            $at === null ? $all[] = ['text' => $small ? 'Rounding' : 'Difference to the lines of the old bill', 'price' => $off, 'quantity' => 1, 'service' => null] : $all[$at]['price'] = round($all[$at]['price'] + $off, 2);
        }

        return $all ?: [['text' => 'Bill of the old shop', 'price' => 0.0, 'quantity' => 1, 'service' => null]];
    }

    /** Its number stays. Only when this shop has a bill with that number already, something stands before it. */
    private function number(array $r, ?string $again): string
    {
        $is = self::cut($r['number'], 200) ?: self::cut($r['id'], 200);
        $taken = fn (string $one): bool => DB::table('invoices')->where('number', $one)->when($again, fn ($q) => $q->where('id', '!=', $again))->exists();
        if (! $taken($is)) {
            return $is;
        }
        for ($n = 1, $other = "OLD-$is"; $taken($other); $n++) {
            $other = "OLD$n-$is";
        }
        $this->note('bills', (string) $r['id'], "There is a bill $is here already, so this one is called $other.");

        return $other;
    }

    private function bill(array $r, ?string $again): bool
    {
        [$who, $code] = [$this->who('bills', $r), $this->money($r['currency'])];
        $state = ['paid' => Invoice::STATUS_PAID, 'open' => Invoice::STATUS_PENDING, 'cancelled' => Invoice::STATUS_CANCELLED, 'draft' => Invoice::STATUS_DRAFT][$r['state']] ?? throw new Left('Its state is not known: '.mb_substr((string) $r['state'], 0, 40));
        $lines = self::lines($r);
        $total = round(array_sum(array_map(fn (array $l): float => $l['price'] * $l['quantity'], $lines)), 2);
        $this->run->add('bills', "$r[state] $code", $total);
        $number = $this->number($r, $again);
        if ($this->dry) {
            $this->link('bills', (string) $r['id'], null, true);

            return true;
        }
        $at = $r['created'] ?? $r['due'] ?? now()->toDateTimeString();
        $is = ['number' => $number, 'user_id' => $who, 'currency_code' => $code, 'status' => $state, 'due_at' => $r['due'] ? Carbon::parse($r['due'])->toDateString() : null, 'updated_at' => $r['paid'] ?? $at];
        if ($again !== null) {
            foreach (['invoice_items', 'invoice_transactions', 'invoice_snapshots'] as $table) {
                DB::table($table)->where('invoice_id', $again)->delete();
            }
            DB::table('invoices')->where('id', $again)->update($is);
            $new = $again;
        } else {
            $new = DB::table('invoices')->insertGetId($is + ['created_at' => $at]);
        }
        $items = [];
        foreach ($lines as $l) {
            $service = $this->find('services', $l['service']);
            $items[] = ['invoice_id' => $new, 'description' => $l['text'], 'price' => $l['price'], 'quantity' => $l['quantity'], 'reference_type' => $service ? Service::class : null, 'reference_id' => $service ?: null, 'created_at' => $at, 'updated_at' => $at];
        }
        $items && DB::table('invoice_items')->insert($items);
        $paid = 0.0;
        foreach ($r['payments'] ?? [] as $p) {
            $sum = round((float) $p['amount'], 2);
            $sum > 0 && DB::table('invoice_transactions')->insert(['invoice_id' => $new, 'gateway_id' => null, 'amount' => $sum, 'fee' => round((float) $p['fee'], 2) ?: null, 'refunded_amount' => ($r['gone'] ?? false) ? $sum : min($sum, round((float) $p['refunded'], 2)), 'transaction_id' => self::cut($p['reference'] ?? '') ?: null, 'status' => 'succeeded', 'is_credit_transaction' => (bool) $p['credit'], 'created_at' => $p['at'] ?? $r['paid'] ?? $at, 'updated_at' => $p['at'] ?? $r['paid'] ?? $at]);
            $paid += max(0, $sum);
        }
        if ($r['state'] === 'paid' && round($total - $paid, 2) > 0) {
            // Paid by hand or by a payment that was deleted. Without this it would look open.
            DB::table('invoice_transactions')->insert(['invoice_id' => $new, 'amount' => round($total - $paid, 2), 'refunded_amount' => 0, 'status' => 'succeeded', 'is_credit_transaction' => false, 'transaction_id' => null, 'created_at' => $r['paid'] ?? $at, 'updated_at' => $r['paid'] ?? $at]);
        }
        $this->copy((int) $new, (int) $who, $r, $at);
        $this->link('bills', (string) $r['id'], (string) $new, true, self::mark('bills', (string) $new));

        return true;
    }

    /** What Paymenter keeps beside each bill, so later changes of name or tax do not change old bills. */
    private function copy(int $id, int $who, array $r, string $at): void
    {
        [$name, $fields] = $this->copies[$who] ??= [User::find($who)?->name, DB::table('properties')->join('custom_properties', 'custom_properties.id', '=', 'properties.custom_property_id')->where(['model_type' => User::class, 'model_id' => $who, 'show_on_invoice' => true])->pluck('properties.value', 'properties.key')];
        DB::table('invoice_snapshots')->insert(['invoice_id' => $id, 'name' => $name, 'properties' => json_encode((object) $fields->all()), 'bill_to' => config('settings.bill_to_text', config('settings.company_name')), 'tax_name' => self::cut($r['tax_name'] ?? '') ?: 'Tax', 'tax_rate' => max(0, min(999, round((float) ($r['tax_rate'] ?? 0), 2))), 'tax_country' => self::cut($r['tax_country'] ?? '') ?: (string) ($fields['country'] ?? 'all'), 'created_at' => $at, 'updated_at' => $at]);
    }

    private function credit(array $r, ?string $again): bool
    {
        $sum = round((float) $r['amount'], 2);
        // Nothing to move, but it is remembered: later there may be something.
        if ($sum <= 0 && $again === null) {
            return false;
        }
        [$who, $code] = [$this->who('credits', $r), $this->money($r['currency'])];
        $this->run->add('credits', "sum $code", $sum);
        if ($this->dry) {
            $this->link('credits', (string) $r['id'], null, true);

            return true;
        }
        $before = $again === null ? 0.0 : (float) $this->row('credits', (string) $r['id'])?->mark;
        $more = round($sum - $before, 2);
        $there = DB::table('credits')->where(['user_id' => $who, 'currency_code' => $code])->lockForUpdate()->first();
        if ($there) {
            $more < 0 && $there->amount < -$more && throw new Left('The credit was used here in the meantime.');
            DB::table('credits')->where('id', $there->id)->update(['amount' => round($there->amount + $more, 2), 'updated_at' => now()]);
        }
        $new = $there->id ?? DB::table('credits')->insertGetId(['user_id' => $who, 'currency_code' => $code, 'amount' => $more, 'created_at' => now(), 'updated_at' => now()]);
        $this->link('credits', (string) $r['id'], (string) $new, true, (string) $sum);

        return true;
    }

    private function ticket(array $r, ?string $again): bool
    {
        $who = $this->who('tickets', $r);
        $texts = array_values(array_filter($r['messages'] ?? [], fn (array $m): bool => trim((string) $m['text']) !== ''));
        $texts || throw new Left('Nothing was written in it.');
        if ($this->dry) {
            $this->link('tickets', (string) $r['id'], null, true);

            return true;
        }
        $at = $r['created'] ?? now()->toDateTimeString();
        $is = ['subject' => self::cut($r['subject']) ?: 'Ticket', 'status' => in_array($r['state'], ['closed', 'replied'], true) ? $r['state'] : 'open', 'priority' => in_array($r['priority'], ['low', 'medium', 'high'], true) ? $r['priority'] : 'medium', 'department' => self::cut($r['department'] ?? '') ?: null, 'user_id' => $who, 'service_id' => $this->find('services', $r['service'] ?? null) ?: null, 'updated_at' => end($texts)['at'] ?? $at];
        if ($again !== null) {
            DB::table('ticket_messages')->where('ticket_id', $again)->delete();
            DB::table('tickets')->where('id', $again)->update($is);
        }
        $new = $again ?? DB::table('tickets')->insertGetId($is + ['created_at' => $at]);
        foreach ($texts as $m) {
            $text = mb_check_encoding($m['text'], 'UTF-8') ? $m['text'] : mb_convert_encoding($m['text'], 'UTF-8', 'Windows-1252');
            // The old team has no accounts here. Its words stand under the person who moved the shop, with the old name before them.
            DB::table('ticket_messages')->insert(['ticket_id' => $new, 'user_id' => $m['team'] ? $this->run->user_id : $who, 'message' => mb_strcut($m['team'] && ($name = self::cut($m['name'], 80)) !== '' ? "$name:\n\n$text" : $text, 0, 65000), 'created_at' => $m['at'] ?? $at, 'updated_at' => $m['at'] ?? $at]);
        }
        $this->link('tickets', (string) $r['id'], (string) $new, true, self::mark('tickets', (string) $new));

        return true;
    }
}
