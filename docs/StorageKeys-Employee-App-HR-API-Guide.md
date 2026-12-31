# StorageKeys Employee App: Attendance and Leave API

Version 1.3, 30 December 2026

This guide covers the attendance and leave features of the employee app:

- the date in punch in and punch out
- attendance for an earlier date
- attendance that an admin adds for an employee
- automatic punch-out when the employee leaves the work location (section 7)
- leave balances, leave applications (also on behalf of another employee), leave history and leave approvals
- the attendance calendar with every swipe, who is in today, the holiday calendar and payslips (section 6, new in 1.1)

## 1. Basics

| Item | Value |
|---|---|
| Base URL | `https://storagekeys.com/api` |
| Auth | The employee login token: `Authorization: Bearer <token>`, the same token as for punch in and out |
| Headers | `Accept: application/json` and `X-Timezone: Asia/Dubai` |
| Body | JSON, or multipart/form-data when you upload files |

**Time zone.** Every date and time you send or receive is in the employee's local time. The server reads the zone from:

1. the `timeZone` parameter, if you send one
2. otherwise the `X-Timezone` header
3. otherwise the admin's time zone setting
4. otherwise `Asia/Dubai`

Please send `X-Timezone` on every call.

**Formats.** Dates are `YYYY-MM-DD`. Times are `HH:mm`, 24-hour.

**Time object.** Punch times are returned in this shape:

```json
{ "date": "2026-12-29", "day": "Tuesday", "time": "09:02", "datetime": "2026-12-29T09:02:00+04:00", "timezone": "Asia/Dubai" }
```

`day` is the weekday name in English, in the employee's time zone (new in 1.3). Show it with the date and time on the punch screen, for example "Tuesday, 29 Dec 2026, 09:02".

**Errors.**

| Code | Meaning | Body |
|---|---|---|
| 401 | The token is missing or expired | |
| 403 | The user is not allowed to do this | `{ "status": false, "message": "..." }` |
| 404 | Not found | `{ "status": false, "message": "..." }` |
| 422 | Validation or business rule failed | `{ "status": false, "message": "...", "errors": { "field": ["..."] } }` |

Show `message` to the user.

**Permissions.** Admin features depend on the user's role permissions in the web panel:

- **Adding attendance for others** needs "Create attendances".
- **Applying leave on behalf of others** needs "Assign leaves".
- **Approving or rejecting leave** needs "Approve leave" or "Reject leave".

When the user does not have a permission, the endpoint returns 403, so you can use a 403 to hide that screen or tab. Managers with "own departments" access only see employees in their own departments.

## 2. Punch in and punch out (existing endpoints, now with the date)

`POST /punch-In` and `POST /punch-Out` work as before. Their responses now include a `data` object:

```json
{
  "status": true,
  "message": "...",
  "data": {
    "punch_in":  { "date": "2026-12-29", "day": "Tuesday", "time": "09:02", "datetime": "...", "timezone": "Asia/Dubai" },
    "punch_out": { "date": "2026-12-29", "day": "Tuesday", "time": "18:05", "datetime": "...", "timezone": "Asia/Dubai" }
  }
}
```

The punch-in response contains only `punch_in`.

**Punch in only at the work location (new in 1.4).** Always send the phone's position with `POST /punch-In`: `latitude`, `longitude` and `accuracy_m`. When the employee's site has `punch_in_inside_only: true` (see 7.1) and the employee does not work from home, a punch-in from outside the radius, or with no position, is refused:

```json
{ "status": false, "reason": "outside_work_location", "message": "You are 1.1 km away from Head Office. You can punch in only at the work location." }
```

The status is 422. Show `message` as it is. With no position the message asks the employee to turn on location. A reading counts as inside within the radius plus its accuracy (at most 100 m). Punching out is never limited.

## 3. Attendance

### 3.1 Today: `GET /attendance/today`

Use this for the home screen.

