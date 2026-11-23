<colgroup>
    <col class="shift-label-column">
    <col span="5">
</colgroup>
<thead>
    <tr class="calendar-weekdays">
        <th scope="col">משמרת</th>
        @foreach ($days as $day)
            <th scope="col">{{ $day['weekday'] }}</th>
        @endforeach
    </tr>
    <tr class="calendar-dates">
        <th scope="row">תאריך</th>
        @foreach ($days as $day)
            <th @class(['calendar-date', 'calendar-date--today' => $day['is_today']])>
                @if ($day['is_today'])
                    <span class="calendar-today-label">היום</span>
                @endif
                <time datetime="{{ $day['date_key'] }}">{{ $day['date']->format('d/m') }}</time>
                @if ($day['events'] !== [])
                    <ul class="calendar-date-events" role="list" aria-label="אירועים ליום זה">
                        @foreach ($day['events'] as $event)
                            <li class="calendar-date-event">
                                <span class="calendar-date-event-kind">{{ $event->kindLabel() }}</span>
                                <bdi>{{ $event->title }}</bdi>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </th>
        @endforeach
    </tr>
</thead>
