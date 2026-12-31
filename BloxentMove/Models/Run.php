<?php

namespace Paymenter\Extensions\Others\BloxentMove\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Paymenter\Extensions\Others\BloxentMove\Files;

/** One old shop that moves in. */
class Run extends Model
{
    /** new → trying → tried → moving → moved → closed, and back: undoing → undone */
    public const array WORKING = ['trying', 'moving', 'undoing'];

    protected $table = 'ext_bxmove_runs';

    protected $guarded = [];

    protected $hidden = ['access'];

    protected $casts = ['access' => 'encrypted:array', 'choices' => 'array', 'counts' => 'array', 'moved_at' => 'datetime', 'position' => 'integer'];

    protected static function booted(): void
    {
        static::deleting(fn (Run $run) => Files::forget($run));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function choice(string $name, mixed $else = null): mixed
    {
        return $this->choices[$name] ?? $else;
    }

    public function isWorking(): bool
    {
        return in_array($this->state, self::WORKING, true);
    }

    public function add(string $kind, string $what, int|float $more = 1): void
    {
        $all = $this->counts ?? [];
        $all[$kind][$what] = ($all[$kind][$what] ?? 0) + $more;
        $this->counts = $all;
    }
}