```json
{
  "status": true,
  "data": {
    "date": "2026-12-29",
    "timezone": "Asia/Dubai",
    "punched_in": true,
    "punch_in": { "date": "2026-12-29", "day": "Tuesday", "time": "09:02", "datetime": "...", "timezone": "Asia/Dubai" },
    "punches": [
      { "id": 501, "punch_in": { "...": "..." }, "punch_out": null }
    ]
  }
}
```

- `punched_in` is true when the employee is punched in now. `punch_in` is then the time of that punch.
- `punches` lists today's approved punches.

### 3.2 Attendance for an earlier date: `POST /attendance/manual`

An employee uses this for a day they forgot to punch in. An admin uses it to mark attendance for an employee.

| Field | Required | Notes |
|---|---|---|
| `date` | yes | `YYYY-MM-DD`; today or earlier, never a future date |
| `in_time` | yes | `HH:mm` |
| `out_time` | yes | `HH:mm`. If it is earlier than `in_time`, it counts as the next day (night shift). |
| `note` | yes | The reason, up to 500 characters |
| `employee_id` | no | Admin only: the employee to add attendance for. Leave it out to add attendance for yourself. |

```json
{ "date": "2026-12-25", "in_time": "09:00", "out_time": "18:00", "note": "Forgot to punch in" }
```

Response (200):

```json
{
  "status": true,
  "message": "Attendance request sent for approval.",
  "data": {
    "employee_id": 12,
    "approval": "pending",
    "punch_in":  { "date": "2026-12-25", "day": "Friday", "time": "09:00", "...": "..." },
    "punch_out": { "date": "2026-12-25", "day": "Friday", "time": "18:00", "...": "..." }
  }
}
```

- **An employee's own entry** is `pending` until a manager approves it in the web panel, unless the attendance settings approve it automatically.
- **An entry by an admin** is `approved` straight away.
- **`employee_id` without the "Create attendances" permission** returns 403 "You can only add attendance for yourself."
- **A future date, or a time that overlaps another punch**, returns 422 with a message.

**"Employee is punched In in previous date." (422, changed in 1.3):** returned when the entry overlaps a punch that is still open. Only a punch opened less than a day before the entry counts. An older open punch (a forgotten punch out) no longer blocks later dates. Ask the user to punch out first.

### 3.3 Employee picker (admin): `GET /attendance/employees?search=ali`

This returns the employees the admin can add attendance for, up to 500. Users without "Create attendances" get 403.

```json
{
  "status": true,
  "data": [
    { "id": 12, "name": "Ali Khan", "email": "ali@example.com", "employee_id": "EMP-012", "department": "Operations" }
  ]
}
```

### 3.4 Old endpoint `POST /attendanceRequest`

The old endpoint still works, but only admins can now send it for another employee. Please use `/attendance/manual` for new screens.

## 4. Leave

### 4.1 Balances: `GET /leave/balances`

This feeds the leave screen with the same numbers as the web panel's Leave Allowance page, one card per leave type. It covers the current leave year.

```json
{
  "status": true,
  "data": {
    "employee_id": 12,
    "leave_year": { "start_date": "2026-01-01", "end_date": "2026-12-31" },
    "types": [
      {
        "leave_type_id": 1, "name": "Annual Leave", "type": "paid",
        "allowance": 30, "earning_rate": 2.5, "earned": 27.5,
        "taken": 4, "pending": 1, "canceled": 2, "rejected": 1, "available": 22.5,
        "start_date": "2026-01-01", "end_date": "2026-12-31"
      }
    ]
  }
}
```

- **`allowance`** is the leave type's yearly amount.
- **`earning_rate`** is the days earned each month when the leave type earns monthly; otherwise it is `null`.
- **`earned`** is what the employee has so far. Without monthly earning it equals `allowance`.
- **`taken`** counts approved leave days.
- **`pending`** counts days that are waiting for approval.
- **`canceled`** and **`rejected`** count days of canceled and rejected leave. They do not use up the balance. Open `GET /leave/history?status=canceled` or `?status=rejected` to list them.
- **`available`** is `earned - taken - pending`, the same as "Availability" on the web.
- **Admins** can add `?employee_id=12` to see another employee's balance. This needs "Assign leaves".

