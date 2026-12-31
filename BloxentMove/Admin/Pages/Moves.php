<?php

namespace Paymenter\Extensions\Others\BloxentMove\Admin\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Paymenter\Extensions\Others\BloxentMove\Export;
use Paymenter\Extensions\Others\BloxentMove\Files;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;
use Paymenter\Extensions\Others\BloxentMove\Mover;
use Paymenter\Extensions\Others\BloxentMove\Refused;
use Paymenter\Extensions\Others\BloxentMove\Sources\Source;

/** Bring a shop in, look at it first, take it back, or take everything out. */
class Moves extends Page
{
    protected string $view = 'bxmove::moves';

    protected static string|\BackedEnum|null $navigationIcon = 'ri-truck-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $title = 'Move';

    protected static ?string $slug = 'bloxent-move';

    #[Url]
    public string $tab = 'in';

    #[Url]
    public int $run = 0;

    public string $list = 'left';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasPermission('admin.bxmove.use');
    }

    public function mount(): void
    {
        $this->run = $this->run && Run::whereKey($this->run)->exists() ? $this->run : (int) Run::latest('id')->value('id');
    }

    private function now(): ?Run
    {
        abort_unless(self::canAccess(), 403);

        return $this->run ? Run::find($this->run) : null;
    }

    /** While somebody looks at it, the page does a part of the work itself. */
    public function work(): void
    {
        $run = $this->now();
        $run?->isWorking() && Mover::step($run, 3);
    }

    private function tell(callable $do, string $well): void
    {
        abort_unless(self::canAccess(), 403);
        try {
            $do();
            Notification::make()->title($well)->success()->send();
        } catch (Refused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        } catch (LockTimeoutException) {
            Notification::make()->title('It is in the middle of something. Try again in a moment.')->warning()->send();
        }
    }

    public function newAction(): Action
    {
        $file = fn (callable $get): bool => $get('source') === 'tables' || $get('way') === 'file';
        $base = fn (callable $get): bool => ! $file($get);

        return Action::make('new')->label('Bring in a shop')->modalHeading('Bring in a shop')->modalSubmitActionLabel('Read it')->modalWidth('3xl')
            ->steps([
                Step::make('Which shop')->schema([
                    Radio::make('source')->label('Where do you come from?')->required()->live()->default('whmcs')->options(['whmcs' => 'WHMCS', 'blesta' => 'Blesta', 'fossbilling' => 'FOSSBilling', 'paymenter' => 'Another Paymenter', 'tables' => 'Something else, with tables'])
                        ->descriptions(['tables' => 'One CSV file for each kind of thing. The empty ones are under "Take out".']),
                ]),
                Step::make('How to read it')->schema([
                    Radio::make('way')->hiddenLabel()->live()->default('file')->required()->visible(fn (callable $get): bool => $get('source') !== 'tables')->options(['file' => 'From a dump', 'base' => 'From its database'])
                        ->descriptions(['file' => 'A file that ends in .sql or .sql.gz, made with mysqldump or phpMyAdmin.', 'base' => 'When this server may reach it. It is only read, nothing there is changed.']),
                    FileUpload::make('file')->label('File')->visible($file)->storeFiles(false)->maxSize(12288)->helperText('Up to 12 MB. Bigger ones: put them into the folder storage/app/bxmove on this server, then choose them below.')
                        ->rule(fn (): \Closure => function (string $name, $value, \Closure $fail): void {
                            $value && ! preg_match('/\.(sql|sql\.gz|zip)$/i', $value->getClientOriginalName()) && $fail('The file has to end in .sql, .sql.gz or .zip.');
                        }),
                    Select::make('waiting')->label('Or a file from that folder')->visible(fn (callable $get): bool => $file($get) && Files::waiting())->options(fn (): array => Files::waiting())->native(false),
                    Grid::make(2)->visible($base)->schema([
                        TextInput::make('host')->label('Address')->placeholder('127.0.0.1')->required()->maxLength(253)->regex('/^[A-Za-z0-9.:\-\[\]]+$/'),
                        TextInput::make('port')->label('Port')->numeric()->minValue(1)->maxValue(65535)->default(3306),
                        TextInput::make('database')->label('Database')->required()->maxLength(64)->regex('/^[^;=\x00-\x1f]+$/'),
                        TextInput::make('user')->label('User')->required()->maxLength(80)->autocomplete('off'),
                        TextInput::make('password')->label('Password')->password()->revealable()->autocomplete('new-password')->columnSpanFull()->helperText('Kept encrypted, and forgotten when you finish the move. A user that may only read is enough.'),
                    ]),
                ]),
                Step::make('What moves')->schema([
                    CheckboxList::make('kinds')->label('Customers always move. And with them:')->columns(2)->options(array_diff_key(Source::KINDS, ['people' => 1, 'currencies' => 1]))->default(array_values(array_diff(array_keys(Source::KINDS), ['people', 'currencies'])))->helperText('Services need their products, so those come along.'),
                    Toggle::make('passwords')->label('Keep passwords where that is possible')->default(true)->helperText('From WHMCS, FOSSBilling and Paymenter most people sign in as before. Others choose a new one with "Forgot password".'),
                    Toggle::make('verified')->label('Their e-mail addresses count as confirmed')->default(true),
                    TextInput::make('calm')->label('Days in which no moved service is paused')->numeric()->integer()->required()->minValue(0)->maxValue(90)->default(14)->helperText('So nobody loses a server because a date or a payment is not right yet.'),
                ]),
            ])
            ->action(function (array $data): void {
                abort_unless(self::canAccess(), 403);
                $isFile = $data['source'] === 'tables' || ($data['way'] ?? '') === 'file';
                $run = Run::create(['user_id' => auth()->id(), 'source' => array_key_exists($data['source'], Source::ALL) ? $data['source'] : 'tables', 'access' => $isFile ? ['way' => 'file'] : ['way' => 'base', 'host' => $data['host'], 'port' => (int) ($data['port'] ?: 3306), 'database' => $data['database'], 'user' => $data['user'], 'password' => (string) ($data['password'] ?? '')],
                    'choices' => ['kinds' => array_values(array_intersect($data['kinds'] ?? [], array_keys(Source::KINDS))), 'passwords' => (bool) $data['passwords'], 'verified' => (bool) $data['verified'], 'calm' => (int) $data['calm']]]);
                $copy = null;
                try {
                    if ($isFile) {
                        $up = $data['file'] ?? null;
                        $up = is_array($up) ? reset($up) : $up;
                        if ($up) {
                            preg_match('/\.(sql|sql\.gz|zip)$/i', $up->getClientOriginalName(), $end);
                            $copy = Files::folder().'/up-'.$run->id.'-'.bin2hex(random_bytes(6)).strtolower($end[0] ?? '.sql');
                            copy($up->getRealPath(), $copy);
                            $up->delete();
                        }
                        $from = $copy ?? (isset(Files::waiting()[$data['waiting'] ?? '']) ? Files::folder().'/'.$data['waiting'] : throw new Refused('Choose a file, please.'));
                        set_time_limit(0);
                        Files::take($run, $from, Source::make($run->source));
                    }
                    Mover::try($run);
                } catch (Refused $e) {
                    $run->delete();
                    Notification::make()->title($e->getMessage())->danger()->send();
                    throw new Halt;
                } finally {
                    $copy && @unlink($copy);
                }
                [$this->run, $this->tab, $this->list] = [$run->id, 'in', 'left'];
            });
    }

    private function ask(string $name, string $label, string $color, array $states): Action
    {
        return Action::make($name)->label($label)->color($color)->visible(fn (): bool => in_array($this->now()?->state, $states, true));
    }

    public function tryAction(): Action
    {
        return $this->ask('try', 'Try again', 'gray', ['new', 'tried'])->action(fn () => $this->tell(fn () => Mover::try($this->now()), 'It reads the old shop. Nothing is written.'));
    }

    public function moveAction(): Action
    {
        return $this->ask('move', 'Move now', 'primary', ['tried'])->requiresConfirmation()->modalIcon('ri-truck-line')->modalHeading('Move everything now?')
            ->modalDescription('Nobody gets a letter by this, no server is made and no money is taken. You can take it back later. A copy of your database before it is still a good habit.')->modalSubmitActionLabel('Move now')
            ->action(fn () => $this->tell(fn () => Mover::move($this->now()), 'It moves. You can close this page.'));
    }

    public function newsAction(): Action
    {
        return $this->ask('news', 'Bring what is new', 'primary', ['moved'])->requiresConfirmation()->modalIcon('ri-truck-line')->modalHeading('Look into the old shop once more?')
            ->modalDescription('Only for a move from its database. New customers, services, bills and tickets come along, and those that changed there are changed here. What you changed here stays as it is.')->modalSubmitActionLabel('Bring it')
            ->action(fn () => $this->tell(fn () => Mover::move($this->now()), 'It looks for what is new.'));
    }

    public function finishAction(): Action
    {
        return $this->ask('finish', 'Finish', 'gray', ['moved'])->requiresConfirmation()->modalHeading('Is everything well?')->modalDescription('The password of the old database, or the file, is deleted here. You can still take the move back, but nothing new comes along any more.')->modalSubmitActionLabel('Finish')
            ->action(fn () => $this->tell(fn () => Mover::close($this->now()), 'Welcome to your new home.'));
    }

    public function backAction(): Action
    {
        return $this->ask('back', 'Take it back', 'danger', ['moved', 'closed'])->link()->requiresConfirmation()->modalHeading('Take the whole move back?')->modalDescription('Everything this move made is deleted here for good. What somebody has worked with since stays: a customer with a new order, a bill that was paid, a ticket with a new answer.')->modalSubmitActionLabel('Take it back')
            ->action(fn () => $this->tell(fn () => Mover::undo($this->now()), 'It goes back, one thing after the other.'));
    }

    public function haltAction(): Action
    {
        return $this->ask('halt', 'Stop', 'gray', ['trying', 'moving'])->action(fn () => $this->tell(fn () => Mover::stop($this->now()), 'Stopped.'));
    }

    public function dropAction(): Action
    {
        return $this->ask('drop', 'Remove from the list', 'danger', ['new', 'tried', 'undone', 'closed'])->link()->requiresConfirmation()->modalDescription(fn (): string => $this->now()?->state === 'closed' ? 'What moved stays in your shop. It can not be taken back with one press then.' : 'Nothing in your shop changes.')->modalSubmitActionLabel('Remove')
            ->action(function (): void {
                $run = $this->now();
                $this->tell(function () use ($run) {
                    $run->refresh()->isWorking() && throw new Refused('It is working. Stop it first.');
                    $run->delete();
                }, 'Removed');
                $this->run = (int) Run::latest('id')->value('id');
            });
    }

    public function outAction(): Action
    {
        return Action::make('out')->label('Take out')->modalHeading('Take everything out')->modalDescription('A zip with one table for each kind of thing. It holds names and addresses of your customers, so keep it safe.')->modalSubmitActionLabel('Download')
            ->schema([
                CheckboxList::make('kinds')->label('What')->columns(2)->options(Source::KINDS)->default(array_keys(Source::KINDS))->required(),
                Toggle::make('passwords')->label('With encrypted passwords')->helperText('Only needed for a move into another Paymenter.'),
            ])
            ->action(function (array $data) {
                abort_unless(self::canAccess(), 403);
                set_time_limit(0);
                try {
                    return response()->download(Export::make($data['kinds'], (bool) ($data['passwords'] ?? false)), 'shop-'.now()->toDateString().'.zip')->deleteFileAfterSend();
                } catch (Refused $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    throw new Halt;
                }
            });
    }

    public function blank()
    {
        abort_unless(self::canAccess(), 403);

        return response()->download(Export::empty(), 'empty-tables.zip')->deleteFileAfterSend();
    }

    /** The whole list, for people who like to work through it in a table. */
    public function notes()
    {
        $run = $this->now() ?? abort(404);
        $weight = in_array($this->list, ['left', 'note', 'kept', 'fresh'], true) ? $this->list : 'left';

        return response()->streamDownload(function () use ($run, $weight) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['kind', 'number in the old shop', 'what'], ',', '"', '');
            foreach (DB::table('ext_bxmove_notes')->where(['run_id' => $run->id, 'weight' => $weight])->orderBy('id')->lazy(1000) as $one) {
                fputcsv($out, array_map(fn (string $is): string => preg_match('/^[=+\-@\t\r]/', $is) ? "'$is" : $is, [Source::KINDS[$one->kind] ?? $one->kind, $one->old, $one->text]), ',', '"', '');
            }
            fclose($out);
        }, "move-$run->id-$weight.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected function getViewData(): array
    {
        $run = $this->now();
        $sums = $run ? DB::table('ext_bxmove_notes')->where('run_id', $run->id)->selectRaw('weight, count(*) as n')->groupBy('weight')->pluck('n', 'weight')->all() : [];
        $lists = array_filter(['left' => 'Stays behind', 'kept' => 'Could not go back', 'note' => 'Good to know', 'fresh' => 'Need a new password'], fn (string $one): bool => isset($sums[$one]), ARRAY_FILTER_USE_KEY);
        isset($lists[$this->list]) || $this->list = (string) array_key_first($lists);
        $kinds = $run ? Mover::kinds($run) : [];
        $done = $run?->kind ? array_search($run->kind, $kinds, true) : count($kinds);

        return ['now' => $run, 'runs' => Run::latest('id')->limit(12)->get(['id', 'source', 'state', 'created_at']), 'names' => array_map(fn (string $class): string => ucfirst($class::title()), Source::ALL), 'kinds' => $kinds, 'done' => $done, 'sums' => $sums, 'lists' => $lists,
            'hints' => $run ? DB::table('ext_bxmove_notes')->where(['run_id' => $run->id, 'weight' => 'hint'])->pluck('text') : [], 'rows' => $run && $lists ? DB::table('ext_bxmove_notes')->where(['run_id' => $run->id, 'weight' => $this->list])->orderBy('id')->limit(60)->get() : [],
            'words' => ['new' => ['Not read yet', 'off'], 'trying' => ['Looking at everything', 'go'], 'tried' => ['Ready to move', 'on'], 'moving' => ['Moving', 'go'], 'moved' => ['Moved', 'on'], 'closed' => ['Moved and finished', 'on'], 'undoing' => ['Going back', 'go'], 'undone' => ['Taken back', 'off']]];
    }
}
