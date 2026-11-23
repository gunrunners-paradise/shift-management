<nav class="calendar-navigation" aria-label="בחירת שבוע">
    <a class="button button--primary" href="{{ route($calendarRoute, ['week' => $week->start->subWeek()->toDateString()]) }}">❮ שבוע קודם</a>
    <a class="button button--primary" href="{{ route($calendarRoute, ['week' => $week->start->addWeek()->toDateString()]) }}">שבוע הבא ❯</a>
    <a class="button button--primary calendar-current-week" href="{{ route($calendarRoute) }}">השבוע הנוכחי</a>
</nav>
