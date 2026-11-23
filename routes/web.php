<?php

use App\Http\Controllers\Admin\BlockedDateController;
use App\Http\Controllers\Admin\CalendarEventController;
use App\Http\Controllers\Admin\DeskController;
use App\Http\Controllers\Admin\ManagerCalendarController;
use App\Http\Controllers\Admin\SignupRequestController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WorkdayReportController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\SignupController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\DeskReservationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ShiftCalendarController;
use App\Http\Controllers\TodayInformationController;
use App\Http\Controllers\WorkerReceiptController;
use App\Http\Middleware\EnsureSignupIsOpen;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
    Route::get('/signup/submitted', [SignupController::class, 'submitted'])->name('signup.submitted');

    // These routes intentionally have no navigation links. The constrained URL,
    // never a hidden input, fixes the requested role. Both pages start closed.
    Route::middleware(EnsureSignupIsOpen::class)->group(function (): void {
        Route::get('/signup/{signupRole}', [SignupController::class, 'create'])
            ->whereIn('signupRole', ['worker', 'manager'])->name('signup.create');
        Route::post('/signup/{signupRole}', [SignupController::class, 'store'])
            ->whereIn('signupRole', ['worker', 'manager'])->middleware('throttle:signup')->name('signup.store');
    });
});

Route::middleware(['auth', 'auth.session'])->group(function (): void {
    Route::get('/', [HomeController::class, 'index'])->name('home');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');
    Route::get('/avatars/{user}', [AvatarController::class, 'show'])->whereNumber('user')->name('avatars.show');

    Route::middleware('role:worker')->group(function (): void {
        Route::get('/worker/desks', [DeskReservationController::class, 'index'])->name('worker.desks.index');
        Route::post('/worker/desks/reservations', [DeskReservationController::class, 'store'])->name('worker.desks.store');
        Route::patch('/worker/desks/reservations/{reservation}', [DeskReservationController::class, 'update'])->whereNumber('reservation')->name('worker.desks.update');
        Route::delete('/worker/desks/reservations/{reservation}', [DeskReservationController::class, 'destroy'])->whereNumber('reservation')->name('worker.desks.destroy');
        Route::get('/worker', [ShiftCalendarController::class, 'index'])->name('worker.home');
        Route::get('/worker/today', TodayInformationController::class)->name('worker.today');
        Route::put('/worker/receipts', [WorkerReceiptController::class, 'update'])->name('worker.receipts.update');
        Route::post('/worker/shifts', [ShiftCalendarController::class, 'store'])->name('worker.shifts.store');
        Route::delete('/worker/shifts/{date}', [ShiftCalendarController::class, 'destroy'])->name('worker.shifts.destroy');
    });

    Route::middleware('role:manager')->group(function (): void {
        Route::get('/admin/calendar', ManagerCalendarController::class)->name('admin.calendar');
        Route::patch('/admin/signup-settings/{signupRole}', [SignupRequestController::class, 'updateSetting'])
            ->whereIn('signupRole', ['worker', 'manager'])->name('admin.signups.settings.update');
        Route::post('/admin/signup-requests/review', [SignupRequestController::class, 'review'])->name('admin.signups.review');
        Route::post('/admin/signup-requests/process', [SignupRequestController::class, 'process'])->name('admin.signups.process');
        Route::post('/admin/reports/workdays', WorkdayReportController::class)->name('admin.reports.workdays');
        Route::post('/admin/desks', [DeskController::class, 'store'])->name('admin.desks.store');
        Route::patch('/admin/desks/{desk}', [DeskController::class, 'update'])->whereNumber('desk')->name('admin.desks.update');
        Route::delete('/admin/desks/{desk}', [DeskController::class, 'destroy'])->whereNumber('desk')->name('admin.desks.destroy');
        Route::get('/admin', [UserController::class, 'index'])->name('admin.users.index');
        Route::post('/admin/users', [UserController::class, 'store'])->name('admin.users.store');
        Route::patch('/admin/users/{user}/password', [UserController::class, 'updatePassword'])->whereNumber('user')->name('admin.users.password.update');
        Route::patch('/admin/users/{user}/deactivate', [UserController::class, 'deactivate'])->name('admin.users.deactivate');
        Route::patch('/admin/users/{user}/reactivate', [UserController::class, 'reactivate'])->whereNumber('user')->name('admin.users.reactivate');
        Route::delete('/admin/users/{user}', [UserController::class, 'destroy'])->whereNumber('user')->name('admin.users.destroy');
        Route::post('/admin/blocks', [BlockedDateController::class, 'store'])->name('admin.blocks.store');
        Route::delete('/admin/blocks/{date}', [BlockedDateController::class, 'destroy'])->name('admin.blocks.destroy');
        Route::post('/admin/events', [CalendarEventController::class, 'store'])->name('admin.events.store');
        Route::patch('/admin/events/{calendarEvent}', [CalendarEventController::class, 'update'])->whereNumber('calendarEvent')->name('admin.events.update');
        Route::delete('/admin/events/{calendarEvent}', [CalendarEventController::class, 'destroy'])->whereNumber('calendarEvent')->name('admin.events.destroy');
    });
});
