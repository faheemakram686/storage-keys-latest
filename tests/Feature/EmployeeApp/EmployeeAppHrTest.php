<?php

namespace Tests\Feature\EmployeeApp;

use App\Models\Core\Auth\User;
use App\Models\Tenant\Leave\Leave;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use App\Notifications\Tenant\LeaveNotification;
use App\Support\LeaveCc;
use App\Support\WorkLocation;
use Illuminate\Support\Facades\Notification;
use Tests\CreatesApplication;

/**
 * Employee app attendance and leave API (routes/api.php, "Employee app v2").
 *
 * Needs the HR seed data (statuses, roles, leave types, working shift). The
 * main local database has none, so run it against a seeded copy:
 *   DB_DATABASE=storage_keys_hrtest php vendor/bin/phpunit tests/Feature/EmployeeApp
 * Without that data the tests are skipped.
 */
class EmployeeAppHrTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private User $admin;
    private User $employee;
    private User $colleague;
    private int $leaveTypeId;

    protected function setUp(): void
    {
        // Tenant models fill tenant_id only outside the console; behave like a web request.
        putenv('APP_RUNNING_IN_CONSOLE=false');
        $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';
        parent::setUp();

        // Services memoize records in a static cache that would survive between tests.
        foreach ([\App\Services\Tenant\Attendance\AttendanceService::class, \App\Services\Tenant\Leave\LeaveAssignService::class] as $class) {
            $prop = (new \ReflectionClass($class))->getProperty('memoized');
            $prop->setAccessible(true);
            $prop->setValue(null, []);
        }

        if (!DB::table('statuses')->where('type', 'leave')->exists() || !DB::table('working_shifts')->exists()) {
            $this->markTestSkipped('Needs the HR seed data: DB_DATABASE=storage_keys_hrtest.');
        }

        $this->admin = User::query()->whereHas('roles', fn ($q) => $q->where('is_admin', 1))->orderBy('id')->firstOrFail();
        $employeeRole = DB::table('roles')->where('name', 'Employee')->value('id');
        $this->employee = $this->makeEmployee('emp', $employeeRole);
        $this->colleague = $this->makeEmployee('col', $employeeRole);

        $this->leaveTypeId = (int) DB::table('leave_types')->where('type', 'paid')->orderBy('id')->value('id');
        [$start, $end] = [Carbon::now()->startOfYear(), Carbon::now()->endOfYear()];
        foreach ([$this->employee, $this->colleague] as $user) {
            DB::table('user_leaves')->insert([
                'user_id' => $user->id, 'leave_type_id' => $this->leaveTypeId, 'amount' => 10,
                'start_date' => $start, 'end_date' => $end, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @test */
    public function punch_in_and_out_return_the_date_and_time()
    {
        Sanctum::actingAs($this->employee);
        $today = Carbon::now('Asia/Dubai')->toDateString();

        $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertOk()
            ->assertJsonPath('data.date', $today)
            ->assertJsonPath('data.punched_in', false);

        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', ['today' => now()->toDateString(), 'note' => 'in'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.punch_in.date', $today)
            ->assertJsonPath('data.punch_in.day', Carbon::now('Asia/Dubai')->locale('en')->dayName)
            ->assertJsonPath('data.punch_in.timezone', 'Asia/Dubai');

        $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertOk()
            ->assertJsonPath('data.punched_in', true)
            ->assertJsonPath('data.punch_in.date', $today);

        $this->postJson('/api/punch-Out?timeZone=Asia/Dubai', ['note' => 'out'])
            ->assertOk()
            ->assertJsonPath('data.punch_out.date', $today);

        $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertOk()
            ->assertJsonPath('data.punched_in', false)
            ->assertJsonCount(1, 'data.punches');
    }

    /** @test */
    public function an_employee_adds_attendance_for_an_earlier_date_but_not_for_someone_else()
    {
        Sanctum::actingAs($this->employee);
        $date = $this->pastWeekday(3);

        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'date' => $date, 'in_time' => '09:00', 'out_time' => '18:00', 'note' => 'Forgot to punch',
        ])->assertOk()
            ->assertJsonPath('data.punch_in.date', $date)
            ->assertJsonPath('data.punch_in.time', '09:00')
            ->assertJsonPath('data.punch_out.time', '18:00');

        $this->assertDatabaseHas('attendances', ['user_id' => $this->employee->id, 'in_date' => $date]);

        // Not for a colleague, on the new and on the old endpoint.
        $this->postJson('/api/attendance/manual', [
            'employee_id' => $this->colleague->id, 'date' => $date, 'in_time' => '09:00', 'out_time' => '18:00', 'note' => 'x',
        ])->assertStatus(403);
        $this->postJson('/api/attendanceRequest', [
            'employee_id' => $this->colleague->id, 'in_date' => $date, 'in_time' => $date . ' 05:00:00', 'out_time' => $date . ' 14:00:00', 'note' => 'x',
        ])->assertStatus(403);
        $this->getJson('/api/attendance/employees')->assertStatus(403);

        // A future date is refused.
        $this->postJson('/api/attendance/manual', [
            'date' => now()->addDays(2)->toDateString(), 'in_time' => '09:00', 'out_time' => '18:00', 'note' => 'x',
        ])->assertStatus(422);
    }

    /** @test */
    public function an_admin_adds_approved_attendance_for_an_employee()
    {
        Sanctum::actingAs($this->admin);
        $date = $this->pastWeekday(2);

        $list = $this->getJson('/api/attendance/employees')->assertOk()->json('data');
        $this->assertContains($this->employee->id, array_column($list, 'id'));

        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'employee_id' => $this->employee->id, 'date' => $date, 'in_time' => '08:30', 'out_time' => '17:30', 'note' => 'Added by admin',
        ])->assertOk()->assertJsonPath('data.approval', 'approved');

        $approved = DB::table('statuses')->where('type', 'attendance')->where('name', 'status_approve')->value('id');
        $this->assertDatabaseHas('attendances', ['user_id' => $this->employee->id, 'in_date' => $date, 'status_id' => $approved]);
    }

    /** @test */
    public function an_employee_sees_balances_applies_and_cancels_leave()
    {
        Sanctum::actingAs($this->employee);

        $type = collect($this->getJson('/api/leave/balances')->assertOk()->json('data.types'))
            ->firstWhere('leave_type_id', $this->leaveTypeId);
        $this->assertEquals(DB::table('leave_types')->where('id', $this->leaveTypeId)->value('amount'), $type['allowance']);
        $this->assertEquals(10, $type['earned']);
        $this->assertEquals(10, $type['available']);

        // Balances cover the current leave year, so the leave must fall inside it.
        $day = $this->futureWeekday(1);
        if (substr($day, 0, 4) !== Carbon::now('Asia/Dubai')->format('Y')) {
            $this->markTestSkipped('No working day left in this leave year.');
        }
        $applied = $this->postJson('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day', 'date' => $day, 'note' => 'Family event',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.start_date', $day)
            ->json('data');

        $type = collect($this->getJson('/api/leave/balances')->json('data.types'))->firstWhere('leave_type_id', $this->leaveTypeId);
        $this->assertEquals(1, $type['pending']);
        $this->assertEquals(9, $type['available']);

        $this->getJson('/api/leave/history?status=pending')->assertOk()->assertJsonPath('data.0.id', $applied['id']);

        // Not on behalf of a colleague without "assign_leaves".
        $this->postJson('/api/leave/apply', [
            'employee_id' => $this->colleague->id, 'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day', 'date' => $day, 'note' => 'x',
        ])->assertStatus(403);
        $this->getJson('/api/leave/requests')->assertStatus(403);

        $this->postJson("/api/leave/{$applied['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');

        $type = collect($this->getJson('/api/leave/balances')->json('data.types'))->firstWhere('leave_type_id', $this->leaveTypeId);
        $this->assertEquals(1, $type['canceled']);
        $this->assertEquals(0, $type['rejected']);
        $this->assertEquals(0, $type['pending']);
        $this->assertEquals(10, $type['available']);
        $this->assertEquals(10, $type['earned']);
    }

    /** @test */
    public function an_admin_applies_on_behalf_and_approves_requests()
    {
        // The employee asks for two days.
        Sanctum::actingAs($this->employee);
        $request = $this->postJson('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'multi_day',
            'start_date' => $this->futureWeekday(8), 'end_date' => $this->futureWeekday(9), 'note' => 'Trip',
        ])->assertCreated()->json('data');

        Sanctum::actingAs($this->admin);

        // Apply On Behalf of the colleague: approved at once.
        $this->postJson('/api/leave/apply', [
            'employee_id' => $this->colleague->id, 'leave_type_id' => $this->leaveTypeId,
            'leave_duration' => 'first_half', 'date' => $this->futureWeekday(6), 'note' => 'Doctor',
        ])->assertCreated()->assertJsonPath('data.status', 'approved');

        $pending = $this->getJson('/api/leave/requests')->assertOk()->json('data');
        $this->assertContains($request['id'], array_column($pending, 'id'));

        $this->postJson("/api/leave/{$request['id']}/status", ['status' => 'approved', 'note' => 'OK'])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->getJson('/api/leave/balances?employee_id=' . $this->colleague->id)->assertOk();
    }

    /** @test */
    public function the_calendar_shows_each_day_with_swipes_and_holidays()
    {
        $date = $this->pastWeekday(2);
        $month = substr($date, 0, 7);
        $holiday = Carbon::parse($date)->day === 1 ? $month . '-02' : $month . '-01';
        DB::table('holidays')->insert(['name' => 'Test Day', 'start_date' => $holiday, 'end_date' => $holiday, 'repeats_annually' => 0, 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'employee_id' => $this->employee->id, 'date' => $date, 'in_time' => '08:30', 'out_time' => '17:30', 'note' => 'Added by admin',
        ])->assertOk();

        Sanctum::actingAs($this->employee);
        $data = $this->getJson("/api/attendance/calendar?month={$month}&timeZone=Asia/Dubai")->assertOk()->json('data');
        $days = collect($data['days'])->keyBy('date');

        $this->assertSame(Carbon::parse($date)->daysInMonth, count($data['days']));
        $this->assertSame('present', $days[$date]['status']);
        $this->assertSame('08:30', $days[$date]['first_in']['time']);
        $this->assertSame('17:30', $days[$date]['last_out']['time']);
        $this->assertSame('09:00', $days[$date]['worked']);
        $this->assertCount(1, $days[$date]['swipes']);
        $this->assertSame('holiday', $days[$holiday]['status']);
        $this->assertSame('Test Day', $days[$holiday]['holiday']);
        $this->assertGreaterThanOrEqual(1, $data['summary']['present']);

        $this->getJson('/api/attendance/calendar?month=2026-13')->assertStatus(422);
    }

    /** @test */
    public function who_is_in_lists_colleagues_who_punched_in()
    {
        Sanctum::actingAs($this->employee);
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', ['today' => now()->toDateString(), 'note' => 'in'])->assertOk();

        Sanctum::actingAs($this->colleague);
        $data = $this->getJson('/api/attendance/who-is-in?timeZone=Asia/Dubai')->assertOk()->json('data');

        $this->assertContains($this->employee->id, array_column($data['in'], 'id'));
        $this->assertContains($this->colleague->id, array_column($data['not_in'], 'id'));
        $this->assertSame(count($data['in']), $data['counts']['in']);
    }

    /** @test */
    public function holidays_list_the_year()
    {
        $year = (int) Carbon::now('Asia/Dubai')->year;
        DB::table('holidays')->insert(['name' => 'Founders Day', 'start_date' => "{$year}-12-02", 'end_date' => "{$year}-12-03", 'repeats_annually' => 0, 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('holidays')->insert(['name' => 'One Day', 'start_date' => "{$year}-03-10", 'end_date' => null, 'repeats_annually' => 0, 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($this->employee);
        $list = collect($this->getJson("/api/holidays?year={$year}")->assertOk()->json('data.holidays'))->keyBy('name');

        $this->assertSame(2, $list['Founders Day']['days']);
        $this->assertSame("{$year}-03-10", $list['One Day']['end_date']);
    }

    /** @test */
    public function an_employee_sees_only_their_own_payslips()
    {
        $sent = DB::table('statuses')->where('type', 'payslip')->where('name', 'status_sent')->value('id');
        $payrunStatus = DB::table('statuses')->where('type', 'payrun')->where('name', 'status_sent')->value('id');
        $payrun = DB::table('payruns')->insertGetId(['name' => 'Test run', 'uid' => uniqid(), 'status_id' => $payrunStatus, 'data' => json_encode(['period' => 'monthly', 'consider_type' => 'none', 'consider_overtime' => false]), 'followed' => 'settings', 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $slip = fn ($user) => DB::table('payslips')->insertGetId([
            'user_id' => $user->id, 'status_id' => $sent, 'payrun_id' => $payrun, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30',
            'net_salary' => 5000, 'basic_salary' => 5000, 'period' => 'monthly', 'consider_overtime' => 0, 'consider_type' => 'none',
            'without_beneficiary' => 1, 'tenant_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mine = $slip($this->employee);
        $theirs = $slip($this->colleague);

        Sanctum::actingAs($this->employee);
        $data = $this->getJson('/api/payslips')->assertOk()->json('data');
        $this->assertSame([$mine], array_column($data['payslips'], 'id'));
        $this->assertEquals(5000, $data['payslips'][0]['net_salary']);
        $this->assertSame('2026-11', $data['payslips'][0]['month']);
        $this->assertEquals(5000, $data['year_to_date'][0]['net_salary']);

        $this->get("/api/payslips/{$theirs}/pdf")->assertNotFound();
        $pdf = $this->get("/api/payslips/{$mine}/pdf");
        $pdf->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdf->headers->get('content-type')));
    }

    /** @test */
    public function leave_accepts_a_phone_photo_bigger_than_2mb()
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::fake('local');
        Sanctum::actingAs($this->employee);
        $day = $this->futureWeekday(1);
        if (substr($day, 0, 4) !== Carbon::now('Asia/Dubai')->format('Y')) {
            $this->markTestSkipped('No working day left in this leave year.');
        }

        $this->post('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day', 'date' => $day, 'note' => 'Medical',
            'attachments' => [\Illuminate\Http\UploadedFile::fake()->create('certificate.heic', 4000, 'image/heic')],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(1, 'data.attachments');

        $this->post('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day', 'date' => $day, 'note' => 'Too big',
            'attachments' => [\Illuminate\Http\UploadedFile::fake()->create('big.pdf', 11000, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    /** @test */
    public function a_rejected_leave_shows_in_the_balance_and_history()
    {
        $day = $this->futureWeekday(1);
        if (substr($day, 0, 4) !== Carbon::now('Asia/Dubai')->format('Y')) {
            $this->markTestSkipped('No working day left in this leave year.');
        }
        Sanctum::actingAs($this->employee);
        $id = $this->postJson('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day', 'date' => $day, 'note' => 'Trip',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/leave/{$id}/status", ['status' => 'rejected', 'note' => 'Busy week'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        Sanctum::actingAs($this->employee);
        $type = collect($this->getJson('/api/leave/balances')->json('data.types'))->firstWhere('leave_type_id', $this->leaveTypeId);
        $this->assertEquals(1, $type['rejected']);
        $this->assertEquals(0, $type['pending']);
        $this->assertEquals(10, $type['available']);
        $this->getJson('/api/leave/history?status=rejected')->assertOk()->assertJsonPath('data.0.id', $id);
    }

    /** @test */
    public function a_forgotten_punch_out_does_not_block_a_later_manual_entry()
    {
        // The employee punched in 10 days ago and never punched out.
        $this->openPunch($this->employee, Carbon::now('UTC')->subDays(10)->setTime(5, 0));
        $date = $this->pastWeekday(2);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'employee_id' => $this->employee->id, 'date' => $date, 'in_time' => '09:00', 'out_time' => '18:00', 'note' => 'Added by admin',
        ])->assertOk()->assertJsonPath('data.approval', 'approved');

        // The old endpoint the app uses as well.
        $other = $this->pastWeekday(3);
        $this->postJson('/api/attendanceRequest', [
            'employee_id' => $this->employee->id, 'in_date' => $other,
            'in_time' => $other . ' 05:00:00', 'out_time' => $other . ' 14:00:00', 'note' => 'Added by admin',
        ])->assertOk();
    }

    /** @test */
    public function a_punch_still_open_today_blocks_an_entry_after_it()
    {
        $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        $today = Carbon::now('UTC')->toDateString();

        Sanctum::actingAs($this->admin);
        $r = $this->postJson('/api/attendanceRequest', [
            'employee_id' => $this->employee->id, 'in_date' => $today,
            'in_time' => Carbon::now('UTC')->subHours(2)->format('Y-m-d H:i:s'),
            'out_time' => Carbon::now('UTC')->subHour()->format('Y-m-d H:i:s'), 'note' => 'x',
        ]);
        $r->assertJsonPath('message', 'Employee is punched In in previous date.');
    }

    private function openPunch(User $user, Carbon $in): void
    {
        $approved = DB::table('statuses')->where('type', 'attendance')->where('name', 'status_approve')->value('id');
        $attendanceId = DB::table('attendances')->insertGetId([
            'user_id' => $user->id, 'in_date' => $in->toDateString(), 'status_id' => $approved,
            'tenant_id' => DB::table('departments')->value('tenant_id'),
            'working_shift_id' => DB::table('working_shifts')->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('attendance_details')->insert([
            'attendance_id' => $attendanceId, 'in_time' => $in->format('Y-m-d H:i:s'), 'out_time' => null,
            'status_id' => $approved, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @test */
    public function the_employee_is_punched_out_after_leaving_the_work_location_for_the_grace_time()
    {
        // Head Office in Dubai, 200 m radius, 10 minutes grace, for everyone.
        WorkLocation::save([['name' => 'Head Office', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => true]]);
        $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);
        $at = fn (int $minutesAgo) => Carbon::now('Asia/Dubai')->subMinutes($minutesAgo)->format('Y-m-d H:i:s');
        $away = ['latitude' => 25.2148, 'longitude' => 55.2708, 'accuracy_m' => 15]; // about 1.1 km north

        $this->getJson('/api/attendance/work-location?timeZone=Asia/Dubai')->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.name', 'Head Office')->assertJsonPath('data.radius_m', 200);

        // Inside: nothing happens.
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['latitude' => 25.2049, 'longitude' => 55.2709, 'accuracy_m' => 10, 'captured_at' => $at(70)])
            ->assertOk()->assertJsonPath('data.auto_punched_out', false)->assertJsonPath('data.reason', 'inside');

        // A poor GPS fix outside is ignored.
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['accuracy_m' => 500, 'captured_at' => $at(65)] + $away)
            ->assertOk()->assertJsonPath('data.reason', 'low_accuracy');

        // First reading outside: waits for the grace time.
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(60)] + $away)
            ->assertOk()->assertJsonPath('data.auto_punched_out', false)->assertJsonPath('data.reason', 'outside_waiting');

        // Still outside 12 minutes later: punched out at the first reading outside.
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(48)] + $away)
            ->assertOk()
            ->assertJsonPath('data.auto_punched_out', true)
            ->assertJsonPath('data.reason', 'left_work_location')
            ->assertJsonPath('data.punch_out.time', Carbon::now('Asia/Dubai')->subMinutes(60)->format('H:i'));

        $today = $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertOk()->assertJsonPath('data.punched_in', false)->json('data.punches');
        $this->assertTrue(collect($today)->contains(fn ($p) => $p['auto_punched_out'] && $p['reason'] === 'left_work_location'));

        // Once out, later events do nothing.
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(30)] + $away)
            ->assertOk()->assertJsonPath('data.reason', 'not_punched_in');
    }

    /** @test */
    public function coming_back_inside_restarts_the_grace_time_and_a_site_that_is_off_does_nothing()
    {
        WorkLocation::save([['name' => 'Warehouse', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => true]]);
        $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);
        $at = fn (int $minutesAgo) => Carbon::now('Asia/Dubai')->subMinutes($minutesAgo)->format('Y-m-d H:i:s');
        $away = ['latitude' => 25.2148, 'longitude' => 55.2708];
        $home = ['latitude' => 25.2048, 'longitude' => 55.2708];

        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(40)] + $away)->assertJsonPath('data.reason', 'outside_waiting');
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(35)] + $home)->assertJsonPath('data.reason', 'inside');
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(30)] + $away)->assertJsonPath('data.reason', 'outside_waiting');
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(25)] + $away)->assertJsonPath('data.auto_punched_out', false);

        // The admin switches the site off: events are ignored.
        WorkLocation::save([['id' => 1, 'name' => 'Warehouse', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => false]]);
        $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', ['captured_at' => $at(5)] + $away)->assertJsonPath('data.reason', 'no_work_location');
        $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertJsonPath('data.punched_in', true);
    }

    /** @test */
    public function the_work_locations_page_saves_sites_per_department()
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $sales = $this->makeDepartment('Sales', null);
        $this->actingAs($this->admin)->get('/admin/work-locations')->assertOk()->assertSee('Work locations');
        $this->actingAs($this->admin)->post('/admin/work-locations', ['sites' => [
            ['id' => 0, 'name' => 'Sales Office', 'latitude' => '25.30', 'longitude' => '55.40', 'radius_m' => 300, 'grace_minutes' => 5, 'enabled' => '1', 'department_ids' => [$sales]],
            ['id' => 0, 'name' => '', 'latitude' => '', 'longitude' => ''],
        ]])->assertRedirect('/admin/work-locations');

        $sites = WorkLocation::all();
        $this->assertCount(1, $sites);
        $this->assertSame([$sales], $sites[0]['department_ids']);
        $this->assertTrue($sites[0]['enabled']);
        $this->assertNull(WorkLocation::forEmployee($this->employee)); // the employee is not in Sales
    }

    /** @test */
    public function an_admins_own_leave_waits_for_their_manager_and_cc_is_notified()
    {
        Notification::fake();
        $managerRole = DB::table('roles')->where('name', 'Manager')->value('id');
        $khulfan = $this->makeEmployee('khu', $managerRole);
        $management = $this->makeDepartment('Management', $khulfan->id);
        $this->moveTo($this->admin, $management);
        $this->moveTo($this->colleague, $management);
        LeaveCc::save([$management => [$this->admin->id, $this->colleague->id]]);
        $this->giveLeave($this->admin);

        // The admin applies: pending, not approved at once.
        Sanctum::actingAs($this->admin);
        $id = $this->postJson('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day',
            'date' => $this->futureWeekday(10), 'note' => 'Family',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        // Khulfan is asked, the colleague is copied, the admin is not copied on their own leave.
        Notification::assertSentTo($khulfan, LeaveNotification::class);
        Notification::assertSentTo($this->colleague, LeaveNotification::class);
        Notification::assertNotSentTo($this->admin, LeaveNotification::class);

        // The admin cannot approve their own leave.
        $this->postJson("/api/leave/{$id}/status", ['status' => 'approved', 'note' => 'mine'])->assertStatus(422);
        $this->assertSame('pending', $this->statusOf($id));

        // Khulfan approves it, and the colleague is copied on the decision.
        Notification::fake();
        Sanctum::actingAs($khulfan);
        $this->postJson("/api/leave/{$id}/status", ["status" => "approved", "note" => "Enjoy"])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        Notification::assertSentTo($this->colleague, LeaveNotification::class);
    }

    /** @test */
    public function an_admin_with_nobody_above_is_still_approved_at_once()
    {
        $solo = $this->makeDepartment('Owners', $this->admin->id);
        $this->moveTo($this->admin, $solo);
        $this->giveLeave($this->admin);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/leave/apply', [
            'leave_type_id' => $this->leaveTypeId, 'leave_duration' => 'single_day',
            'date' => $this->futureWeekday(11), 'note' => 'Day off',
        ])->assertCreated()->assertJsonPath('data.status', 'approved');
    }

    /** @test */
    public function the_cc_page_saves_who_is_copied()
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $sales = $this->makeDepartment('Sales', $this->employee->id);
        $this->actingAs($this->admin)->get('/admin/leave-cc')->assertOk()->assertSee('Sales');
        $this->actingAs($this->admin)->post('/admin/leave-cc', ['cc' => [$sales => [$this->colleague->id]]])
            ->assertRedirect('/admin/leave-cc');
        $this->assertSame([$this->colleague->id], LeaveCc::all()[$sales]);
        $this->assertSame([], LeaveCc::forEmployee($this->colleague->id));
    }

    private function makeDepartment(string $name, ?int $managerId, ?int $parentId = null): int
    {
        $main = DB::table('departments')->orderBy('id')->first();

        return (int) DB::table('departments')->insertGetId([
            'name' => $name . ' ' . uniqid(), 'tenant_id' => $main->tenant_id, 'status_id' => $main->status_id,
            'manager_id' => $managerId, 'department_id' => $parentId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function moveTo(User $user, int $departmentId): void
    {
        DB::table('department_user')->where('user_id', $user->id)->whereNull('end_date')->update(['end_date' => now()->subDay()]);
        DB::table('department_user')->insert(['user_id' => $user->id, 'department_id' => $departmentId, 'start_date' => now()->subDay()]);
    }

    private function giveLeave(User $user): void
    {
        DB::table('user_leaves')->insert([
            'user_id' => $user->id, 'leave_type_id' => $this->leaveTypeId, 'amount' => 10,
            'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function statusOf(int $leaveId): string
    {
        return (string) DB::table('leaves')->join('statuses', 'statuses.id', '=', 'leaves.status_id')
            ->where('leaves.id', $leaveId)->value('statuses.name') === 'status_pending' ? 'pending' : 'other';
    }

    protected function tearDown(): void
    {
        putenv('APP_RUNNING_IN_CONSOLE');
        unset($_ENV['APP_RUNNING_IN_CONSOLE'], $_SERVER['APP_RUNNING_IN_CONSOLE']);
        parent::tearDown();
    }

    private function makeEmployee(string $prefix, $roleId): User
    {
        $user = User::query()->forceCreate([
            'first_name' => ucfirst($prefix), 'last_name' => 'Tester',
            'email' => $prefix . uniqid() . '@example.test', 'password' => Hash::make('secret123'),
            'status_id' => DB::table('statuses')->where('type', 'user')->where('name', 'status_active')->value('id') ?? 1,
            'is_in_employee' => 1,
            'status' => 1,
        ]);
        $user->roles()->sync([$roleId]);
        $user->departments()->attach(DB::table('departments')->orderBy('id')->value('id'), ['start_date' => now()->subYear()]);
        DB::table('profiles')->insert(['user_id' => $user->id, 'employee_id' => strtoupper($prefix) . random_int(1000, 9999), 'joining_date' => now()->subYear()->toDateString(), 'gender' => 'male', 'created_at' => now(), 'updated_at' => now()]);

        return $user->fresh();
    }

    private function pastWeekday(int $daysAgo): string
    {
        $d = Carbon::now('Asia/Dubai')->subDays($daysAgo);
        while ($d->isWeekend()) {
            $d->subDay();
        }

        return $d->toDateString();
    }

    private function futureWeekday(int $daysAhead): string
    {
        $d = Carbon::now('Asia/Dubai')->addDays($daysAhead);
        while ($d->isWeekend()) {
            $d->addDay();
        }

        return $d->toDateString();
    }
}
