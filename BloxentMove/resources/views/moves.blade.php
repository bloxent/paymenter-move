@php
    $names_ = \Paymenter\Extensions\Others\BloxentMove\Sources\Source::KINDS;
    $trial = $now && in_array($now->state, ['trying', 'tried', 'new'], true); $going = $now && in_array($now->state, ['undoing', 'undone'], true);
    $n = fn ($is) => number_format((float) $is); $counts = $now?->counts ?? [];
@endphp
<x-filament-panels::page>
@include('bxmove::kit')
<div class="bxv">
    <div class="bxv-row">
        <div class="bxv-set" role="tablist">@foreach (['in' => 'Bring in', 'out' => 'Take out'] as $key => $name)<button type="button" role="tab" class="bxv-key" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="$set('tab', '{{ $key }}')">{{ $name }}</button>@endforeach</div>
        @if ($tab !== 'out' && $now){{ $this->newAction }}@endif
    </div>
    @if ($tab === 'out')
    <div class="bxv-two">
        <section class="bxv-box"><h2>All your things as tables</h2><p class="bxv-soft">Customers, products, services, bills, credit and tickets, one CSV file for each. For your own keeping, for another program, or for a move into another Paymenter.</p><div>{{ $this->outAction }}</div></section>
        <section class="bxv-box"><h2>Empty tables</h2><p class="bxv-soft">For a shop nobody can read by itself. Fill in what you have, leave out what you have not, put the files into a zip and bring it in with "Something else, with tables". Only the column "id" is needed in each table, others point to it.</p><div><x-filament::button color="gray" wire:click="blank">Download</x-filament::button></div></section>
    </div>
    @elseif (! $now)
    <section class="bxv-box"><h2>Move in with everything you have</h2>
        <p class="bxv-soft">From WHMCS, Blesta, FOSSBilling, another Paymenter, or tables. First it only looks and tells you what would move and what would not. Then one press moves it, and another one takes it back.</p>
        <p class="bxv-soft">Your shop goes on as it is. Customers who are here already keep their account, and the old things are added to it.</p>
        <div>{{ $this->newAction }}</div>
    </section>
    @else
    @if (count($runs) > 1)
    <div class="bxv-shops">@foreach ($runs as $one)<button type="button" aria-pressed="{{ $one->id === $now->id ? 'true' : 'false' }}" wire:click="$set('run', {{ $one->id }})"><b>{{ $names[$one->source] ?? $one->source }}</b><span class="bxv-soft">{{ $one->created_at->format('j M Y') }}, {{ strtolower($words[$one->state][0]) }}</span></button>@endforeach</div>
    @endif
    <section class="bxv-box" @if ($now->isWorking()) wire:poll.2s="work" @endif>
        <div class="bxv-row"><h2>{{ $names[$now->source] ?? $now->source }}</h2><span class="bxv-state is-{{ $words[$now->state][1] }}">{{ $words[$now->state][0] }}</span></div>
        @if ($now->isWorking())
        <div>
            <p class="bxv-bar" role="progressbar" aria-valuenow="{{ $done }}" aria-valuemax="{{ count($kinds) }}"><i style="width: {{ $going ? 50 : round(($done + .5) / max(1, count($kinds)) * 100) }}%; transition: width .4s"></i></p>
            <p class="bxv-soft" style="margin-top: .5rem">{{ $names_[$now->kind] ?? 'Starting' }}{{ ! $going && $now->position ? ', '.$n($now->position).' so far' : '' }}. You can close this page, it goes on.</p>
        </div>
        @endif
        @if ($now->said)<p class="bxv-state is-no">{{ $now->said }}</p>@endif
        @if ($now->state === 'tried')<p class="bxv-soft">Nothing is written yet. This is what would happen.</p>@endif
        @if ($now->state === 'undone')<p class="bxv-soft">Your shop is as it was before{{ isset($sums['kept']) ? ', except for what somebody has worked with since' : '' }}.</p>@endif
        @if ($counts)
        <div class="bxv-wide"><table><thead><tr><th>What</th>
            @if ($going)<th class="is-sum">Gone</th><th class="is-sum">Stays</th>
            @else<th class="is-sum">{{ $trial ? 'Would move' : 'Moved' }}</th><th class="is-sum">Here already</th><th class="is-sum">Stays behind</th>@endif</tr></thead><tbody>
            @foreach ($names_ as $kind => $name)@continue(! isset($counts[$kind]))@php($c = $counts[$kind])
            <tr><td>{{ $name }}@if (! $going && ($c['fresh'] ?? 0) && $kind !== 'people')<p class="bxv-soft">{{ $n($c['fresh']) }} changed there since the last time</p>@endif</td>
            @if ($going)<td class="is-sum">{{ $n($c['gone'] ?? 0) }}</td><td class="is-sum">{{ $n($c['kept'] ?? 0) }}</td>
            @else<td class="is-sum">{{ $n($c['made'] ?? 0) }}</td><td class="is-sum">{{ $n(($c['here'] ?? 0) + ($c['same'] ?? 0)) }}</td><td class="is-sum">{{ $n($c['left'] ?? 0) }}</td>@endif</tr>
            @endforeach
        </tbody></table></div>
        @endif
        <div class="bxv-set" style="gap: .75rem">@foreach (['moveAction', 'newsAction', 'finishAction', 'tryAction', 'haltAction', 'backAction', 'dropAction'] as $one)@if ($this->{$one}->isVisible()){{ $this->{$one} }}@endif @endforeach</div>
    </section>
    @php($money = array_filter($counts['bills'] ?? [], fn ($key) => str_contains($key, ' '), ARRAY_FILTER_USE_KEY))
    @php($credit = array_filter($counts['credits'] ?? [], fn ($key) => str_starts_with($key, 'sum '), ARRAY_FILTER_USE_KEY))
    @if (! $going && ($money || $credit) && ! $now->isWorking())
    <section class="bxv-box"><h2>Sums to compare</h2><p class="bxv-soft">With tax. Look up the same numbers in the reports of your old shop. If they fit, no bill was lost.</p>
        <ul class="bxv-list">@foreach ($money as $key => $sum)@php([$state, $code] = explode(' ', $key, 2))<li><div><span>{{ ['paid' => 'Paid bills', 'open' => 'Open bills', 'cancelled' => 'Cancelled bills', 'draft' => 'Drafts'][$state] ?? $state }}</span><b>{{ number_format($sum, 2) }} {{ $code }}</b></div></li>@endforeach
        @foreach ($credit as $key => $sum)<li><div><span>Credit of customers</span><b>{{ number_format($sum, 2) }} {{ substr($key, 4) }}</b></div></li>@endforeach</ul>
    </section>
    @endif
    @if (count($hints))
    <section class="bxv-box"><h2>Before you open the doors</h2><ul class="bxv-list">@foreach ($hints as $one)<li><p class="bxv-soft">{{ $one }}</p></li>@endforeach</ul></section>
    @endif
    @if ($lists)
    <section class="bxv-box">
        <div class="bxv-row"><div class="bxv-set" role="tablist">@foreach ($lists as $key => $name)<button type="button" role="tab" class="bxv-key" aria-selected="{{ $list === $key ? 'true' : 'false' }}" wire:click="$set('list', '{{ $key }}')">{{ $name }} {{ $n($sums[$key]) }}</button>@endforeach</div><x-filament::button color="gray" size="sm" wire:click="notes">As a table</x-filament::button></div>
        <div class="bxv-wide"><table><thead><tr><th>What</th><th>Number there</th><th>{{ $list === 'fresh' ? 'Address' : 'Why' }}</th></tr></thead><tbody>
            @foreach ($rows as $one)<tr><td>{{ $names_[$one->kind] ?? $one->kind }}</td><td>{{ $one->old }}</td><td>{{ $one->text }}</td></tr>@endforeach
        </tbody></table></div>
        @if (($sums[$list] ?? 0) > count($rows))<p class="bxv-soft">The first {{ count($rows) }}. All of them are in the table.</p>@endif
    </section>
    @endif
    @endif
    @include('bxmove::by')
</div>
</x-filament-panels::page>
