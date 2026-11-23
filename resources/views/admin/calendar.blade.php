@extends('layouts.app')

@section('title', 'לוח משמרות הצוות')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/calendar.css') }}">
@endpush

@section('content')
    @include('calendar.heading', ['heading' => 'לוח משמרות הצוות'])
    @include('calendar.navigation', ['calendarRoute' => 'admin.calendar'])

    <div class="calendar-scroll" role="region" aria-label="לוח משמרות הצוות" tabindex="0">
        <table class="shift-calendar team-calendar">
            <caption class="screen-reader-only">העובדים הרשומים לכל משמרת, בימים ראשון עד חמישי</caption>
            @include('calendar.date-headings')
            <tbody>
                @foreach ($periods as $periodCode => $period)
                    <tr>
                        @include('calendar.period-heading')
                        @foreach ($days as $day)
                            <td @class(['shift-cell', 'team-day-closed' => $day['blocked']])>
                                @if ($day['blocked'])
                                    יום סגור
                                @elseif (!empty($roster[$day['date_key']][$periodCode]))
                                    <ul class="team-shift-names" role="list">
                                        @foreach ($roster[$day['date_key']][$periodCode] as $name)
                                            <li><bdi>{{ $name }}</bdi></li>
                                        @endforeach
                                    </ul>
                                @else
                                    <span class="calendar-readonly-label">אין נרשמים</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">ניהול יום</th>
                    @foreach ($days as $day)
                        <td class="calendar-clear-cell">
                            @if ($day['date'] >= $week->today)
                                <a class="calendar-clear-button team-day-action"
                                   href="{{ route('admin.calendar', ['week' => $week->start->toDateString(), 'day' => $day['date_key']]) }}#manage-day"
                                   aria-label="{{ $day['blocked'] ? 'פתיחת יום' : 'סגירת יום' }} {{ $day['weekday'] }}, {{ $day['date']->format('d/m/Y') }}">
                                    {{ $day['blocked'] ? 'פתיחת יום' : 'סגירת יום' }}
                                </a>
                            @else
                                <span class="calendar-readonly-label">לקריאה בלבד</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>

    @if ($selectedDay)
        @php
            $reopening = $selectedDay['blocked'];
            $actionLabel = $reopening ? 'פתיחת יום' : 'סגירת יום';
            $dateKey = $selectedDay['date_key'];
        @endphp
        <x-panel id="manage-day" class="team-day-panel" heading-id="manage-day-heading"
                 :title="$actionLabel.' '.$selectedDay['weekday'].', '.$selectedDay['date']->format('d/m/Y')">
            <form method="POST" action="{{ $reopening ? route('admin.blocks.destroy', ['date' => $dateKey]) : route('admin.blocks.store') }}">
                @csrf
                <input type="hidden" name="calendar_week" value="{{ $week->start->toDateString() }}">
                @if ($reopening)
                    @method('DELETE')
                    @if ($selectedDay['block_reason'] !== null)
                        <p>סיבת הסגירה: <bdi>{{ $selectedDay['block_reason'] }}</bdi></p>
                    @endif
                    <label class="confirmation-label">
                        <input type="checkbox" name="confirm_unblock" value="1" required>
                        <span>אני מאשר/ת לפתוח את היום להרשמה מחדש. משמרות והזמנות עמדה שבוטלו לא ישוחזרו.</span>
                    </label>
                @else
                    <input type="hidden" name="shift_date" value="{{ $dateKey }}">
                    <x-field name="reason" label="סיבת הסגירה (לא חובה)" :value="old('reason')" maxlength="150" />
                    <label class="confirmation-label">
                        <input type="checkbox" name="confirm_block" value="1" required>
                        <span>אני מאשר/ת לבטל את כל המשמרות והזמנות העמדה בתאריך זה ולחסום הרשמה למשמרות והזמנת עמדות עד לפתיחת היום מחדש.</span>
                    </label>
                @endif
                <div class="team-day-form-actions">
                    <x-button :variant="$reopening ? 'primary' : 'danger'">{{ $actionLabel }}</x-button>
                    <a class="button button--secondary" href="{{ route('admin.calendar', ['week' => $week->start->toDateString()]) }}">ביטול</a>
                </div>
            </form>
        </x-panel>
    @endif
@endsection
