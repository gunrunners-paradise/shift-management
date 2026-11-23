<?php

namespace App\Services;

use App\Models\BlockedDate;
use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** The displayed Sunday–Thursday workweek is independent of the worker booking window. */
final readonly class CalendarWeek
{
    public CarbonImmutable $today;

    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(?string $requestedDate)
    {
        $timezone = config('app.timezone');
        $this->today = CarbonImmutable::today($timezone);
        $date = $requestedDate === null ? $this->today : CarbonImmutable::createFromFormat('!Y-m-d', $requestedDate, $timezone);
        $this->start = $date->startOfWeek(CarbonInterface::SUNDAY);
        $this->end = $this->start->addDays(4);
    }

    /** Inclusive bounds for queries on local DATE columns. */
    public function dateRange(): array
    {
        return [$this->start->toDateString(), $this->end->toDateString()];
    }

    /** Read notices and closures for the viewed dates, even when browsing distant weeks. */
    public function days(): array
    {
        $blocks = [];
        foreach (BlockedDate::whereBetween('date', $this->dateRange())->get() as $block) {
            $blocks[$block->date->toDateString()] = $block;
        }

        $events = CalendarEvent::whereBetween('date', $this->dateRange())
            ->orderBy('date')->orderBy('id')->get(['id', 'date', 'title', 'kind']);
        $eventsByDate = [];
        foreach ($events as $event) {
            $eventsByDate[$event->date->toDateString()][] = $event;
        }

        $days = [];
        foreach (['ראשון', 'שני', 'שלישי', 'רביעי', 'חמישי'] as $offset => $weekday) {
            $date = $this->start->addDays($offset);
            $key = $date->toDateString();
            $days[$key] = [
                'date' => $date,
                'date_key' => $key,
                'weekday' => $weekday,
                'is_today' => $date->isSameDay($this->today),
                'blocked' => isset($blocks[$key]),
                'block_reason' => $blocks[$key]->reason ?? null,
                'events' => $eventsByDate[$key] ?? [],
            ];
        }

        return $days;
    }
}
