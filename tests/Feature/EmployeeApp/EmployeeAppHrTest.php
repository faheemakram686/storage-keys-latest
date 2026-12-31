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
use App\Support\AutoPunchOut;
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

        // The attendance list shows app punches too, not only manual requests.
        $list = $this->getJson('/api/getAttendanceRequests')->assertOk()->json('data');
        $this->assertSame('punch', $list[0]['details'][0]['entry_type'] ?? null);
        $this->getJson('/api/getAttendanceRequests?requests_only=true')->assertOk()->assertJsonPath('count', 0);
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
    public function an_overlapping_entry_names_the_date_and_time_already_taken()
    {
        Sanctum::actingAs($this->employee);
        $date = $this->pastWeekday(3);

        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'date' => $date, 'in_time' => '09:00', 'out_time' => '18:00', 'note' => 'first',
        ])->assertOk();

        $when = Carbon::parse($date . ' 09:00', 'Asia/Dubai')->locale('en')->format('D, d M Y') . ', 09:00 AM to 06:00 PM';
        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'date' => $date, 'in_time' => '10:00', 'out_time' => '11:00', 'note' => 'second',
        ])->assertStatus(422)
            ->assertJsonPath('message', "Attendance already exists on {$when}. Please choose a different time.");
    }

    /** @test */
    public function the_requests_list_also_shows_cancelled_requests()
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'employee_id' => $this->employee->id, 'date' => $this->pastWeekday(2), 'in_time' => '08:30', 'out_time' => '17:30', 'note' => 'x',
        ])->assertOk();
        $this->postJson('/api/attendance/manual?timeZone=Asia/Dubai', [
            'employee_id' => $this->employee->id, 'date' => $this->pastWeekday(3), 'in_time' => '08:30', 'out_time' => '17:30', 'note' => 'y',
        ])->assertOk();

        // Cancel the first one.
        $cancel = DB::table('statuses')->where('type', 'attendance')->where('name', 'status_cancel')->value('id');
        $detailId = DB::table('attendance_details as d')->join('attendances as a', 'a.id', '=', 'd.attendance_id')
            ->where('a.user_id', $this->employee->id)->where('a.in_date', $this->pastWeekday(2))->value('d.id');
        DB::table('attendance_details')->where('id', $detailId)->update(['status_id' => $cancel]);

        Sanctum::actingAs($this->employee);
        $names = fn ($json) => collect($json['data'])->pluck('details')->flatten(1)->pluck('status.name')->sort()->values()->all();

        $all = $this->getJson('/api/getAttendanceRequests')->assertOk()->json();
        $this->assertSame(['status_approve', 'status_cancel'], $names($all));

        $this->assertSame(['status_cancel'], $names($this->getJson('/api/getAttendanceRequests?cancelled=true')->assertOk()->json()));
        $this->getJson('/api/getAttendanceRequests?rejected=true')->assertOk()->assertJsonPath('count', 0);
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
        // Balances cover the current leave year, so the leave must fall inside it.
        if (substr($this->futureWeekday(9), 0, 4) !== Carbon::now('Asia/Dubai')->format('Y')) {
            $this->markTestSkipped('No working day left in this leave year.');
        }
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

    private function headOffice(): void
    {
        WorkLocation::save([['name' => 'Head Office', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => true]]);
    }

    private function event(array $body)
    {
        return $this->postJson('/api/attendance/location-event?timeZone=Asia/Dubai', $body)->assertOk();
    }

    private function ago(int $minutes): string
    {
        return Carbon::now('Asia/Dubai')->subMinutes($minutes)->format('Y-m-d H:i:s');
    }

    private function openPunch(User $user, Carbon $in): int
    {
        $approved = DB::table('statuses')->where('type', 'attendance')->where('name', 'status_approve')->value('id');
        $attendanceId = DB::table('attendances')->insertGetId([
            'user_id' => $user->id, 'in_date' => $in->toDateString(), 'status_id' => $approved,
            'tenant_id' => DB::table('departments')->value('tenant_id'),
            'working_shift_id' => DB::table('working_shifts')->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return (int) DB::table('attendance_details')->insertGetId([
            'attendance_id' => $attendanceId, 'in_time' => $in->format('Y-m-d H:i:s'), 'out_time' => null,
            'status_id' => $approved, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @test */
    public function position_readings_punch_out_after_the_grace_time()
    {
        $this->headOffice();
        $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);
        $away = ['latitude' => 25.2148, 'longitude' => 55.2708, 'accuracy_m' => 15]; // about 1.1 km north

        $this->getJson('/api/attendance/work-location?timeZone=Asia/Dubai')->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.name', 'Head Office')->assertJsonPath('data.radius_m', 200);

        $this->event(['latitude' => 25.2049, 'longitude' => 55.2709, 'accuracy_m' => 10, 'captured_at' => $this->ago(5)])
            ->assertJsonPath('data.auto_punched_out', false)->assertJsonPath('data.reason', 'inside');
        $this->event(['accuracy_m' => 500, 'captured_at' => $this->ago(4)] + $away)->assertJsonPath('data.reason', 'low_accuracy');
        $this->event(['captured_at' => $this->ago(3)] + $away)
            ->assertJsonPath('data.reason', 'outside_waiting')->assertJsonPath('data.pending_exit', true);

        // Still outside after the grace time: the next reading closes the punch at the time they left.
        Carbon::setTestNow(Carbon::now()->addMinutes(9));
        $this->event(['captured_at' => $this->ago(1)] + $away)
            ->assertJsonPath('data.auto_punched_out', true)
            ->assertJsonPath('data.reason', 'left_work_location')
            ->assertJsonPath('data.punch_out.time', Carbon::now('Asia/Dubai')->subMinutes(12)->format('H:i'));

        $punch = collect($this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertJsonPath('data.punched_in', false)->json('data.punches'))->last();
        $this->assertTrue($punch['auto_punched_out']);
        $this->assertSame('left_work_location', $punch['reason']);
        $this->assertTrue($punch['needs_review']);

        $this->event(['captured_at' => $this->ago(0)] + $away)->assertJsonPath('data.reason', 'not_punched_in');
    }

    /** @test */
    public function one_geofence_exit_with_the_app_closed_is_finished_by_the_job()
    {
        $this->headOffice();
        $punchId = $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);

        // The phone reports leaving, without a position.
        $exit = ['event' => 'exit', 'source' => 'geofence', 'captured_at' => $this->ago(2)];
        $first = $this->event($exit)->assertJsonPath('data.reason', 'outside_waiting')->json('data');
        // The same callback again: the same answer.
        $this->assertSame($first, $this->event($exit)->json('data'));

        // Before the grace time: nothing.
        AutoPunchOut::run();
        $this->assertNull(DB::table('attendance_details')->where('id', $punchId)->value('out_time'));

        // After it: the job closes the punch at the exit time.
        AutoPunchOut::run(Carbon::now('UTC')->addMinutes(9));
        $row = DB::table('attendance_details')->where('id', $punchId)->first();
        $this->assertSame(Carbon::now('UTC')->subMinutes(2)->format('Y-m-d H:i'), substr($row->out_time, 0, 16));
        $this->assertNull($row->first_outside_at);
        $this->assertStringContainsString('"reason":"left_work_location"', $row->out_ip_data);
        $this->assertDatabaseHas('comments', ['commentable_id' => $punchId, 'type' => 'out-note', 'comment' => 'Auto punched out: left work location (Head Office)']);

        // A repeat of the exit after the punch is closed still gets the earlier answer.
        $this->assertSame($first, $this->event($exit)->json('data'));
    }

    /** @test */
    public function coming_back_cancels_the_exit_and_a_wrong_exit_is_ignored()
    {
        $this->headOffice();
        $punchId = $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);

        $this->event(['event' => 'exit', 'captured_at' => $this->ago(6)])->assertJsonPath('data.reason', 'outside_waiting');
        $this->event(['event' => 'enter', 'captured_at' => $this->ago(4)])->assertJsonPath('data.reason', 'inside');
        // A late copy of the exit, from before they came back, changes nothing.
        $this->event(['event' => 'exit', 'captured_at' => $this->ago(5)])->assertJsonPath('data.reason', 'inside');
        AutoPunchOut::run(Carbon::now('UTC')->addMinutes(30));
        $this->assertNull(DB::table('attendance_details')->where('id', $punchId)->value('out_time'));

        // An exit whose own position is clearly inside the radius is ignored.
        $this->event(['event' => 'exit', 'latitude' => 25.2048, 'longitude' => 55.2708, 'accuracy_m' => 20, 'captured_at' => $this->ago(1)])
            ->assertJsonPath('data.reason', 'exit_inside_radius');
        $this->assertNull(DB::table('attendance_details')->where('id', $punchId)->value('first_outside_at'));

        // The admin switches the site off: events are ignored.
        WorkLocation::save([['id' => 1, 'name' => 'Head Office', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => false]]);
        $this->event(['event' => 'exit', 'captured_at' => $this->ago(0)])->assertJsonPath('data.reason', 'no_work_location');
    }

    /** @test */
    public function a_late_exit_closes_at_once_and_a_very_old_one_is_ignored()
    {
        $this->headOffice();
        $punchId = $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);

        // The phone had no internet: the exit from 2 hours ago arrives now.
        $this->event(['event' => 'exit', 'captured_at' => $this->ago(120)])
            ->assertJsonPath('data.auto_punched_out', true)
            ->assertJsonPath('data.punch_out.time', Carbon::now('Asia/Dubai')->subMinutes(120)->format('H:i'));

        // More than 48 hours old: ignored.
        $this->openPunch($this->colleague, Carbon::now('UTC')->subHours(60));
        Sanctum::actingAs($this->colleague);
        $this->event(['event' => 'exit', 'captured_at' => $this->ago(50 * 60)])->assertJsonPath('data.reason', 'too_old');
        $this->assertNotNull($punchId);
    }

    /** @test */
    public function location_events_read_the_time_zone_from_the_x_timezone_header()
    {
        $this->headOffice();
        $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);

        // Karachi local time (not the default Dubai), sent with the header only, not in the URL.
        $local = Carbon::now('Asia/Karachi')->subMinutes(30);
        $this->withHeaders(['X-Timezone' => 'Asia/Karachi'])
            ->postJson('/api/attendance/location-event', ['event' => 'exit', 'captured_at' => $local->format('Y-m-d H:i:s')])
            ->assertOk()
            ->assertJsonPath('data.auto_punched_out', true)
            ->assertJsonPath('data.punch_out.timezone', 'Asia/Karachi')
            ->assertJsonPath('data.punch_out.time', $local->format('H:i'));

        // Stored as the right moment in UTC.
        $this->assertSame(
            Carbon::now('UTC')->subMinutes(30)->format('Y-m-d H:i'),
            substr(DB::table('attendance_details')->whereNotNull('out_time')->latest('id')->value('out_time'), 0, 16)
        );
    }

    /** @test */
    public function a_manual_punch_out_ends_a_pending_exit()
    {
        $this->headOffice();
        $punchId = $this->openPunch($this->employee, Carbon::now('UTC')->subHours(3));
        Sanctum::actingAs($this->employee);

        $this->event(['event' => 'exit', 'captured_at' => $this->ago(1)])->assertJsonPath('data.reason', 'outside_waiting');
        $this->postJson('/api/punch-Out?timeZone=Asia/Dubai', ['note' => 'Going home'])->assertOk();

        $row = DB::table('attendance_details')->where('id', $punchId)->first();
        $this->assertNull($row->first_outside_at);
        $this->assertStringNotContainsString('auto_punched_out', (string) $row->out_ip_data);
    }

    /** @test */
    public function the_max_open_hours_safety_net_is_off_until_the_admin_turns_it_on()
    {
        $punchId = $this->openPunch($this->employee, Carbon::now('UTC')->subHours(20));

        AutoPunchOut::run();
        $this->assertNull(DB::table('attendance_details')->where('id', $punchId)->value('out_time'));

        // Today's screen tells the app the punch is from an earlier day.
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/attendance/today?timeZone=Asia/Dubai')->assertJsonPath('data.open_punch_from_earlier_day.id', $punchId);

        AutoPunchOut::saveMaxOpen(true, 16);
        AutoPunchOut::run();
        $row = DB::table('attendance_details')->where('id', $punchId)->first();
        $this->assertSame(Carbon::now('UTC')->subHours(4)->format('Y-m-d H:i'), substr($row->out_time, 0, 16));
        $this->assertStringContainsString('"reason":"max_open_hours"', $row->out_ip_data);

        // It waits for review in the admin, and can be marked reviewed.
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs($this->admin, 'web')->get('/admin/auto-punch-outs')->assertOk()->assertSee('Open too long')->assertSee('Emp Tester');
        $this->actingAs($this->admin, 'web')->post("/admin/auto-punch-outs/{$punchId}/review")->assertRedirect();
        $this->assertNotNull(DB::table('attendance_details')->where('id', $punchId)->value('auto_reviewed_at'));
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
        $this->assertFalse($sites[0]['punch_in_inside_only']);

        // The switch and the work-from-home list are saved.
        $this->actingAs($this->admin)->post('/admin/work-locations', ['sites' => [
            ['id' => 1, 'name' => 'Sales Office', 'latitude' => '25.30', 'longitude' => '55.40', 'enabled' => '1', 'punch_in_inside_only' => '1', 'department_ids' => [$sales]],
        ], 'work_from_home_user_ids' => [$this->employee->id]])->assertRedirect('/admin/work-locations');
        $this->assertTrue(WorkLocation::all()[0]['punch_in_inside_only']);
        $this->assertSame([$this->employee->id], WorkLocation::remoteUserIds());
    }

    /** @test */
    public function punching_in_outside_the_site_is_refused_unless_working_from_home()
    {
        $today = ['today' => now()->toDateString(), 'note' => 'in'];
        $outside = ['latitude' => 25.2148, 'longitude' => 55.2708, 'accuracy_m' => 15]; // about 1.1 km away
        $inside = ['latitude' => 25.2050, 'longitude' => 55.2709, 'accuracy_m' => 15];
        WorkLocation::save([['name' => 'Head Office', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => true]]);
        Sanctum::actingAs($this->employee);

        // The switch is off: punching in works from anywhere, as before.
        $this->getJson('/api/attendance/work-location')->assertJsonPath('data.punch_in_inside_only', false);
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today + $outside)->assertOk();
        $this->postJson('/api/punch-Out?timeZone=Asia/Dubai', ['note' => 'out'])->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(2));

        WorkLocation::save([['id' => 1, 'name' => 'Head Office', 'latitude' => 25.2048, 'longitude' => 55.2708, 'radius_m' => 200, 'grace_minutes' => 10, 'enabled' => true, 'punch_in_inside_only' => true]]);
        $this->getJson('/api/attendance/work-location')->assertJsonPath('data.punch_in_inside_only', true)->assertJsonPath('data.work_from_home', false);

        // Outside, or with no location: refused.
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today + $outside)->assertStatus(422)
            ->assertJsonPath('reason', 'outside_work_location')
            ->assertJsonPath('message', 'You are 1.1 km away from Head Office. You can punch in only at the work location.');
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today)->assertStatus(422)
            ->assertJsonPath('message', 'Turn on location to punch in. You can punch in only at Head Office.');
        // A weak fix just past the radius still counts as inside.
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today + ['latitude' => 25.2068, 'longitude' => 55.2708, 'accuracy_m' => 60])->assertOk();
        $this->postJson('/api/punch-Out?timeZone=Asia/Dubai', ['note' => 'out'])->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(2));

        // Inside: allowed.
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today + $inside)->assertOk();
        $this->postJson('/api/punch-Out?timeZone=Asia/Dubai', ['note' => 'out'])->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(2));

        // The web page sends the position in ip_data.coordinate.
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        $this->actingAs($this->employee, 'web')->patchJson('/employees/punch-in', $today + ['ip_data' => ['coordinate' => ['lat' => 25.2148, 'lng' => 55.2708]]])
            ->assertStatus(422)->assertJsonPath('message', 'You are 1.1 km away from Head Office. You can punch in only at the work location.');

        // On the work-from-home list: allowed from anywhere.
        WorkLocation::saveRemoteUserIds([$this->employee->id]);
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/attendance/work-location')->assertJsonPath('data.work_from_home', true);
        $this->postJson('/api/punch-In?timeZone=Asia/Dubai', $today + $outside)->assertOk();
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
        Carbon::setTestNow();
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
