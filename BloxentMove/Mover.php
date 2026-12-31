<?php

namespace Paymenter\Extensions\Others\BloxentMove;

use App\Models\ConfigOption;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;
use Paymenter\Extensions\Others\BloxentMove\Sources\Source;
use Throwable;

/** Works through a move in small pieces. Whatever breaks in between, the next piece goes on where the last one stopped. */
class Mover
{
    private const int MANY = 100;

    /** Look at everything, write nothing. */
    public static function try(Run $run): void
    {
        self::begin($run, ['new', 'tried'], 'trying', true);
    }

    /** The real move. Later again: it brings what is new since then. */
    public static function move(Run $run): void
    {
        self::begin($run, ['tried', 'moved'], 'moving', $run->state === 'tried');
    }

    public static function undo(Run $run): void
    {
        Cache::lock("bxmove-$run->id", 120)->block(20, function () use ($run) {
            $run->refresh();
            in_array($run->state, ['moving', 'moved', 'closed'], true) || throw new Refused('There is nothing to take back.');
            DB::table('ext_bxmove_notes')->where('run_id', $run->id)->delete();
            $run->update(['state' => 'undoing', 'kind' => null, 'position' => 0, 'said' => null, 'counts' => null]);
        });
    }

    /** Everything is well: the way to the old shop is forgotten. */
    public static function close(Run $run): void
    {
        $run->state === 'moved' || throw new Refused('First everything has to be moved.');
        Files::forget($run);
        $run->update(['state' => 'closed', 'access' => null]);
    }

    public static function stop(Run $run): void
    {
        Cache::lock("bxmove-$run->id", 120)->block(20, function () use ($run) {
            $run->refresh();
            $run->state === 'trying' && $run->update(['state' => 'new']);
            $run->state === 'moving' && $run->update(['state' => 'moved']);
        });
    }

    private static function begin(Run $run, array $from, string $to, bool $clean): void
    {
        Cache::lock("bxmove-$run->id", 120)->block(20, function () use ($run, $from, $to, $clean) {
            $run->refresh();
            in_array($run->state, $from, true) || throw new Refused('This is not possible now. Load the page again.');
            Run::whereKeyNot($run->id)->whereIn('state', Run::WORKING)->exists() && throw new Refused('Another move is running. One after the other.');
            Source::of($run);
            if ($clean) {
                DB::table('ext_bxmove_links')->where('run_id', $run->id)->delete();
            }
            DB::table('ext_bxmove_notes')->where('run_id', $run->id)->delete();
            $run->update(['state' => $to, 'kind' => self::kinds($run)[0], 'position' => 0, 'counts' => null, 'said' => null]);
        });
    }

    /** What belongs to this move. Things others point to always come along. @return list<string> */
    public static function kinds(Run $run): array
    {
        $want = (array) $run->choice('kinds', []);
        $need = ['options' => ['products'], 'products' => ['groups'], 'coupons' => ['products', 'groups'], 'services' => ['products', 'groups', 'options']];
        foreach ($want as $one) {
            $want = [...$want, ...($need[$one] ?? [])];
        }

        return array_values(array_filter(array_keys(Source::KINDS), fn (string $one): bool => in_array($one, ['currencies', 'people'], true) || in_array($one, $want, true)));
    }