Use `types` for the leave type picker in the apply form.

### 4.2 Apply for leave: `POST /leave/apply`

| Field | Required | Notes |
|---|---|---|
| `leave_type_id` | yes | From `/leave/balances` |
| `leave_duration` | yes | `single_day`, `first_half`, `last_half`, `multi_day` or `hours` |
| `note` | yes | The reason, up to 1000 characters |
| `date` | for every duration except `multi_day` | `YYYY-MM-DD` |
| `start_date`, `end_date` | for `multi_day` | `end_date` must be after `start_date` |
| `start_time`, `end_time` | for `hours` | `HH:mm` |
| `attachments[]` | no | Files such as a medical certificate: jpeg, jpg, png, gif, webp, heic (iPhone photos), pdf or zip, at most 10 MB each. Send the request as multipart/form-data. |
| `employee_id` | no | "Apply on behalf": the employee to apply for. This needs "Assign leaves". |

Examples:

```json
{ "leave_type_id": 1, "leave_duration": "single_day", "date": "2027-01-05", "note": "Family event" }
{ "leave_type_id": 2, "leave_duration": "multi_day", "start_date": "2027-01-10", "end_date": "2027-01-12", "note": "Medical" }
{ "leave_type_id": 1, "leave_duration": "first_half", "date": "2027-01-06", "note": "Doctor visit" }
{ "leave_type_id": 1, "leave_duration": "hours", "date": "2027-01-07", "start_time": "14:00", "end_time": "16:00", "note": "Bank work" }
```

Response (201):

```json
{
  "status": true,
  "message": "Leave applied. It is waiting for approval.",
  "data": { "id": 88, "status": "pending", "...": "see 4.6" }
}
```

The server refuses the application (422) in these cases:

- the balance is not enough
- the dates overlap another leave
- the leave type is not assigned to the employee

### 4.3 Leave history: `GET /leave/history`

Query parameters, all optional:

- **`status`:** `pending`, `approved`, `rejected` or `canceled`.
- **`year`:** for example `2026`.
- **`per_page`:** 20 by default, at most 50.
- **`page`:** the page number.

The response has `data` (a list of leaves, see 4.6) and `meta` with `{ current_page, last_page, total }`.

Admins can add `employee_id`. This needs the "view all leaves" permission.

### 4.4 Cancel a leave: `POST /leave/{id}/cancel`

The employee cancels their own leave. The response has the updated leave, with `status: "canceled"`.

### 4.5 Approvals (managers and admins)

**List requests:** `GET /leave/requests?status=pending&page=1`

- The default `status` is `pending`.
- Each item is a leave (see 4.6) plus `"employee": { "id": 12, "name": "Ali Khan" }`.
- The list is paged like the history: 20 per page by default, `per_page` at most 50, and `meta` with `{ current_page, last_page, total }`. Load the next `page` until `current_page` equals `last_page`, or the app shows only the first 20.
- Users who are not approvers get 403. Use that to hide the Approvals tab.

**Approve or reject:** `POST /leave/{id}/status`

```json
{ "status": "approved", "note": "OK" }
```

- `status` is `approved`, `rejected` or `canceled`. `note` is optional.
- The response has the updated leave.

**Who approves (new in 1.3):**

- An employee's leave goes to their department's manager.
- A manager's own leave goes to the manager of the department above.
- An admin's own leave also waits for that manager now (`status` is `pending`). It is approved at once only when nobody else manages the admin's department or the one above it.
- Nobody can approve or reject their own leave. The server returns 422 if they try, so hide those buttons on the user's own leave. Cancelling your own leave still works.
- Managers can now approve and reject from the app too. Before 1.3 only admins could, because the app did not load the manager's permissions.

