<th scope="row" class="shift-row-heading" aria-label="{{ $period['label'] }}">
    @if ($periodCode === 'full')
        <span class="shift-full-label">{{ $period['label'] }}</span>
    @endif
    <span class="shift-period-time"><bdi dir="ltr">{{ $period['start'] }}–{{ $period['end'] }}</bdi></span>
    <span class="shift-period-duration">{{ $period['duration_minutes'] / 60 }} שעות</span>
</th>