    /** Works for some seconds. */
    public static function step(Run $run, float $seconds): void
    {
        $lock = Cache::lock("bxmove-$run->id", 300);
        if (! $lock->get()) {
            return;
        }
        $stop = microtime(true) + $seconds;
        try {
            $run->refresh();
            match ($run->state) { 'trying', 'moving' => self::forward($run, $stop), 'undoing' => self::back($run, $stop), default => null };
        } catch (Refused $e) {
            $run->update(['said' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $run->update(['said' => 'Something went wrong. It goes on by itself in a minute. Paymenter has written down what it was, under Error Logs.']);
        } finally {
            $lock->release();
        }
    }

    private static function forward(Run $run, float $stop): void
    {
        $dry = $run->state === 'trying';
        $source = Source::of($run);
        $writer = new Writer($run, $dry);
        $kinds = self::kinds($run);
        while ($run->kind !== null && microtime(true) < $stop) {
            $kind = $run->kind;
            $rows = $source->read($kind, $run->position, self::MANY);
            $writer->ahead($kind, $rows);
            foreach ($rows as $row) {
                self::one($run, $writer, $kind, $row, $dry);
                $run->position++;
                if (microtime(true) >= $stop) {
                    break;
                }
            }
            if (count($rows) === 0) {
                $counts = $run->counts ?? [];
                $counts[$kind]['size'] = $source->size($kind);
                $run->counts = $counts;
                $run->position = 0;
                $run->kind = $kinds[array_search($kind, $kinds, true) + 1] ?? null;
            }
            $run->said = null;
            // What was only looked at is written page by page, together with how far it is.
            DB::transaction(function () use ($run, $writer) {
                $writer->flush();
                $run->save();
            });
        }
        if ($run->kind === null) {
            foreach ($source->hints() as $hint) {
                $writer->note('people', '', $hint, 'hint');
            }
            $dry || self::numbers($run);
            DB::transaction(function () use ($run, $writer, $dry) {
                $writer->flush();
                $run->update(['state' => $dry ? 'tried' : 'moved', 'moved_at' => $dry ? null : now()]);
            });
        }
    }

    private static function one(Run $run, Writer $writer, string $kind, array $row, bool $dry): void
    {
        $old = (string) $row['id'];
        $seen = md5(json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $counts = $run->counts;
        $here = $writer->here();
        try {
            $do = function () use ($run, $writer, $kind, $row, $old, $seen, $dry) {
                $is = $writer->row($kind, $old);
                if ($is && $run->state === 'trying') {
                    $run->add($kind, 'made');

                    return;
                }
                if ($is) {
                    if ($is->seen === $seen || ! $is->made || ! in_array($kind, ['services', 'bills', 'credits', 'tickets'], true)) {
                        $run->add($kind, 'same');

                        return;
                    }
                    if ($kind !== 'credits' && Writer::mark($kind, (string) $is->new) !== $is->mark) {
                        throw new Left('It changed in the old shop and here. What stands here stays.');
                    }
                    $writer->put($kind, $row, $is->new);
                    $run->add($kind, 'fresh');
                } else {
                    $run->add($kind, $writer->put($kind, $row) ? 'made' : 'here');
                }
                $writer->seen($kind, $old, $seen);
                $dry || $writer->flush();
            };
            $dry ? $do() : DB::transaction($do);
        } catch (Left $e) {
            $writer->drop($here);
            $run->counts = $counts;
            $run->add($kind, 'left');
            $writer->note($kind, $old, $e->getMessage(), 'left');
        } catch (Throwable $e) {
            // One broken thing does not stop the whole move.
            if (! $e instanceof \Illuminate\Database\QueryException && ! $e instanceof \TypeError && ! $e instanceof \ErrorException && ! $e instanceof \ValueError) {
                throw $e;
            }
            DB::connection()->getPdo() !== null && DB::select('select 1');
            report($e);
            $writer->drop($here);
            $run->counts = $counts;
            $run->add($kind, 'left');
            $writer->note($kind, $old, 'This shop did not take it. The reason is under Error Logs.', 'left');
        }
    }

    /** The next bill of this shop must not get a number an old one has. */
    private static function numbers(Run $run): void
    {
        $form = (string) config('settings.invoice_number_format', 'INV-{number}');
        $like = '/^'.strtr(preg_quote($form, '/'), ['\{number\}' => '0*(\d{1,12})', '\{year\}' => now()->format('Y'), '\{month\}' => '\d{1,2}', '\{day\}' => '\d{1,2}']).'$/';
        $most = 0;
        DB::table('ext_bxmove_links')->join('invoices', 'invoices.id', '=', 'ext_bxmove_links.new')->where(['run_id' => $run->id, 'kind' => 'bills'])->select('invoices.id', 'invoices.number')->orderBy('invoices.id')->chunk(2000, function ($rows) use (&$most, $like) {
            foreach ($rows as $one) {
                preg_match($like, (string) $one->number, $m) && $most = max($most, (int) $m[1]);
            }
        });
        if ($most > (int) Setting::where('key', 'invoice_number')->value('value')) {
            Setting::updateOrCreate(['key' => 'invoice_number'], ['value' => $most]);
            DB::table('ext_bxmove_notes')->insert(['run_id' => $run->id, 'kind' => 'bills', 'old' => '', 'weight' => 'hint', 'text' => 'New bills go on after the number '.$most.'.']);
        }
    }

    private static function back(Run $run, float $stop): void
    {
        $order = ['tickets', 'credits', 'bills', 'services', 'coupons', 'choices', 'options', 'products', 'groups', 'people', 'currencies'];
        $writer = new Writer($run, false);
        while (microtime(true) < $stop) {
            $kind = $run->kind ?? $order[0];
            $links = DB::table('ext_bxmove_links')->where(['run_id' => $run->id, 'kind' => $kind])->where('id', '<', $run->position ?: PHP_INT_MAX)->orderByDesc('id')->limit(self::MANY)->get();
            foreach ($links as $one) {
                if ($one->made && $one->new !== null) {
                    try {
                        DB::transaction(function () use ($kind, $one) {
                            self::remove($kind, $one);
                            DB::table('ext_bxmove_links')->where('id', $one->id)->delete();
                        });
                        $kind !== 'choices' && ! str_starts_with($one->old, '~') && $run->add($kind, 'gone');
                    } catch (Left|\Illuminate\Database\QueryException $e) {
                        $run->add($kind === 'choices' ? 'options' : $kind, 'kept');
                        $writer->note($kind === 'choices' ? 'options' : $kind, $one->old, $e instanceof Left ? $e->getMessage() : 'Something else in this shop needs it.', 'kept');
                    }
                }
                $run->position = $one->id;
            }
            if ($links->isEmpty()) {
                $run->position = 0;
                $next = $order[array_search($kind, $order, true) + 1] ?? null;
                if ($next === null) {
                    Files::forget($run);
                    $run->fill(['state' => 'undone', 'kind' => null, 'access' => null, 'said' => null])->save();

                    return;
                }
                $run->kind = $next;
            } else {
                $run->kind = $kind;
            }
            $run->said = null;
            $writer->flush();
            $run->save();
        }
    }

    /** Only what nobody has touched since. */
    private static function remove(string $kind, object $one): void
    {
        $id = (int) $one->new;
        $none = function (string $why, array ...$asks): void {
            foreach ($asks as [$table, $where]) {
                DB::table($table)->where($where)->exists() && throw new Left($why);
            }
        };
        if (in_array($kind, ['services', 'bills', 'tickets'], true)) {
            $now = Writer::mark($kind, (string) $id);
            if ($now === null) {
                return;
            }
            $now === $one->mark || throw new Left('Somebody has worked with it since.');
        }
        $props = fn (string $model): int => DB::table('properties')->where(['model_type' => $model, 'model_id' => $id])->delete();
        switch ($kind) {
            case 'tickets':
                DB::table('tickets')->where('id', $id)->delete();
                break;
            case 'credits':
                $sum = (float) $one->mark;
                $there = DB::table('credits')->where('id', $id)->lockForUpdate()->first();
                if ($there) {
                    round($there->amount - $sum, 2) >= 0 || throw new Left('A part of the credit is used already.');
                    round($there->amount - $sum, 2) > 0 ? DB::table('credits')->where('id', $id)->update(['amount' => round($there->amount - $sum, 2)]) : DB::table('credits')->where('id', $id)->delete();
                }
                break;
            case 'bills':
                DB::table('invoices')->where('id', $id)->delete();
                break;
            case 'services':
                $none('There are new bills or tickets for it.', ['invoice_items', ['reference_type' => Service::class, 'reference_id' => $id]], ['tickets', ['service_id' => $id]], ['service_upgrades', ['service_id' => $id]]);
                DB::table('service_configs')->where(['configurable_type' => Service::class, 'configurable_id' => $id])->delete();
                DB::table('service_cancellations')->where('service_id', $id)->delete();
                $props(Service::class);
                DB::table('services')->where('id', $id)->delete();
                break;
            case 'coupons':
                $none('Somebody uses it.', ['services', ['coupon_id' => $id]]);
                DB::table('coupons')->where('id', $id)->delete();
                break;
            case 'choices':
            case 'options':
                $none('A service uses it.', ['service_configs', ['config_option_id' => $id]], ['service_configs', ['config_value_id' => $id]]);
                $kind === 'options' && $none('It has choices that stay.', ['config_options', ['parent_id' => $id]]);
                self::plans(ConfigOption::class, $id);
                DB::table('config_options')->where('id', $id)->delete();
                break;
            case 'products':
                $none('Somebody has it.', ['services', ['product_id' => $id]]);
                self::plans(Product::class, $id);
                DB::table('config_option_products')->where('product_id', $id)->delete();
                DB::table('products')->where('id', $id)->delete();
                break;
            case 'groups':
                $none('There are products or categories in it.', ['products', ['category_id' => $id]], ['categories', ['parent_id' => $id]]);
                DB::table('categories')->where('id', $id)->delete();
                break;
            case 'people':
                $user = User::find($id);
                if ($user) {
                    $user->role_id === null || throw new Left("$user->email belongs to your team now.");
                    $none("$user->email has something in this shop.", ['services', ['user_id' => $id]], ['invoices', ['user_id' => $id]], ['tickets', ['user_id' => $id]], ['ticket_messages', ['user_id' => $id]], ['orders', ['user_id' => $id]], ['credits', ['user_id' => $id]]);
                    $props(User::class);
                    DB::table('users')->where('id', $id)->delete();
                }
                break;
            case 'currencies':
                foreach (['services', 'invoices', 'prices', 'credits', 'orders'] as $table) {
                    DB::table($table)->where('currency_code', $one->new)->exists() && throw new Left('It is used here.');
                }
                (string) config('settings.default_currency') !== $one->new || throw new Left('It is the currency of this shop.');
                DB::table('currencies')->where('code', $one->new)->delete();
                break;
        }
    }

    private static function plans(string $model, int $id): void
    {
        $plans = DB::table('plans')->where(['priceable_type' => $model, 'priceable_id' => $id])->pluck('id');
        DB::table('prices')->whereIn('plan_id', $plans)->delete();
        DB::table('plans')->whereIn('id', $plans)->delete();
    }
}