**CC (new in 1.3):** the admin chooses, per department, who is copied on its leave (web panel, Settings → Leave CC). Those people get the same notification as the approver when someone applies, and again when the leave is approved, rejected or canceled. Nothing changes in the API.

### 4.6 The leave object

```json
{
  "id": 88,
  "leave_type": { "id": 1, "name": "Annual Leave" },
  "duration": "single_day",
  "start_date": "2027-01-05",
  "end_date": "2027-01-05",
  "start_time": null,
  "end_time": null,
  "status": "pending",
  "applied_on": "2026-12-29T10:15:00+00:00",
  "applied_by": null,
  "attachments": [ { "id": 3, "url": "https://..." } ]
}
```

- `status` is one of `pending`, `approved`, `rejected`, `canceled` or `bypassed`.
- `start_time` and `end_time` are only set for `hours` leave.
- `applied_by` is the name of the person who applied on the employee's behalf. It is `null` when the employee applied.

## 5. Suggested screens

| Screen | Endpoints |
|---|---|
| Home | `GET /attendance/today`, `POST /punch-In`, `POST /punch-Out` |
| Missed punch | `POST /attendance/manual` |
| Leave (balances, Apply button) | `GET /leave/balances`, `POST /leave/apply` |
| My leave | `GET /leave/history`, `POST /leave/{id}/cancel` |
| Approvals (approvers only) | `GET /leave/requests`, `POST /leave/{id}/status` |
| Admin: mark attendance | `GET /attendance/employees`, `POST /attendance/manual` with `employee_id` |
| Admin: apply on behalf | `GET /attendance/employees`, `POST /leave/apply` with `employee_id` |
| Attendance info and swipes | `GET /attendance/calendar` |
| Who is in | `GET /attendance/who-is-in` |
| Holiday calendar | `GET /holidays` |
| Payslips and YTD | `GET /payslips`, `GET /payslips/{id}/pdf` |

## 6. Attendance info, who is in, holidays and payslips (new in 1.1)

### 6.1 Attendance calendar with swipes: `GET /attendance/calendar?month=2026-12`

This feeds the Attendance Info and Employee Swipes screens. It returns one row for every day of the month. Leave `month` out for the current month.

```json
{
  "status": true,
  "data": {
    "month": "2026-12",
    "timezone": "Asia/Dubai",
    "summary": { "present": 18, "absent": 1, "late": 2, "leave": 1, "holiday": 1, "weekly_off": 8, "worked_seconds": 583200, "worked": "162:00" },
    "days": [
      {
        "date": "2026-12-25",
        "weekday": "fri",
        "status": "present",
        "late": false,
        "first_in": { "date": "2026-12-25", "day": "Friday", "time": "08:30", "...": "..." },
        "last_out": { "date": "2026-12-25", "day": "Friday", "time": "17:30", "...": "..." },
        "worked_seconds": 32400,
        "worked": "09:00",
        "shift": { "start": "09:00", "end": "18:00" },
        "holiday": null,
        "leave": null,
        "swipes": [ { "id": 501, "in": { "time": "08:30", "...": "..." }, "out": { "time": "17:30", "...": "..." } } ]
      }
    ]
  }
}
```

| `status` | Meaning |
|---|---|
| `present` | At least one approved punch that day. `late` is true if the first punch was late for the shift. |
| `absent` | A working day in the past with no punch, leave or holiday |
| `leave` | Approved leave. `leave` is `{ "type": "Annual Leave", "duration": "single_day" }`. |
| `holiday` | `holiday` is the holiday's name |
| `weekly_off` | The employee's shift has no work that day |
| `not_in_yet` | Today, with no punch so far |
| `upcoming` | A future day |
| `not_joined` | A day before the employee's joining date |

`swipes` lists every punch in and out of the day, so the same response also feeds the Employee Swipes screen. `shift` is null on days off.

### 6.2 Who is in: `GET /attendance/who-is-in`

