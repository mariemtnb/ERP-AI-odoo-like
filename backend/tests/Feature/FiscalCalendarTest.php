<?php

namespace Tests\Feature;

use App\Models\FiscalCertificate;
use App\Models\Notification;
use App\Models\TaxDeclaration;
use App\Models\User;
use App\Services\FiscalCalendarService;
use App\Services\NotificationScanner;
use App\Services\TaxDeclarationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Fiscal calendar, late penalties, attestations, scheduled scan. */
class FiscalCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        $this->travelTo('2026-06-20 09:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        // The calendar has been in use since January.
        \App\Models\FiscalObligation::query()->update(['created_at' => '2026-01-01 00:00:00']);
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    private function row(string $obligation, string $dueMonth): array
    {
        $rows = collect($this->api()->getJson('/api/v1/fiscal-calendar')->assertOk()->json('results'));

        return $rows->first(fn ($r) => $r['obligation'] === $obligation && $r['due_month'] === $dueMonth);
    }

    public function test_penalty_is_monthly_per_started_month_plus_fixed_after_60_days_and_capped(): void
    {
        $due = Carbon::parse('2026-03-28');
        // 13 days late → 1 month × 1.25 %.
        $this->assertEqualsWithDelta(12.5, FiscalCalendarService::penalty(1000, $due, Carbon::parse('2026-04-10'))['total'], 0.001);
        // 69 days late → 3 started months × 1.25 % + 3 % fixed.
        $p = FiscalCalendarService::penalty(1000, $due, Carbon::parse('2026-06-05'));
        $this->assertSame(3, $p['months']);
        $this->assertEqualsWithDelta(67.5, $p['total'], 0.001);
        // Never more than the tax itself.
        $this->assertEqualsWithDelta(100, FiscalCalendarService::penalty(100, $due, Carbon::parse('2033-01-01'))['total'], 0.001);
        // On time: nothing.
        $this->assertEqualsWithDelta(0, FiscalCalendarService::penalty(1000, $due, Carbon::parse('2026-03-28'))['total'], 0.001);
    }

    public function test_weekend_deadlines_move_to_monday(): void
    {
        // 28 March 2026 is a Saturday, 28 June 2026 a Sunday.
        $this->assertSame('2026-03-30', TaxDeclarationService::dueDate('2026-02')->toDateString());
        $this->assertSame('2026-06-29', $this->row('provisional_installment', '2026-06')['due_date']);
    }

    public function test_calendar_statuses_and_marking_done(): void
    {
        // Acompte due 29 June: 9 days left, alert window 10 → due soon.
        $this->assertSame('due_soon', $this->row('provisional_installment', '2026-06')['status']);
        // CNSS due 15 July → upcoming.
        $this->assertSame('upcoming', $this->row('cnss_quarterly', '2026-07')['status']);
        // April's monthly declaration was due 28 May and was never filed.
        $april = $this->row('monthly_declaration', '2026-05');
        $this->assertSame('2026-04', $april['subject']);
        $this->assertSame('overdue', $april['status']);

        $this->api()->postJson('/api/v1/fiscal-calendar/provisional_installment/2026-06/done',
            ['done_at' => '2026-06-21', 'amount' => 3000, 'reference' => 'Q-777'])->assertOk();
        $done = $this->row('provisional_installment', '2026-06');
        $this->assertSame('done', $done['status']);
        $this->assertSame('Q-777', $done['reference']);

        // Wrong month for the obligation, and the monthly declaration has its own flow.
        $this->api()->postJson('/api/v1/fiscal-calendar/provisional_installment/2026-05/done', ['done_at' => '2026-05-01'])->assertStatus(422);
        $this->api()->postJson('/api/v1/fiscal-calendar/monthly_declaration/2026-05/done', ['done_at' => '2026-05-01'])->assertStatus(422);

        $this->api()->deleteJson('/api/v1/fiscal-calendar/provisional_installment/2026-06/done')->assertOk();
        $this->assertSame('due_soon', $this->row('provisional_installment', '2026-06')['status']);
    }

    public function test_an_overdue_declaration_shows_its_penalty_and_a_filed_one_is_done(): void
    {
        $d = TaxDeclarationService::create('2026-04', $this->manager);
        $d->update(['data' => array_merge($d->data, ['principal' => 1000]), 'total_due' => 1000]);

        $row = $this->row('monthly_declaration', '2026-05');
        $this->assertSame('overdue', $row['status']);
        $this->assertEqualsWithDelta(12.5, $row['penalty']['total'], 0.001);   // 23 days late, 1 month

        $this->api()->getJson("/api/v1/tax-declarations/{$d->id}")->assertJsonPath('penalty_estimate.total', 12.5);

        $d->update(['status' => TaxDeclaration::STATUS_FILED, 'filed_at' => '2026-06-19']);
        $this->assertSame('done', $this->row('monthly_declaration', '2026-05')['status']);
    }

    public function test_scan_alerts_managers_once_per_deadline(): void
    {
        NotificationScanner::scan();
        NotificationScanner::scan();

        $due = Notification::where('user_id', $this->manager->id)->where('type', 'fiscal.due')
            ->where('dedupe_key', 'fiscal:due_soon:provisional_installment:2026-06')->count();
        $this->assertSame(1, $due);
        $this->assertTrue(Notification::where('user_id', $this->manager->id)->where('type', 'fiscal.overdue')
            ->where('dedupe_key', 'fiscal:overdue:monthly_declaration:2026-05')->exists());
    }

    public function test_attestations_with_expiry_alerts_and_files(): void
    {
        Storage::fake('local');
        $res = $this->api()->post('/api/v1/fiscal-certificates', [
            'type' => 'tax_clearance', 'number' => 'ASF-2026-15', 'issued_at' => '2026-03-27', 'expires_at' => '2026-06-25',
            'file' => UploadedFile::fake()->create('attestation.pdf', 30, 'application/pdf'),
        ])->assertCreated()->assertJsonPath('state', 'expiring')->assertJsonPath('days_left', 5)->assertJsonPath('has_file', true);

        $id = $res->json('id');
        $this->api()->get("/api/v1/fiscal-certificates/{$id}/file")->assertOk();

        NotificationScanner::scan();
        $this->assertTrue(Notification::where('type', 'certificate.expiring')->where('subject_id', $id)->exists());

        $this->travelTo('2026-06-30 09:00:00');
        $this->assertSame('expired', FiscalCertificate::find($id)->state());

        $this->api()->deleteJson("/api/v1/fiscal-certificates/{$id}")->assertNoContent();
    }

    public function test_only_admins_change_the_rules(): void
    {
        $id = $this->api()->getJson('/api/v1/fiscal-obligations')->assertOk()->json('results.1.id');
        $this->api()->patchJson("/api/v1/fiscal-obligations/{$id}", ['day' => 25])->assertForbidden();

        $admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->actingAs($admin, 'api')->patchJson("/api/v1/fiscal-obligations/{$id}", ['day' => 25, 'alert_days' => 3])
            ->assertOk()->assertJsonPath('day', 25);
    }

    public function test_deadlines_missed_before_the_calendar_existed_are_not_alerted(): void
    {
        \App\Models\FiscalObligation::query()->update(['created_at' => '2026-06-01 00:00:00']);
        NotificationScanner::scan();

        // April's declaration (due 28 May) predates the calendar: listed, not alerted.
        $this->assertFalse($this->row('monthly_declaration', '2026-05')['tracked']);
        $this->assertFalse(Notification::where('type', 'fiscal.overdue')->exists());
        // Upcoming deadlines are still announced.
        $this->assertTrue(Notification::where('type', 'fiscal.due')->exists());
    }

    public function test_the_scan_is_scheduled_hourly(): void
    {
        Artisan::call('schedule:list');
        $this->assertStringContainsString('notifications:scan', Artisan::output());
    }
}
