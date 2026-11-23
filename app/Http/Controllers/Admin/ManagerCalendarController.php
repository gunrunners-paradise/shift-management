<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ManagerCalendarWeekRequest;
use App\Models\Shift;
use App\Services\CalendarWeek;
use Illuminate\View\View;

class ManagerCalendarController extends Controller
{
    /** Read the roster and, when a day is selected, show its confirmation form. */
    public function __invoke(ManagerCalendarWeekRequest $request): View
    {
        $week = new CalendarWeek($request->validated('week'));
        $days = $week->days();
        $selectedDay = $days[$request->validated('day')] ?? null;

        // A worker who later left the team still belongs on past, uncancelled shifts.
        $shifts = Shift::active()->join('users', 'users.id', '=', 'shifts.worker_id')
            ->where('users.role', 'worker')->whereBetween('shift_date', $week->dateRange())
            ->orderBy('users.last_name')->orderBy('users.first_name')->orderBy('users.id')
            ->get(['shift_date', 'period', 'first_name', 'last_name']);

        $roster = [];
        foreach ($shifts as $shift) {
            $roster[$shift->shift_date->toDateString()][$shift->period][] = $shift->first_name.' '.$shift->last_name;
        }

        return view('admin.calendar', [
            'week' => $week,
            'days' => $days,
            'periods' => config('shifts.periods'),
            'roster' => $roster,
            'selectedDay' => $selectedDay && $selectedDay['date'] >= $week->today ? $selectedDay : null,
        ]);
    }
}
