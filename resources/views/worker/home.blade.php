@extends('layouts.app')

@section('title', 'לוח משמרות')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/calendar.css') }}">
    <link rel="stylesheet" href="{{ asset('css/today.css') }}">
    <link rel="stylesheet" href="{{ asset('css/receipts.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('js/calendar.js') }}" defer></script>
    <script src="{{ asset('js/today.js') }}" defer></script>
@endpush

@section('content')
    @include('calendar.heading', ['heading' => 'לוח המשמרות שלי'])

    <ul class="calendar-legend" aria-label="מקרא מצבי המשמרות">
        <li><span class="calendar-swatch calendar-swatch--selected" aria-hidden="true"></span>משמרת נבחרה</li>
        <li><span class="calendar-swatch" aria-hidden="true"></span>בלי משמרת</li>
        <li><span class="calendar-swatch calendar-swatch--alternative" aria-hidden="true"></span>החלפת משמרת</li>
        <li><span class="calendar-swatch calendar-swatch--blocked" aria-hidden="true"></span>יום חסום</li>
    </ul>

    @include('calendar.navigation', ['calendarRoute' => 'worker.home'])

    <p id="calendar-help" class="calendar-help">בחרו משמרת חממה אחת לכל יום. בחירה אחרת מחליפה את המשמרת הקיימת. ניתן לשנות מהיום ועד {{ config('shifts.booking_horizon_days') }} ימים קדימה, ולאורך כל היום הנוכחי.</p>

    <div class="calendar-scroll" role="region" aria-label="לוח משמרות שבועי" tabindex="0">
        <table class="shift-calendar" aria-describedby="calendar-help">
            <caption class="screen-reader-only">חמש אפשרויות משמרת בימים ראשון עד חמישי. הלוח מציג את הבחירות שלך בלבד.</caption>
            @include('calendar.date-headings')
            <tbody>
                @foreach ($periods as $periodCode => $period)
                    <tr>
                        @include('calendar.period-heading')
                        @foreach ($days as $day)
                            <td class="shift-cell">
                                <x-shift-slot :day="$day" :period="$period" :period-code="$periodCode" :week="$week->start->toDateString()" />
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">ביטול בחירה</th>
                    @foreach ($days as $day)
                        <td class="calendar-clear-cell">
                            @if ($day['editable'] && ! $day['blocked'])
                                <form id="clear-shift-{{ $day['date_key'] }}" method="POST" action="{{ route('worker.shifts.destroy', ['date' => $day['date_key']]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="week" value="{{ $week->start->toDateString() }}">
                                    <button class="calendar-clear-button" type="submit" aria-label="בלי משמרת ביום {{ $day['weekday'] }}, {{ $day['date']->format('d/m/Y') }}">בלי משמרת</button>
                                </form>
                            @elseif ($day['blocked'])
                                <span class="calendar-readonly-label">יום חסום</span>
                            @else
                                <span class="calendar-readonly-label">לקריאה בלבד</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>

    <p class="calendar-footer-note">הלוח מציג משמרות מתוכננות. תאריכי עבר ותאריכים שמעבר לטווח ההרשמה זמינים לקריאה בלבד.</p>

    {{-- Receipts come first below the calendar, before notices and team information. --}}
    @include('worker.receipts')
    @include('worker.today')

    <dialog id="shift-dialog" class="shift-dialog" aria-labelledby="shift-dialog-heading" aria-describedby="shift-dialog-description">
        <h2 id="shift-dialog-heading">בחירת משמרת</h2>
        <p id="shift-dialog-description" data-shift-description></p>
        <p class="shift-dialog-hint">ניתן לבחור משמרת אחת לכל יום. בחירה חדשה מחליפה את הקודמת.</p>
        <div class="shift-dialog-actions">
            <button class="shift-dialog-office" type="button" data-confirm-shift>משמרת חממה</button>
            <button class="button button--secondary" type="button" data-clear-shift>בלי משמרת</button>
            <button class="button button--secondary" type="button" data-dismiss-shift>ביטול</button>
        </div>
    </dialog>
@endsection
