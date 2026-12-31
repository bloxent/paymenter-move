<?php

namespace Paymenter\Extensions\Others\BloxentMove;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use App\Helpers\ExtensionHelper;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Others\BloxentMove\Models\Run;

#[ExtensionMeta(
    name: 'Move',
    description: 'Move into Paymenter from WHMCS, Blesta, FOSSBilling or another Paymenter: with a trial before, and one press to take it back.',
    version: '1.0.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-move',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cmVjdCB4PSI4IiB5PSIyNiIgd2lkdGg9IjcwIiBoZWlnaHQ9IjY2IiByeD0iMTAiIGZpbGw9IiM4RTg3RTAiLz48cGF0aCBkPSJNNzggNDZoMjBhMTAgMTAgMCAwIDEgOCA0bDEyIDE2YTEwIDEwIDAgMCAxIDIgNnYyMEg3OFoiIGZpbGw9IiM1NzUxOTkiLz48cGF0aCBkPSJNODggNTZoOWE0IDQgMCAwIDEgMyAybDcgMTBIODhaIiBmaWxsPSIjRjJBQjYyIi8+PHJlY3QgeD0iMjIiIHk9IjQ2IiB3aWR0aD0iNDIiIGhlaWdodD0iMjgiIHJ4PSI2IiBmaWxsPSIjRjJBQjYyIi8+PHJlY3QgeD0iMzgiIHk9IjQ2IiB3aWR0aD0iMTAiIGhlaWdodD0iMTMiIGZpbGw9IiNDOTdGM0IiLz48Y2lyY2xlIGN4PSIzNCIgY3k9Ijk0IiByPSIxNCIgZmlsbD0iIzJCMjg1MCIvPjxjaXJjbGUgY3g9IjM0IiBjeT0iOTQiIHI9IjUiIGZpbGw9IiNDOUM1RjIiLz48Y2lyY2xlIGN4PSI5OCIgY3k9Ijk0IiByPSIxNCIgZmlsbD0iIzJCMjg1MCIvPjxjaXJjbGUgY3g9Ijk4IiBjeT0iOTQiIHI9IjUiIGZpbGw9IiNDOUM1RjIiLz48L3N2Zz4=',
)]
class BloxentMove extends Extension
{
    private const string PATH = 'extensions/Others/BloxentMove/database/migrations';

    public function getConfig($values = []): array
    {
        return [];
    }

    public function boot(): void
    {
        View::addNamespace('bxmove', __DIR__.'/resources/views');
        Event::listen('permissions', fn (): array => ['admin.bxmove.use' => 'Move: read an old shop and move it into this one']);
        // The page works on its own while somebody looks at it. This goes on when nobody does.
        Schedule::call(function (): void {
            $run = Run::whereIn('state', Run::WORKING)->oldest('id')->first();
            $run && Mover::step($run, 45);
            Files::sweep();
        })->everyMinute()->name('bxmove')->withoutOverlapping(5);
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($from = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function uninstalled(): void
    {
        Run::get()->each(fn (Run $run) => Files::forget($run));
        ExtensionHelper::rollbackMigrations(self::PATH);
    }
}