```json
{
  "status": true,
  "data": {
    "date": "2026-12-29",
    "counts": { "in": 12, "left": 2, "on_leave": 1, "not_in": 3 },
    "total": 18,
    "in": [ { "id": 12, "name": "Ali Khan", "department": "Operations", "photo": "https://...", "punch_in": { "time": "08:55", "...": "..." }, "punch_out": null } ],
    "left": [ "...same shape, with punch_out set..." ],
    "on_leave": [ "...same shape, plus \"leave\": { \"type\": \"Sick Leave\", \"duration\": \"single_day\" }..." ],
    "not_in": [ "...same shape..." ]
  }
}
```

Who appears in the list depends on the user:

- **Admins, and users with "view all attendance":** every employee.
- **Managers:** their departments.
- **Other employees:** their own department.

### 6.3 Holiday calendar: `GET /holidays?year=2026`

This returns company-wide holidays plus the employee's department holidays. Leave `year` out for the current year.

```json
{
  "status": true,
  "data": {
    "year": 2026,
    "next": { "id": 7, "name": "National Day", "start_date": "2026-12-02", "end_date": "2026-12-03", "days": 2, "weekday": "wed", "past": false, "description": null },
    "holidays": [ { "...": "same shape as next" } ]
  }
}
```

`next` is the next upcoming holiday, or `null` when none are left this year.

### 6.4 Payslips: `GET /payslips?year=2026`

This returns the employee's own payslips, newest first. Only payslips that HR has generated or sent are included. Leave `year` out to get all payslips.

```json
{
  "status": true,
  "data": {
    "payslips": [
      {
        "id": 31, "month": "2026-11", "period": "monthly",
        "start_date": "2026-11-01", "end_date": "2026-11-30",
        "basic_salary": 5000, "allowances": 500, "deductions": 200, "net_salary": 5300,
        "status": "sent",
        "items": [ { "name": "Transport", "type": "allowance", "amount": 500 } ],
        "pdf_url": "https://storagekeys.com/api/payslips/31/pdf"
      }
    ],
    "year_to_date": [ { "year": 2026, "payslips": 11, "net_salary": 58300, "allowances": 5500, "deductions": 2200 } ]
  }
}
```

`year_to_date` gives the totals for each year, for the YTD report.

### 6.5 Payslip PDF: `GET /payslips/{id}/pdf`

This returns the same PDF as the web panel. Send the Bearer token with it and open or save the file in the app. Add `?download=1` to get it as a download. Another employee's payslip returns 404.

## 7. Auto punch-out when the employee leaves the work location (new in 1.3)

The admin sets the work sites in the web panel (Settings → Work locations): name, latitude, longitude, radius in metres (default 200), grace time in minutes (default 10), auto punch-out on or off, and the departments the site is for. A site with no departments is for everyone who is not in a department with its own site.

The server decides every punch-out. The app only reports. There is no shift-end rule: someone who stays at the site is never punched out, so overtime is safe.

### 7.1 The rule for the employee: `GET /attendance/work-location`

```json
{ "status": true, "data": { "enabled": true, "name": "Head Office", "latitude": 25.2048, "longitude": 55.2708, "radius_m": 200, "grace_minutes": 10, "max_accuracy_m": 100, "punch_in_inside_only": true, "work_from_home": false } }
```

`punch_in_inside_only`: punching in is allowed only inside the radius. `work_from_home`: this employee may punch in from anywhere. Use them to explain on the Home screen why Punch in is refused, before the employee taps it.

`data` is `null`, or `enabled` is `false`, when there is no rule for this employee: then do nothing and register no geofence.

### 7.2 Report: `POST /attendance/location-event`

Two kinds of report, both to this endpoint, at most 30 a minute:

**A geofence event** from the phone's operating system (works with the app closed):

```json
{ "event": "exit", "source": "geofence", "latitude": 25.2148, "longitude": 55.2708, "accuracy_m": 20, "captured_at": "2026-12-31 15:47:00" }
```

