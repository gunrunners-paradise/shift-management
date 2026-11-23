<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\Desk;
use App\Models\User;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesDeskReservations;
use Tests\Concerns\CreatesShiftRecords;
use Tests\TestCase;

class ManagerCalendarTest extends TestCase
{
    use CreatesDeskReservations, CreatesShiftRecords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-23 23:55', 'Asia/Jerusalem'));
    }

    public function test_only_managers_can_open_the_team_calendar_and_the_dashboard_remains_their_landing_page(): void
    {
        $calendar = route('admin.calendar');
        $this->get($calendar)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($calendar)->assertForbidden();
        $this->get(route('worker.home'))->assertOk()->assertDontSee($calendar)
            ->assertSee('בלי משמרת')->assertDontSee('סגירת יום');

        $this->flushSession();
        $this->actingAs(User::factory()->manager()->create())->get(route('home'))->assertRedirect(route('admin.users.index'));
        $this->get(route('admin.users.index'))->assertOk()->assertSee($calendar);
        $response = $this->get($calendar)->assertOk()->assertDontSee(route('worker.shifts.store'))
            ->assertDontSee(route('worker.receipts.update'))->assertDontSee('בלי משמרת');
        $page = $this->document($response->getContent());
        $this->assertCount(1, $page->query('//nav//a[@aria-current="page" and @href="'.$calendar.'"]'));
        $this->assertCount(1, $page->query('//nav//a[@aria-current="page"]'));
        $this->post(route('worker.shifts.store'), ['shift_date' => '2026-11-23', 'period' => 'full'])->assertForbidden();
    }

    public function test_roster_groups_only_uncancelled_signups_by_date_and_period_and_keeps_completed_history(): void
    {
        $manager = User::factory()->manager()->create();
        $first = User::factory()->create(['first_name' => '<Dana>', 'last_name' => 'A']);
        $sameName = User::factory()->create(['first_name' => '<Dana>', 'last_name' => 'A']);
        $last = User::factory()->create(['first_name' => 'Lee', 'last_name' => 'Z']);
        $former = User::factory()->inactive()->create();
        $this->createShiftRecord($last, '2026-11-25', '10_14');
        $this->createShiftRecord($first, '2026-11-25', '09_13', ['cancelled_at' => now()]);
        $this->createShiftRecord($first, '2026-11-25', '10_14');
        $this->createShiftRecord($sameName, '2026-11-25', '10_14');
        $this->createShiftRecord($last, '2026-11-26', 'full');
        $this->createShiftRecord($former, '2026-11-22', '09_13');
        $outside = User::factory()->create();
        $this->createShiftRecord($outside, '2026-11-29', 'full');

        $response = $this->actingAs($manager)->get(route('admin.calendar', ['week' => '2026-11-25']));
        $response->assertOk()->assertDontSee($outside->fullName())->assertSee($first->fullName())
            ->assertDontSee('<Dana>', false);
        $page = $this->document($response->getContent());
        $this->assertCount(5, $page->query('//table/tbody/tr'));
        $this->assertCount(25, $page->query('//table/tbody/tr/td'));
        $this->assertSame([$first->fullName(), $sameName->fullName(), $last->fullName()], $this->namesInCell($page, 2, 4));
        $this->assertSame([], $this->namesInCell($page, 1, 4));
        $this->assertSame([$former->fullName()], $this->namesInCell($page, 1, 1));
        $this->assertSame([$last->fullName()], $this->namesInCell($page, 5, 5));

        $this->flushSession();
        $workerPage = $this->actingAs($first)->get(route('worker.home'))->assertOk();
        $workerGrid = $this->document($workerPage->getContent())->query('//table')->item(0);
        $this->assertStringNotContainsString($last->fullName(), $workerGrid->textContent);
    }

    public function test_footer_manages_today_and_future_dates_including_weeks_beyond_worker_signup(): void
    {
        $manager = User::factory()->manager()->create();
        $this->actingAs($manager);
        $page = $this->document($this->get(route('admin.calendar'))->assertOk()->getContent());
        $this->assertCount(0, $page->query('//tfoot/tr/td[1]/a'));
        $this->assertCount(1, $page->query('//tfoot/tr/td[2]/a[contains(@href,"day=2026-11-23")]'));
        $this->assertCount(4, $page->query('//tfoot//a'));

        CalendarEvent::create(['title' => 'יום עיון', 'kind' => 'event', 'date' => '2027-02-03', 'description' => 'פרטים מלאים',
            'created_by' => $manager->id, 'updated_by' => $manager->id]);
        $response = $this->get(route('admin.calendar', ['week' => '2027-02-03', 'day' => '2027-02-03']));
        $response->assertOk()->assertSee('אירוע')->assertDontSee('פרטים מלאים');
        $page = $this->document($response->getContent());
        $this->assertCount(1, $page->query('//thead//th[time[@datetime="2027-02-03"]]//li[contains(.,"יום עיון")]'));
        $this->assertCount(5, $page->query('//tfoot//a'));
        $this->assertCount(1, $page->query('//form[@action="'.route('admin.blocks.store').'"]//input[@name="confirm_block" and @required]'));
        $this->assertCount(1, $page->query('//input[@name="calendar_week" and @value="2027-01-31"]'));
        $this->assertDatabaseMissing('blocked_dates', ['date' => '2027-02-03']);

        foreach (['2026-11-22', '2026-11-29', '2026-11-27'] as $unavailable) {
            $this->get(route('admin.calendar', ['week' => '2026-11-23', 'day' => $unavailable]))
                ->assertOk()->assertDontSee('name="confirm_block"', false);
        }
        $this->get(route('admin.calendar', ['week' => 'invalid']))->assertSessionHasErrors('week');
    }

    public function test_closing_and_reopening_from_a_browsed_week_cancels_bookings_and_allows_fresh_signups(): void
    {
        $manager = User::factory()->manager()->create();
        $worker = User::factory()->create();
        $desk = Desk::firstOrFail();
        $date = '2026-12-02';
        $week = '2026-11-29';
        $calendar = route('admin.calendar', ['week' => $week]);
        $day = route('admin.calendar', ['week' => $week, 'day' => $date]);
        $shift = $this->createShiftRecord($worker, $date, '10_14');
        $reservation = $this->createDeskReservation($worker, $desk, $date);
        $this->actingAs($manager)->from($day)->post(route('admin.blocks.store'), [
            'shift_date' => $date, 'calendar_week' => $week,
        ])->assertRedirect($day)->assertSessionHasErrors('confirm_block');
        $this->assertNull($shift->fresh()->cancelled_at);
        $this->post(route('admin.blocks.store'), [
            'shift_date' => $date, 'calendar_week' => $week, 'reason' => 'שיפוצים', 'confirm_block' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect($calendar);
        $this->assertSame('date_blocked', $shift->fresh()->cancellation_reason);
        $this->assertSame('date_blocked', $reservation->fresh()->cancellation_reason);
        $response = $this->get($day)->assertOk()->assertSee('שיפוצים')->assertSee('פתיחת יום')->assertDontSee($worker->fullName());
        $page = $this->document($response->getContent());
        $this->assertCount(5, $page->query('//tbody/tr/td[4][contains(@class,"team-day-closed")]'));
        $this->assertCount(1, $page->query('//form[@action="'.route('admin.blocks.destroy', $date).'"]//input[@name="confirm_unblock" and @required]'));

        $this->flushSession();
        $signup = ['shift_date' => $date, 'period' => 'full'];
        $deskBooking = ['desk_id' => $desk->id, 'reservation_date' => $date, 'start_time' => '09:00', 'end_time' => '10:00'];
        $this->actingAs($worker)->post(route('worker.shifts.store'), $signup)->assertSessionHasErrors('shift_date');
        $this->post(route('worker.desks.store'), $deskBooking)->assertSessionHasErrors('reservation_date');
        $this->delete(route('admin.blocks.destroy', $date), ['confirm_unblock' => 1])->assertForbidden();

        $this->flushSession();
        $this->actingAs($manager)->delete(route('admin.blocks.destroy', $date), ['calendar_week' => $week])
            ->assertSessionHasErrors('confirm_unblock');
        $this->delete(route('admin.blocks.destroy', $date), ['calendar_week' => $week, 'confirm_unblock' => 1])
            ->assertSessionHasNoErrors()->assertRedirect($calendar);
        $this->get($calendar)->assertOk()->assertDontSee($worker->fullName());
        $this->assertNotNull($shift->fresh()->cancelled_at);
        $this->assertNotNull($reservation->fresh()->cancelled_at);

        $this->flushSession();
        $this->actingAs($worker)->post(route('worker.shifts.store'), $signup)->assertSessionHasNoErrors();
        $this->post(route('worker.desks.store'), $deskBooking)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($manager)->get($calendar)->assertOk()->assertSee($worker->fullName());
    }

    public function test_a_confirmation_opened_before_local_midnight_cannot_close_yesterday(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->get(route('admin.calendar', ['day' => '2026-11-23']))->assertOk()->assertSee('name="confirm_block"', false);
        $this->travel(6)->minutes();
        $this->post(route('admin.blocks.store'), ['shift_date' => '2026-11-23', 'calendar_week' => '2026-11-22', 'confirm_block' => 1])
            ->assertSessionHasErrors('shift_date');
        $this->assertDatabaseMissing('blocked_dates', ['date' => '2026-11-23']);
    }

    private function namesInCell(DOMXPath $page, int $row, int $column): array
    {
        $names = [];
        foreach ($page->query("//tbody/tr[$row]/td[$column]/ul/li") as $entry) {
            $names[] = trim($entry->textContent);
        }

        return $names;
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
