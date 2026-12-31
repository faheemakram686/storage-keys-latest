<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Repositories\Core\Status\StatusRepository;
use App\Support\AutoPunchOut;
use App\Support\WorkLocation;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Admin → Settings → Auto punch-outs: punches the system closed by itself,
 * for a manager to check, and punches still open for a long time.
 */
class AutoPunchOutReviewController extends Controller
{
    /** Open punches older than this are listed as a warning. */
    private const OPEN_WARNING_HOURS = 12;

    public function index(Request $request)
    {
        $showReviewed = $request->boolean('reviewed');
        $zone = $this->zone();

        $closed = AttendanceDetails::query()
            ->whereNotNull('out_time')
            ->where('out_ip_data', 'like', '%"auto_punched_out":true%')
            ->when(!$showReviewed, fn ($q) => $q->whereNull('auto_reviewed_at'))
            ->with('attendance.user:id,first_name,last_name')
            ->latest('out_time')
            ->limit(200)
            ->get();

        $open = AttendanceDetails::query()
            ->whereNull('out_time')
            ->where('status_id', resolve(StatusRepository::class)->attendanceApprove())
            ->where('in_time', '<=', Carbon::now('UTC')->subHours(self::OPEN_WARNING_HOURS)->format('Y-m-d H:i:s'))
            ->with('attendance.user:id,first_name,last_name')
            ->oldest('in_time')
            ->limit(200)
            ->get();

        return view('backend.auto-punch-outs.index', [
            'closed' => $closed,
            'open' => $open,
            'zone' => $zone,
            'showReviewed' => $showReviewed,
            'warningHours' => self::OPEN_WARNING_HOURS,
            'maxOpen' => AutoPunchOut::maxOpen(),
        ]);
    }

    public function review(int $id)
    {
        $punch = AttendanceDetails::query()->findOrFail($id);
        if (WorkLocation::autoInfo($punch)['auto_punched_out']) {
            $punch->update(['auto_reviewed_at' => now()]);
        }

        return back()->with('success', 'Marked as reviewed.');
    }

    private function zone(): string
    {
        return \App\Support\EmployeeAppTime::zone();
    }
}