- `event` is `exit` or `enter`. `latitude`, `longitude` and `accuracy_m` may be left out: the server then trusts `event`.
- An `exit` whose position is clearly inside the radius (distance + accuracy within the radius, accuracy at most 100 m) is ignored as a wrong exit.

**A position reading** while the app is open (no `event`):

```json
{ "latitude": 25.2148, "longitude": 55.2708, "accuracy_m": 15, "captured_at": "2026-12-31 15:47:00" }
```

- The server works out inside or outside from the coordinates. Readings less accurate than 100 m are ignored.

For both:

- `captured_at` is the employee's local time, `YYYY-MM-DD HH:mm:ss` (send the `X-Timezone` header, or `timeZone` in the URL). Leave it out to mean now. A time in the future counts as now.
- **Late events are fine:** send the original `captured_at` when retrying. Events up to 48 hours old are accepted; events from before the punch in are ignored.
- **Repeats are fine:** the same event with the same `captured_at` gets the same answer, even after the punch was closed.
- If the employee is not punched in, the answer is 200 with `auto_punched_out: false`.

What the server does:

1. **Outside** (an `exit`, or a reading outside): it remembers the time the employee first left, and waits for the grace time.
2. **Inside** (an `enter`, or a reading inside) after that: the exit is cancelled. A late copy of an exit from before they came back changes nothing.
3. **Grace time passed** with no way back inside: the punch is closed **at the time the employee first left**. This happens on the next event, or by the server's own job that runs every minute, so it works when the app sends nothing more.
4. **A punch out by hand** at any time cancels a pending exit.

Answers (`data.reason`):

| `reason` | `auto_punched_out` | Meaning |
|---|---|---|
| `no_work_location` | false | No site for this employee, or auto punch-out is off |
| `not_punched_in` | false | Nothing to close |
| `too_old` | false | `captured_at` more than 48 hours ago |
| `before_punch_in` | false | The event is older than the punch in |
| `low_accuracy` | false | A reading less accurate than 100 m, ignored |
| `exit_inside_radius` | false | An exit whose position is clearly inside, ignored |
| `inside` | false | Inside, or back inside: any pending exit is cancelled. `distance_m` when a position was sent |
| `outside_waiting` | false | Outside, waiting for the grace time. `pending_exit: true`, `outside_since` and `punch_out_after` (time objects) |
| `left_work_location` | **true** | The punch is closed. `punch_in` and `punch_out` (time objects) |

### 7.3 Safety net: punches left open too long

Some phones never report (phone off, app force-stopped, battery savers). There is a "Maximum open hours" switch (default 16). **It is off and stays off**: it would also close the punch of someone still at the site. Then any punch open longer than that is closed at punch in + those hours, with `reason: "max_open_hours"`. The time is a guess, so a manager should check it.

### 7.4 Showing auto punch-outs

Each punch in `GET /attendance/today` (`data.punches`) and each swipe in `GET /attendance/calendar` has:

```json
"auto_punched_out": true, "reason": "left_work_location", "needs_review": true
```

`reason` is `left_work_location` or `max_open_hours`; all three are `false`/`null` for normal punches. `needs_review` turns `false` when a manager has checked it. Show a label such as "Auto punched out: left work location".

`GET /attendance/today` also has `open_punch_from_earlier_day`: `{ "id": 731, "punch_in": { ...time object... } }` when the employee is still punched in from an earlier day, otherwise `null`. The app can ask "You are still punched in from yesterday" and send them to punch out or add the right time.

In the web panel, every auto punch-out has a note ("Auto punched out: left work location (Head Office)"), and they are listed in Settings → Auto punch-outs for a manager to review. The same page warns about punches still open after 12 hours.

### 7.5 Privacy

Readings are not kept. For an open punch the server keeps only the time the employee first left, the last event (to answer repeats) and the last position outside. When the punch is closed automatically, that position is saved with the punch so managers can see why.
