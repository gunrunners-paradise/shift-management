<section class="calendar-week-heading" aria-labelledby="calendar-heading">
    <h1 id="calendar-heading">{{ $heading }}</h1>
    <p>
        <time datetime="{{ $week->start->toDateString() }}">{{ $week->start->locale('he')->translatedFormat('j F Y') }}</time>
        <span aria-hidden="true">–</span>
        <span class="screen-reader-only">עד</span>
        <time datetime="{{ $week->end->toDateString() }}">{{ $week->end->locale('he')->translatedFormat('j F Y') }}</time>
    </p>
</section>
