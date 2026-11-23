<?php

namespace App\Http\Controllers;

use App\Http\Requests\CalendarWeekRequest;
use App\Http\Requests\ClearShiftRequest;
use App\Http\Requests\StoreShiftRequest;
use App\Models\MonthlyReceipt;
use App\Models\Shift;
use App\Services\CalendarWeek;
use App\Services\ShiftSchedulingService;
use App\Services\TodayInformationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ShiftCalendarController extends Controller
{
    /**
     * Render the viewed workweek, its event labels and the worker's own choices.
     * Browsing another week never changes the real date or the editable horizon.
     * Blade builds the complete grid, so reading and changing it also works without JS.
     */
    public function index(CalendarWeekRequest $request, TodayInformationService $information): View
    {
        $week = new CalendarWeek($request->validated('week'));
        $today = $week->today;
        $lastEditableDate = $today->addDays(config('shifts.booking_horizon_days'));
        $days = $week->days();
        $selections = Shift::active()->where('worker_id', $request->user()->getKey())
            ->whereBetween('shift_date', $week->dateRange())->pluck('period', 'shift_date');

        foreach ($days as $dateKey => $day) {
            $days[$dateKey]['editable'] = $day['date']->betweenIncluded($today, $lastEditableDate);
            $days[$dateKey]['selected_period'] = $selections->get($dateKey);
        }

        return view('worker.home', [
            'week' => $week,
            'days' => $days,
            'periods' => config('shifts.periods'),
            'todayInformation' => $information->forToday(),
            // Receipts follow the actual local month, never the browsed week.
            'receiptMonth' => $today->format('Y-m'),
            'receiptMonthLabel' => $today->locale('he')->translatedFormat('F Y'),
            'hasReceipts' => (bool) MonthlyReceipt::where('worker_id', $request->user()->getKey())
                ->where('month', $today->startOfMonth()->toDateString())->value('has_receipts'),
        ]);
    }

    public function store(StoreShiftRequest $request, ShiftSchedulingService $scheduling): RedirectResponse
    {
        $data = $request->validated();
        $scheduling->select($request->user(), $data['shift_date'], $data['period']);

        return redirect()->route('worker.home', ['week' => $data['week'] ?? $data['shift_date']])
            ->with('status', 'המשמרת נשמרה.');
    }

    public function destroy(ClearShiftRequest $request, ShiftSchedulingService $scheduling): RedirectResponse
    {
        $data = $request->validated();
        $scheduling->clear($request->user(), $data['shift_date']);

        return redirect()->route('worker.home', ['week' => $data['week'] ?? $data['shift_date']])
            ->with('status', 'הבחירה בוטלה. היום נשאר בלי משמרת.');
    }
}
