<?php

namespace App\Utils;

use App\Models\AttendanceLb;
use App\Models\AttendanceTso;
use App\Models\User;
use App\Models\Shift;
use App\Models\Device;
use App\Models\Holiday;
use App\Models\Business;
use App\Models\Employee;
use App\Models\Position;
use App\Models\Timetable;
use App\Models\Department;
use App\Models\EmployeeTso;
use App\Models\EmployeeDebt;
use App\Models\Operational;
use App\Models\Transaction;
use App\Models\EmployeeStatusLb;
use App\Models\SalaryArchiveTh;
use App\Services\Api\ApiServices;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Log;
use App\Models\SalaryArchiveTd;
use App\Models\SalaryArchiveTdEmp;

class AttendanceUtil extends Util
{
    private $service;
    public $slug_week = ['Mgg', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

    /** Diisi false oleh fetchPunchesPaged() kalau ada halaman punch yang gagal diambil. */
    public bool $lastPunchFetchComplete = true;

    /** Nama bagian yang punch-nya gagal diambil pada pemanggilan getLateCheckInReport() terakhir. */
    public array $lastFailedDepartments = [];

    /** @var array<string, mixed>|null Konteks log debug grouping */
    private ?array $groupingLogContext = null;

    /**
     * Initializes the Attendance.
     *
     * @return void
     */
    public function __construct(ApiServices $service)
    {
        $this->service = $service;
    }

    /** Lama cache (detik) data master BioTime (bagian dan jabatan). */
    private const BIO_MASTER_CACHE_TTL = 300;

    /** page_size awal untuk data master (karyawan, bagian, jabatan). */
    private const BIO_PAGE_SIZE_MASTER = 1000;

    /** page_size awal untuk punch/transaksi. */
    private const BIO_PAGE_SIZE_TRANSACTION = 5000;

    /**
     * Ambil semua data satu endpoint BioTime. Panggilan pertama memakai page_size besar.
     * Hanya kalau 'count' lebih besar dari data yang diterima, diambil ulang dengan
     * page_size = count (sama seperti pola lama "count dulu, baru page_size").
     *
     * @param callable $fetch fn(array $params): array|null
     * @param int $initialPageSize
     * @param array $params parameter tambahan selain page_size
     */
    private function fetchAllPages(callable $fetch, int $initialPageSize, array $params = [])
    {
        $response = $fetch(array_merge(['page_size' => $initialPageSize], $params));

        $count = is_array($response) ? (int) ($response['count'] ?? 0) : 0;
        $received = is_array($response) ? count($response['data'] ?? []) : 0;

        if ($count > $received) {
            $response = $fetch(array_merge(['page_size' => $count], $params));
        }

        return $response;
    }

    /**
     * Daftar data master BioTime dengan cache singkat. Hanya hasil API yang di-cache,
     * penggabungan dengan data database lokal tetap dilakukan di setiap pemanggilan.
     * Hasil kosong / gagal tidak di-cache.
     */
    private function cachedBioMasterList(string $name, callable $fetch): array
    {
        $key = ApiServices::masterCacheKey($name);

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->fetchAllPages($fetch, self::BIO_PAGE_SIZE_MASTER);
        $data = is_array($response) ? ($response['data'] ?? null) : null;
        if (!is_array($data)) {
            return [];
        }

        if (!empty($data)) {
            Cache::put($key, $data, self::BIO_MASTER_CACHE_TTL);
        }

        return $data;
    }

    public function formatDuration($minutes) {
        if ($minutes <= 0) {
            return "0 menit";
        }
    
        $hours = floor($minutes / 60);
        $remainingMinutes = $minutes % 60;
    
        if ($hours > 0 && $remainingMinutes > 0) {
            return "{$hours} jam {$remainingMinutes} menit";
        } elseif ($hours > 0) {
            return "{$hours} jam";
        } else {
            return "{$remainingMinutes} menit";
        }
    }

    public function calculatePaymentPeriodDiff(string $payment_period, Carbon $start_date, Carbon $end_date)
    {
        switch ($payment_period) {
            case 'mounthly':
                return $start_date->diffInMonths($end_date);
                break;
            case 'weekly':
                return $start_date->diffInWeeks($end_date);
                break;
            case 'daily':
                return $start_date->diffInDays($end_date);
                break;
            default:
                return $start_date->diffInWeeks($end_date);
                break;
        }
    }

    public function getRangeDate(
        Carbon $start_date_work_day,
        Carbon $end_date_work_day,
        Carbon $start_date_overtime,
        Carbon $end_date_overtime
    ) {
        $start_date = min($start_date_work_day, $start_date_overtime)->subDay();
        $end_date = max($end_date_work_day, $end_date_overtime)->addDay();
    
        $business_id = Session::get('business_id');

        // Satu query untuk seluruh rentang tanggal, bukan satu query per hari.
        $range_holidays = Holiday::where('business_id', $business_id)
            ->whereDate('start_date', '<=', $end_date)
            ->whereDate('end_date', '>=', $start_date)
            ->orderBy('id')
            ->get();
    
        return collect(CarbonPeriod::create($start_date, $end_date))->map(function ($date) use (
            $start_date, $end_date, $start_date_work_day, $end_date_work_day, 
            $start_date_overtime, $end_date_overtime, $range_holidays
        ) {
            $dayOfWeek = $date->dayOfWeek;
            $date_string = $date->format('Y-m-d');
            // Aturan sama dengan query lama: start_date <= tanggal <= end_date (hanya bagian tanggal).
            $holidays = $range_holidays->first(function ($holiday) use ($date_string) {
                return substr((string) $holiday->start_date, 0, 10) <= $date_string
                    && substr((string) $holiday->end_date, 0, 10) >= $date_string;
            });
    
            return collect([
                'holiday' => [
                    'status' => $date->isSunday() || !empty($holidays),
                    'name' => !empty($holidays) ? $holidays->name: (($date->isSunday()) ? 'sunday' : null),
                    'start_date' => !empty($holidays) ? $holidays->start_date: null,
                    'end_date' => !empty($holidays) ? $holidays->end_date: null,
                ],
                'is_addition_date' => $date->isSameDay($start_date) || $date->isSameDay($end_date),
                'salary_included' => $date->between($start_date_work_day, $end_date_work_day),
                'overtime_included' => $date->between($start_date_overtime, $end_date_overtime),
                'd' => $date->format('d'),
                'date' => $date->format('Y-m-d'),
                'key' => $this->slug_week[$dayOfWeek] ?? null,
            ]);
        });
    }
    

    public function getMergeAttendance(
        Carbon $start_date_work_day,
        Carbon $end_date_work_day,
        Carbon $start_date_overtime,
        Carbon $end_date_overtime,
        array|null $list_emp_code,
        Collection|array|null $departments = null,
        ?Collection $prefetched_bios = null
    ) {
        [$start_date, $end_date, $start_date_new, $end_date_new] = $this->getAttendanceFetchWindow(
            $start_date_work_day,
            $end_date_work_day,
            $start_date_overtime,
            $end_date_overtime
        );
        $departments = $this->normalizeDepartmentsCollection($departments);

        // Punch lokal hanya milik karyawan yang sedang diproses (grouping per emp_code).
        $list_attendance_db = Transaction::whereBetween('punch_time', [$start_date, $end_date])
            ->when($list_emp_code !== null, fn ($query) => $query->whereIn('emp_code', $list_emp_code))
            ->orderBy('punch_time', 'ASC')
            ->get();

        // $list_emp_code_string = "'" . implode("','", $list_emp_code) . "'";
        // $query = "
        //     SELECT * FROM iclock_transaction 
        //     WHERE punch_time BETWEEN '{$start_date_new->format('Y-m-d H:i:s')}' AND '{$end_date_new->format('Y-m-d H:i:s')}'
        //     AND emp_code IN ($list_emp_code_string)
        //     ORDER BY emp_code, punch_time
        // ";

        // $attendances = DB::connection('pgsql')->select($query);
        // $attendances = collect($attendances); // Konversi ke Collection

        // $list_attendance_bios = $attendances->map(function ($item) use ($list_device) {
        //     $device_db = $list_device->firstWhere('sn', $item->terminal_sn);
        
        //     return [
        //         "id" => $item->id,
        //         "emp_code" => $item->emp_code,
        //         "punch_time" => $item->punch_time,
        //         "area_alias" => $item->area_alias,
        //         "terminal_sn" => $item->terminal_sn,
        //         "terminal_alias" => $item->terminal_alias,
        //         "punch_type" => $device_db ? $device_db['punch_type'] ?? 'check-in-out' : 'check-in-out'
        //     ];
        // });

        if ($departments->isNotEmpty()) {
            if ($prefetched_bios !== null) {
                // Sudah diambil bersamaan dengan data karyawan (prefetchEmployeesAndTransactions).
                $list_attendance_bios = $prefetched_bios;
            } else {
                $departmentIds = $this->departmentsApiIds($departments);
                $response = $this->fetchAllPages(
                    fn (array $params) => $this->service->get_transaction_reports($params),
                    self::BIO_PAGE_SIZE_TRANSACTION,
                    [
                        'start_date' => $start_date_new->format('Y-m-d'),
                        'end_date' => $end_date_new->format('Y-m-d'),
                        'departments' => $departmentIds,
                    ]
                );
                $list_attendance_bios = $this->mapTransactionReports(collect($response['data'] ?? []));
            }
        } else {
            $response = $this->fetchAllPages(
                fn (array $params) => $this->service->get_transactions($params),
                self::BIO_PAGE_SIZE_TRANSACTION,
                [
                    "start_time" =>  $start_date_new->format('Y-m-d H:i:s'),
                    "end_time" =>  $end_date_new->format('Y-m-d H:i:s'),
                ]
            );
            $list_attendance_bios = collect($response['data'] ?? []);

            $list_attendance_bios = $list_attendance_bios->map(function ($item) {
                return [
                    "id" => $item['id'],
                    "emp_code" => $item['emp_code'],
                    "first_name" => $item['first_name'],
                    "last_name" => $item['last_name'],
                    "dept_code" => null,
                    "dept_name" => $item['department'],
                    "position_code" => null,
                    "position_name" => $item['position'],
                    "punch_time" => $item['punch_time'],
                    "punch_state" => $item['punch_state_display'],
                    "verify_type" => $item['verify_type_display'],
                    "work_code" => $item['work_code'],
                    "area_alias" => $item['area_alias'],
                    "terminal_alias" => $item['terminal_alias'],
                    "source" => null
                ];
            });
        }

        foreach ($list_attendance_db as $key => $item) {
            $list_attendance_bios->push($item->toArray());
        }

        return $list_attendance_bios->sortBy('punch_time');
    }

    /**
     * Rentang tanggal pengambilan punch: [start_date, end_date, start_date_new, end_date_new].
     * start/end_date dipakai untuk query lokal, *_new (awal/akhir hari) untuk API BioTime.
     */
    private function getAttendanceFetchWindow(
        Carbon $start_date_work_day,
        Carbon $end_date_work_day,
        Carbon $start_date_overtime,
        Carbon $end_date_overtime
    ): array {
        $start_date = min($start_date_work_day, $start_date_overtime)->copy()->subDay();
        $end_date = max($end_date_work_day, $end_date_overtime)->copy()->addDay();

        return [
            $start_date,
            $end_date,
            $start_date->copy()->startOfDay(),
            $end_date->copy()->endOfDay(),
        ];
    }

    /**
     * Bentuk data punch dari API transactionReport (jalur bagian).
     */
    private function mapTransactionReports(Collection $items): Collection
    {
        return $items->map(function ($item) {
            return [
                "id" => $item['id'],
                "emp_code" => $item['emp_code'],
                "first_name" => $item['first_name'],
                "last_name" => $item['last_name'],
                "dept_code" => $item['dept_code'],
                "dept_name" => $item['dept_name'],
                "position_code" => $item['position_code'],
                "position_name" => $item['position_name'],
                "punch_time" => $item['att_date'] . " " . $item['punch_time'] . ":00",
                "punch_state" => $item['punch_state'],
                "verify_type" => $item['verify_type'],
                "work_code" => $item['work_code'],
                "area_alias" => null,
                "terminal_alias" => null,
                "source" => $item['source']
            ];
        });
    }

    /**
     * Ambil data karyawan dan punch (jalur bagian) bersamaan, karena keduanya hanya
     * bergantung pada daftar bagian. Kalau 'count' melebihi data yang diterima, bagian itu
     * diambil ulang dengan page_size = count.
     *
     * @return array{employees: Collection, transactions: Collection}
     */
    private function prefetchEmployeesAndTransactions(
        Collection $departments,
        Carbon $start_date_new,
        Carbon $end_date_new
    ): array {
        $departmentIds = $this->departmentsApiIds($departments);
        $transactionParams = [
            'start_date' => $start_date_new->format('Y-m-d'),
            'end_date' => $end_date_new->format('Y-m-d'),
            'departments' => $departmentIds,
        ];

        $responses = $this->service->get_concurrent([
            'employees' => [
                'endpoint' => 'employees',
                'data' => ['page_size' => self::BIO_PAGE_SIZE_MASTER, 'departments' => $departmentIds],
            ],
            'transactions' => [
                'endpoint' => 'transaction_reports',
                'data' => array_merge(['page_size' => self::BIO_PAGE_SIZE_TRANSACTION], $transactionParams),
            ],
        ]);

        $employees = $responses['employees'];
        if (is_array($employees) && (int) ($employees['count'] ?? 0) > count($employees['data'] ?? [])) {
            $employees = $this->service->get_employees([
                'page_size' => $employees['count'],
                'departments' => $departmentIds,
            ]);
        }

        $transactions = $responses['transactions'];
        if (is_array($transactions) && (int) ($transactions['count'] ?? 0) > count($transactions['data'] ?? [])) {
            $transactions = $this->service->get_transaction_reports(
                array_merge(['page_size' => $transactions['count']], $transactionParams)
            );
        }

        return [
            'employees' => collect($employees['data'] ?? []),
            'transactions' => $this->mapTransactionReports(collect($transactions['data'] ?? [])),
        ];
    }

    public function groupingAttendance($attendances){
        $attendances = $attendances->groupBy([
            'emp_code',
            function ($item) {
                return Carbon::parse($item['punch_time'])->format('Y-m-d');
            }
        ]);

        return $attendances;
    }

    public function getShift(Collection|array|null $departments = null) {
        $business_id = Session::get('business_id');
        $departments = $this->normalizeDepartmentsCollection($departments);

        $shifts = Shift::where('business_id', $business_id)->active();
        if ($departments->isNotEmpty()) {
            $shifts = $shifts->whereIn('dept_id', $departments->pluck('id'));
        }

        $shifts = $shifts->with([
            'shiftdays' => fn ($query) => $query->select('id', 'shift_id', 'code_day'),
            'shiftdays.shiftday_has_timetables' => fn ($query) => 
                $query->select('id', 'shift_day_id', 'timetable_id'),
            'shiftdays.shiftday_has_timetables.timetable' => fn ($query) => 
                $query->select(
                    'id', 'name', 
                    'check_in', 'check_out', 
                    'check_in_min', 'check_in_plus', 
                    'check_out_min', 'check_out_plus', 
                    'check_in_plusmn', 'check_out_plusmn', 
                    'warning_check_in_min', 'warning_check_in_plus', 
                    'warning_check_out_min', 'warning_check_out_plus',  
                    'cross_day', 'work_time', 'is_without_break', 
                    'ot_roundone_hr', 'ot_roundhalf_hr', 'ot_period', 
                    'ot_pay', 'enable_extra_pay', 'extra_pay', 
                    'duration_count_one_shift', 'duration_ot_limit', 'duration_ot_limit_plus',
                    'duration_rice_shift'
                ),
            // Dipakai getTimetableDurationBreakTime() / resolveTimetableGroupLevel(), diambil sekali di sini.
            'shiftdays.shiftday_has_timetables.timetable.timetable_has_break_time.break_time',
        ])->get();

        $shifts->each(function ($shift) {
            $shift->shiftdays->each(function ($shiftday) {
                $shiftday->shiftday_has_timetables = $shiftday->shiftday_has_timetables->sortBy('timetable.check_in')->values();
            });
        });

        return $shifts;
    }

    public function getOperationals(
        Carbon $start_date_work_day,
        Carbon $end_date_work_day,
        Carbon $start_date_overtime,
        Carbon $end_date_overtime,
        Collection|array|null $departments = null
    ) {
        $start_date = min($start_date_work_day, $start_date_overtime)->subDay();
        $end_date = max($end_date_work_day, $end_date_overtime)->addDay();
        $departments = $this->normalizeDepartmentsCollection($departments);

        $business_id = Session::get('business_id');
        $operationals = Operational::where('business_id', $business_id)
            ->whereBetween('date', [$start_date, $end_date])
            // Timetable dimuat penuh (sama seperti lazy load), plus jam istirahatnya.
            ->with('operational_has_timetables.timetable.timetable_has_break_time.break_time');

        if ($departments->isNotEmpty()) {
            $operationals = $operationals->whereIn('dept_id', $departments->pluck('id'));
        }

        return $operationals->get();
    }

    public function getPosition() {
        $list_position_bios = collect($this->cachedBioMasterList(
            'positions',
            fn (array $params) => $this->service->get_positions($params)
        ));

        $list_position_db = Position::select('id as position_id', 'position_id as id', 'position_name', 'must_attend', 'permanently', 'extra_pay', 'enable_extra_break_time', 'extra_break_time')->get();

        $positions = $list_position_bios->map(function ($item) use ($list_position_db) {
            $position_db = $list_position_db->firstWhere('id', $item['id']);
            if ($position_db) {
                return array_merge($item, $position_db->toArray());
            }

            return $item;
        });

        return $positions;
    }

    public function getDevice() {
        $page_size = $this->service->get_devices([])["count"];
        $list_device_bios = collect($this->service->get_devices(["page_size" => $page_size])['data']);

        $list_device_db = Device::select('id as device_id', 'device_id as id', 'punch_type')->get();

        $devices = $list_device_bios->map(function ($item) use ($list_device_db) {
            $device_db = $list_device_db->firstWhere('id', $item['id']);
            if ($device_db) {
                return array_merge($item, $device_db->toArray());
            }

            return $item;
        });

        return $devices;
    }

    public function getDepartment() {
        $list_department_bios = collect($this->cachedBioMasterList(
            'departments',
            fn (array $params) => $this->service->get_departments($params)
        ));

        $list_department_db = Department::select('id as dept_id', 'dept_id as id', 'sitting_money', 'still_paid', 'status')->get();

        $departments = $list_department_bios->map(function ($item) use ($list_department_db) {
            $department_db = $list_department_db->firstWhere('id', $item['id']);
            if ($department_db) {
                return array_merge($item, $department_db->toArray());
            }

            return array_merge($item, ['status' => 'active']);
        });

        return $departments->where('status', 'active');
    }

    private function normalizeDepartmentsCollection(Collection|array|null $departments): Collection
    {
        if (empty($departments)) {
            return collect();
        }

        if ($departments instanceof Collection) {
            return $departments->filter()->values();
        }

        if (isset($departments['id'])) {
            return collect([$departments]);
        }

        return collect($departments)->filter()->values();
    }

    private function resolveDepartmentsFromCodes(string|array|null $departmentCodes, ?Collection $list_department = null): Collection
    {
        if (empty($departmentCodes)) {
            return collect();
        }

        $codes = is_array($departmentCodes) ? $departmentCodes : [$departmentCodes];
        $codes = array_values(array_filter($codes, fn ($code) => $code !== null && $code !== ''));

        if (empty($codes)) {
            return collect();
        }

        $departments = $list_department ?? $this->getDepartment();

        return collect($codes)
            ->map(function ($code) use ($departments) {
                $byCode = $departments->firstWhere('dept_code', (string) $code);
                if (!empty($byCode)) {
                    return $byCode;
                }

                return $departments->firstWhere('id', is_numeric($code) ? (int) $code : $code);
            })
            ->filter()
            ->unique('id')
            ->values();
    }

    private function departmentsApiIds(Collection $departments): ?string
    {
        $ids = $departments->pluck('id')->filter()->unique()->values();

        return $ids->isEmpty() ? null : $ids->implode(',');
    }

    public function getEmployee(
        Collection|array|null $departments = null,
        Collection $list_department = null,
        Collection $list_position = null,
        ?Collection $prefetched_bios = null
    ) {
        $list_department = $list_department ?? collect();
        $list_position = $list_position ?? collect();
        $departments = $this->normalizeDepartmentsCollection($departments);

        $list_employee_bios = collect();

        if ($prefetched_bios !== null) {
            // Sudah diambil bersamaan dengan punch (prefetchEmployeesAndTransactions).
            $list_employee_bios = $prefetched_bios;
        } elseif ($departments->isNotEmpty()) {
            $departmentIds = $this->departmentsApiIds($departments);
            $response = $this->fetchAllPages(
                fn (array $params) => $this->service->get_employees($params),
                self::BIO_PAGE_SIZE_MASTER,
                ['departments' => $departmentIds]
            );
            $list_employee_bios = collect($response['data'] ?? []);
        } else {
            $response = $this->fetchAllPages(
                fn (array $params) => $this->service->get_employees($params),
                self::BIO_PAGE_SIZE_MASTER
            );
            $list_employee_bios = collect($response['data'] ?? []);
        }

        $list_employee_bios_ids = $list_employee_bios->pluck('id')->unique()->values()->toArray();

        $business_id = Session::get('business_id');
        $list_employee_db = Employee::where('business_id', $business_id)->whereIn('emp_id', $list_employee_bios_ids)
            ->select('id as emp_id', 'business_id', 'emp_id as id', 'emp_code', 'daily_salary', 'payment_period')
            ->get();

        $employees = $list_employee_bios->map(function ($item) use ($list_employee_db, $list_department, $list_position) {
            if(!empty($item['position'])) {
                $position = $list_position->firstWhere('id', $item['position']['id']);
                if ($position) {
                    $item['position'] = array_merge($item['position'], $position);
                }
            }

            $department = $list_department->firstWhere('id', $item['department']['id']);
            if ($department) {
                $item['department'] = array_merge($item['department'], $department);
            }

            $employee_db = $list_employee_db->firstWhere('id', $item['id']);
            if ($employee_db) {
                $employee_db->emp_code = $item['emp_code'];
                return array_merge($item, $employee_db->toArray());
            } else {
                // untuk default data karyawan
                $item['payment_period'] = "weekly";
                $item['daily_salary'] = 0;
            }

            return $item;
        });

        $filtered = $employees->filter(function ($item) {
            return isset($item['attemployee']) && $item['attemployee']['enable_attendance']; // Hanya ambil user dengan umur lebih dari 21
        });

        return $filtered;
    }

    private function getTimetableWindowLimits(Carbon $date, Timetable $timetable): array
    {
        $check_in = Carbon::parse($date->format('Y-m-d') . ' ' . $timetable->check_in);
        $check_out = Carbon::parse($date->format('Y-m-d') . ' ' . $timetable->check_out)
            ->addDays($timetable->cross_day ?? 0);

        return [
            'check_in' => $check_in,
            'check_out' => $check_out,
            'check_in_limit_min' => $check_in->copy()->subMinutes($timetable->check_in_min),
            'check_in_limit_plus' => $check_in->copy()->addMinutes($timetable->check_in_plus),
            'check_out_limit_min' => $check_out->copy()->subMinutes($timetable->check_out_min),
            'check_out_limit_plus' => $check_out->copy()->addMinutes($timetable->check_out_plus),
            'check_out_limit_ot' => $check_out->copy()
                ->addHours($timetable->duration_ot_limit ?? 0)
                ->addMinutes($timetable->duration_ot_limit_plus ?? 0),
        ];
    }

    private function getCheckoutCollectUpperLimit(array $limits): Carbon
    {
        return $limits['check_out_limit_ot']->gt($limits['check_out_limit_plus'])
            ? $limits['check_out_limit_ot']
            : $limits['check_out_limit_plus'];
    }

    private function resolveCheckOutLimitBreakTime(
        Carbon $checkOutLimitMin,
        int $durationBreakTime,
        bool $hasBreakPunches,
        bool $isWithoutBreak,
    ): Carbon {
        $limit = $checkOutLimitMin->copy();

        // Batas pulang dikurangi durasi istirahat hanya jika:
        // - tidak ada punch istirahat, dan
        // - timetable mengaktifkan "Bisa tanpa istirahat" (is_without_break).
        // Flag ini tidak memengaruhi validasi grup, hanya batas pulang.
        if (!$hasBreakPunches && $isWithoutBreak) {
            $limit->subMinutes($durationBreakTime);
        }

        return $limit;
    }

    private function getTimetableDurationBreakTime(Timetable $timetable, ?array $employee = null): int
    {
        $duration = $timetable->timetable_has_break_time->sum(fn ($item) => $item->break_time->duration ?? 0);

        if (!empty($employee['position']) && $employee['position']['enable_extra_break_time'] && !empty($employee['position']['extra_break_time'])) {
            $duration += $employee['position']['extra_break_time'];
        }

        return $duration;
    }

    private function beginGroupingLog(?string $empCode): void
    {
        $this->groupingLogContext = [
            'emp_code' => $empCode,
        ];
    }

    private function endGroupingLog(): void
    {
        $this->groupingLogContext = null;
    }

    private function withGroupingLogContext(array $context): void
    {
        if ($this->groupingLogContext === null) {
            return;
        }

        $this->groupingLogContext = array_merge($this->groupingLogContext, $context);
    }

    private function logGrouping(string $step, array $data = []): void
    {
        if ($this->groupingLogContext === null) {
            return;
        }

        $empCode = $this->groupingLogContext['emp_code'] ?? null;
        if (!in_array($empCode, ['192341'], true)) {
            return;
        }

        // Log::info('[ATTENDANCE_GROUPING] ' . $step, array_merge($this->groupingLogContext, $data));
    }

    private function formatLimitsForLog(array $limits): array
    {
        return [
            'check_in' => $limits['check_in']->format('H:i'),
            'check_out' => $limits['check_out']->format('H:i'),
            'check_in_limit_min' => $limits['check_in_limit_min']->format('H:i'),
            'check_in_limit_plus' => $limits['check_in_limit_plus']->format('H:i'),
            'check_out_limit_min' => $limits['check_out_limit_min']->format('H:i'),
            'check_out_limit_plus' => $limits['check_out_limit_plus']->format('H:i'),
            'check_out_limit_ot' => $limits['check_out_limit_ot']->format('H:i'),
        ];
    }

    private function punchTimesFromCollection(Collection $punches): array
    {
        return $punches
            ->map(fn ($item) => Carbon::parse($item['punch_time'])->format('Y-m-d H:i'))
            ->values()
            ->all();
    }

    private function sortTimetablesSource(Collection $timetablesSource): Collection
    {
        return $timetablesSource
            ->sortBy(function ($item) {
                $timetable = $item->timetable;
                $checkIn = Carbon::parse($timetable->check_in)->format('His');

                return sprintf('%01d-%06s', (int) ($timetable->cross_day ?? 0), $checkIn);
            })
            ->values();
    }

    private function hasPrevDayDayShiftCheckout(
        Carbon $date,
        Collection $prevDateAttendance,
        Collection $timetablesSource,
    ): bool {
        $prevDate = $date->copy()->subDay();

        foreach ($timetablesSource as $item) {
            $dayTimetable = $item->timetable;
            if ($dayTimetable->cross_day ?? 0) {
                continue;
            }

            $dayLimits = $this->getTimetableWindowLimits($prevDate, $dayTimetable);
            $dayCheckoutUpper = $this->getCheckoutCollectUpperLimit($dayLimits);

            if ($prevDateAttendance->contains(function ($log) use ($dayLimits, $dayCheckoutUpper) {
                $logTime = Carbon::parse($log['punch_time']);
                return $logTime->between($dayLimits['check_out_limit_min'], $dayCheckoutUpper);
            })) {
                return true;
            }
        }

        return false;
    }

    private function hasDayShiftCheckInOnDate(
        Collection $dateAttendance,
        Carbon $date,
        Collection $timetablesSource,
    ): bool {
        foreach ($timetablesSource as $item) {
            $dayTimetable = $item->timetable;
            if ($dayTimetable->cross_day ?? 0) {
                continue;
            }

            $dayLimits = $this->getTimetableWindowLimits($date, $dayTimetable);
            if ($dateAttendance->contains(function ($log) use ($dayLimits) {
                $logTime = Carbon::parse($log['punch_time']);
                return $logTime->between($dayLimits['check_in_limit_min'], $dayLimits['check_in_limit_plus']);
            })) {
                return true;
            }
        }

        return false;
    }

    private function isCrossDayShiftCheckout(
        Carbon $punchTime,
        Carbon $date,
        Collection $prevDateAttendance,
        Collection $timetablesSource,
    ): bool {
        // Hanya berbasis window timetable:
        // check-in malam kemarin yang BUKAN sisa shift siang + checkout/OT malam.
        // Tanpa hardcode jam.
        $prevDate = $date->copy()->subDay();

        // Kalau kemarin sudah ada datang shift siang, punch ~19:xx biasanya pulang/lembur
        // siang (overlap window datang malam) — jangan anggap check-in malam.
        if ($this->hasDayShiftCheckInOnDate($prevDateAttendance, $prevDate, $timetablesSource)) {
            return false;
        }

        foreach ($timetablesSource as $item) {
            $nightTimetable = $item->timetable;
            if (!($nightTimetable->cross_day ?? 0)) {
                continue;
            }

            $nightLimits = $this->getTimetableWindowLimits($prevDate, $nightTimetable);
            $nightCheckoutUpper = $this->getCheckoutCollectUpperLimit($nightLimits);

            $hadNightCheckIn = $prevDateAttendance->contains(function ($log) use ($nightLimits) {
                $logTime = Carbon::parse($log['punch_time']);
                return $logTime->between($nightLimits['check_in_limit_min'], $nightLimits['check_in_limit_plus']);
            });

            if (!$hadNightCheckIn) {
                continue;
            }

            $inNightCheckoutWindow = $punchTime->between(
                $nightLimits['check_out_limit_min'],
                $nightCheckoutUpper,
            );

            if ($inNightCheckoutWindow) {
                return true;
            }
        }

        return false;
    }

    private function isBreakPunchInShiftWindow(Carbon $punchTime, array $limits): bool
    {
        return $punchTime->gt($limits['check_in_limit_plus'])
            && $punchTime->lt($limits['check_out_limit_min']);
    }

    private function countDayShiftMiddlePunchesBefore(
        Collection $dateAttendances,
        array $dayLimits,
        Carbon $beforeTime,
    ): int {
        return $dateAttendances->filter(function ($log) use ($dayLimits, $beforeTime) {
            $logTime = Carbon::parse($log['punch_time']);

            return $logTime->lt($beforeTime)
                && $this->isBreakPunchInShiftWindow($logTime, $dayLimits);
        })->count();
    }

    private function shouldSkipNightShiftCheckInAnchor(
        Carbon $punchTime,
        Carbon $date,
        Collection $dateAttendances,
        Collection $prevDateAttendance,
        Collection $timetablesSource,
    ): bool {
        $hasNightFollowUpActivity = false;
        foreach ($timetablesSource as $nightItem) {
            $nightTimetable = $nightItem->timetable;
            if (!($nightTimetable->cross_day ?? 0)) {
                continue;
            }

            $nightLimits = $this->getTimetableWindowLimits($date, $nightTimetable);
            $nightFollowUpCount = $dateAttendances->filter(function ($log) use ($punchTime, $nightLimits) {
                $logTime = Carbon::parse($log['punch_time']);

                return $logTime->gt($punchTime)
                    && $logTime->between($nightLimits['check_in_limit_min'], $nightLimits['check_out_limit_ot']);
            })->count();

            if ($nightFollowUpCount > 0) {
                $hasNightFollowUpActivity = true;
                break;
            }
        }

        foreach ($timetablesSource as $item) {
            $dayTimetable = $item->timetable;
            if ($dayTimetable->cross_day ?? 0) {
                continue;
            }

            $dayLimits = $this->getTimetableWindowLimits($date, $dayTimetable);

            $hasDayShiftMorningCheckIn = $dateAttendances->contains(function ($log) use ($dayLimits, $date, $dayTimetable, $timetablesSource, $prevDateAttendance) {
                $logTime = Carbon::parse($log['punch_time']);
                if (!$logTime->between($dayLimits['check_in_limit_min'], $dayLimits['check_in_limit_plus'])) {
                    return false;
                }

                return !$this->shouldSkipCheckInAnchor(
                    $logTime,
                    $dayLimits['check_in_limit_min'],
                    $prevDateAttendance,
                    collect(),
                    $date,
                    $dayTimetable,
                    $timetablesSource,
                );
            });

            if (!$hasDayShiftMorningCheckIn) {
                continue;
            }

            if ($punchTime->lt($dayLimits['check_out'])) {
                continue;
            }

            $dayShiftPunchesUntilNightAnchor = $dateAttendances
                ->filter(function ($log) use ($dayLimits, $punchTime) {
                    $logTime = Carbon::parse($log['punch_time']);

                    return $logTime->between($dayLimits['check_in_limit_min'], $dayLimits['check_out_limit_ot'])
                        && $logTime->lte($punchTime);
                })
                ->values();

            if ($this->resolveTimetableGroupLevel($dayShiftPunchesUntilNightAnchor, $dayTimetable, $dayLimits) === 0) {
                continue;
            }

            // Jika ada aktivitas lanjutan malam (mis. 22:xx, 23:xx), biarkan diproses sebagai shift malam.
            if ($hasNightFollowUpActivity) {
                $this->logGrouping('NIGHT_ANCHOR_SKIP: ada aktivitas malam lanjutan setelah anchor', [
                    'anchor_punch' => $punchTime->format('Y-m-d H:i'),
                    'day_timetable_id' => $dayTimetable->id,
                    'day_timetable_name' => $dayTimetable->name,
                ]);
                continue;
            }

            $this->logGrouping('NIGHT_ANCHOR_SKIP: shift pagi sudah valid sebelum anchor malam', [
                'anchor_punch' => $punchTime->format('Y-m-d H:i'),
                'day_timetable_id' => $dayTimetable->id,
                'day_punches' => $this->punchTimesFromCollection($dayShiftPunchesUntilNightAnchor),
            ]);

            return true;
        }

        $this->logGrouping('NIGHT_ANCHOR_TAKE: tidak di-skip', [
            'anchor_punch' => $punchTime->format('Y-m-d H:i'),
            'has_night_follow_up' => $hasNightFollowUpActivity,
        ]);

        return false;
    }

    private function shouldSkipCheckInAnchor(
        Carbon $punchTime,
        Carbon $checkInLimitMin,
        Collection $prevDateAttendance,
        Collection $priorSameDayAttendances,
        Carbon $date,
        Timetable $currentTimetable,
        Collection $timetablesSource,
        int $masaJedaHours = 6,
    ): bool {
        $masaJedaStart = $checkInLimitMin->copy()->subHours($masaJedaHours);

        $hasLogInMasaJeda = $prevDateAttendance->contains(function ($log) use ($masaJedaStart, $checkInLimitMin) {
            $logTime = Carbon::parse($log['punch_time']);
            return $logTime->between($masaJedaStart, $checkInLimitMin);
        });

        if ($hasLogInMasaJeda) {
            return true;
        }

        $hasLogInMasaJeda = $priorSameDayAttendances->contains(function ($log) use ($masaJedaStart, $checkInLimitMin) {
            $logTime = Carbon::parse($log['punch_time']);
            return $logTime->between($masaJedaStart, $checkInLimitMin);
        });

        if ($hasLogInMasaJeda) {
            return true;
        }

        if ($currentTimetable->cross_day ?? 0) {
            return false;
        }

        // Kalau kemarin sudah ada pulang di window checkout/OT shift siang,
        // punch pagi ini jangan dianggap sisa shift malam.
        if ($this->hasPrevDayDayShiftCheckout($date, $prevDateAttendance, $timetablesSource)) {
            return false;
        }

        return $this->isCrossDayShiftCheckout($punchTime, $date, $prevDateAttendance, $timetablesSource);
    }

    private function isPunchCheckInForOtherTimetable(
        Carbon $punchTime,
        Timetable $currentTimetable,
        Carbon $date,
        Collection $timetablesSource,
    ): bool {
        foreach ($timetablesSource as $item) {
            $other = $item->timetable;
            if ($other->id === $currentTimetable->id) {
                continue;
            }

            $limits = $this->getTimetableWindowLimits($date, $other);
            if ($punchTime->between($limits['check_in_limit_min'], $limits['check_in_limit_plus'])) {
                return true;
            }
        }

        return false;
    }

    private function hasBreakPunchesBetween(
        Collection $punches,
        array $limits,
    ): bool {
        if ($punches->count() <= 2) {
            return false;
        }

        $middlePunches = $punches->filter(function ($item) use ($limits) {
            $punchTime = Carbon::parse($item['punch_time']);

            return $this->isBreakPunchInShiftWindow($punchTime, $limits);
        });

        return $middlePunches->count() >= 2;
    }

    /**
     * Menentukan level validasi sebuah grup punch untuk satu timetable.
     *
     * Level 1: ada punch istirahat dan pulang (hanya untuk timetable yang punya istirahat).
     * Level 2: check-in valid dan pulang valid, tanpa bukti istirahat.
     * Level 3: setengah hari.
     * 0: tidak valid.
     *
     * Flag is_without_break tidak dipakai di sini. Flag hanya memengaruhi batas pulang
     * lewat resolveCheckOutLimitBreakTime().
     */
    private function resolveTimetableGroupLevel(
        Collection $collectedPunches,
        Timetable $timetable,
        array $limits,
        ?array $employee = null,
    ): int {
        $punchTimes = $this->punchTimesFromCollection($collectedPunches);
        $logBase = [
            'timetable_id' => $timetable->id,
            'timetable_name' => $timetable->name,
            'is_without_break' => (bool) $timetable->is_without_break,
            'cross_day' => (int) ($timetable->cross_day ?? 0),
            'punches' => $punchTimes,
            'windows' => $this->formatLimitsForLog($limits),
        ];

        if ($collectedPunches->isEmpty()) {
            $this->logGrouping('VALIDASI_GAGAL: tidak ada punch', $logBase);

            return 0;
        }

        $firstPunch = Carbon::parse($collectedPunches->first()['punch_time']);
        if (!$firstPunch->between($limits['check_in_limit_min'], $limits['check_in_limit_plus'])) {
            $this->logGrouping('VALIDASI_GAGAL: punch pertama di luar window check-in', array_merge($logBase, [
                'first_punch' => $firstPunch->format('Y-m-d H:i'),
            ]));

            return 0;
        }

        $durationBreakTime = $this->getTimetableDurationBreakTime($timetable, $employee);
        $hasBreakPunches = $this->hasBreakPunchesBetween($collectedPunches, $limits);
        $effectiveCheckOutMin = $this->resolveCheckOutLimitBreakTime(
            $limits['check_out_limit_min'],
            $durationBreakTime,
            $hasBreakPunches,
            (bool) $timetable->is_without_break,
        );

        $checkoutCollectUpperLimit = $this->getCheckoutCollectUpperLimit($limits);
        $hasCheckoutPunchInWindow = $collectedPunches->contains(function ($item) use ($checkoutCollectUpperLimit, $effectiveCheckOutMin) {
            $punchTime = Carbon::parse($item['punch_time']);

            return $punchTime->between($effectiveCheckOutMin, $checkoutCollectUpperLimit);
        });
        $hasPunchAtOrAfterFullCheckOut = $collectedPunches->contains(function ($item) use ($limits) {
            return Carbon::parse($item['punch_time'])->gte($limits['check_out_limit_min']);
        });
        $hasOwnBreakConfig = $timetable->timetable_has_break_time !== null
            && $timetable->timetable_has_break_time->isNotEmpty();

        // Level 1: punch istirahat terbukti + pulang. Timetable tanpa konfigurasi istirahat
        // tidak boleh lolos level ini, walaupun punch-nya terlihat seperti istirahat.
        if ($hasOwnBreakConfig && $hasBreakPunches && ($hasCheckoutPunchInWindow || $hasPunchAtOrAfterFullCheckOut)) {
            $this->logGrouping('VALIDASI_LEVEL_1: istirahat + pulang', $logBase);

            return 1;
        }

        // Level 2: check-in valid + pulang valid, tanpa bukti istirahat.
        if ($collectedPunches->count() >= 2 && $hasCheckoutPunchInWindow) {
            $this->logGrouping('VALIDASI_LEVEL_2: check-in + pulang tanpa istirahat', array_merge($logBase, [
                'punch_count' => $collectedPunches->count(),
                'has_checkout_in_window' => $hasCheckoutPunchInWindow,
            ]));

            return 2;
        }

        // Level 3: setengah hari. Aktivitas setelah datang, durasi >= work_time/2,
        // dan punch terakhir masih sebelum batas pulang efektif.
        $lastPunch = Carbon::parse($collectedPunches->last()['punch_time']);
        $workingDuration = $firstPunch->diffInMinutes($lastPunch);
        $halfWorkTime = ((int) ($timetable->work_time ?? 0)) / 2;
        $hasActivityAfterCheckIn = $collectedPunches->contains(function ($item) use ($limits) {
            return Carbon::parse($item['punch_time'])->gt($limits['check_in_limit_plus']);
        });
        $leftBeforeFullCheckout = $lastPunch->lt($effectiveCheckOutMin);

        $validHalfDay = $hasActivityAfterCheckIn
            && $leftBeforeFullCheckout
            && $halfWorkTime > 0
            && $workingDuration >= $halfWorkTime;

        if ($validHalfDay) {
            $this->logGrouping('VALIDASI_LEVEL_3: setengah hari', array_merge($logBase, [
                'working_duration' => $workingDuration,
                'half_work_time' => $halfWorkTime,
            ]));

            return 3;
        }

        $this->logGrouping('VALIDASI_GAGAL: tidak memenuhi level 1, 2, atau 3', array_merge($logBase, [
            'punch_count' => $collectedPunches->count(),
            'working_duration' => $workingDuration,
            'half_work_time' => $halfWorkTime,
            'has_activity_after_check_in' => $hasActivityAfterCheckIn,
            'left_before_full_checkout' => $leftBeforeFullCheckout,
            'has_break_punches' => $hasBreakPunches,
            'has_checkout_in_window' => $hasCheckoutPunchInWindow,
        ]));

        return 0;
    }

    private function collectPunchesForTimetable(
        Collection $dateAttendances,
        Timetable $timetable,
        Carbon $date,
        Collection $timetablesSource,
        Collection $prevDateAttendance,
        int $masaJedaHours,
    ): Collection {
        $limits = $this->getTimetableWindowLimits($date, $timetable);
        $checkoutCollectUpperLimit = $this->getCheckoutCollectUpperLimit($limits);
        $collected = collect();
        $priorSameDay = collect();
        $anchorFound = false;

        // Tahap 1 — Identify: cari anchor check-in untuk timetable ini.
        // Tahap 2 — Scope: setelah ketemu, ambil SEMUA punch dalam
        // [check_in_min … OT max], tanpa skip overlap check-in shift lain.
        foreach ($dateAttendances as $attendance) {
            $punchTime = Carbon::parse($attendance['punch_time']);
            $punchLabel = $punchTime->format('Y-m-d H:i');

            if ($punchTime->lt($limits['check_in_limit_min']) || $punchTime->gt($checkoutCollectUpperLimit)) {
                $this->logGrouping('COLLECT_SKIP: di luar window / OT max', [
                    'punch' => $punchLabel,
                    'timetable_id' => $timetable->id,
                    'timetable_name' => $timetable->name,
                    'checkout_collect_upper' => $checkoutCollectUpperLimit->format('Y-m-d H:i'),
                ]);
                continue;
            }

            if (!$anchorFound) {
                if (!$punchTime->between($limits['check_in_limit_min'], $limits['check_in_limit_plus'])) {
                    $this->logGrouping('COLLECT_SKIP: bukan anchor check-in', [
                        'punch' => $punchLabel,
                        'timetable_id' => $timetable->id,
                        'timetable_name' => $timetable->name,
                    ]);
                    $priorSameDay->push($attendance);
                    continue;
                }

                if ($timetable->cross_day ?? 0) {
                    if ($this->shouldSkipNightShiftCheckInAnchor($punchTime, $date, $dateAttendances, $prevDateAttendance, $timetablesSource)) {
                        $this->logGrouping('COLLECT_SKIP: skip anchor shift malam', [
                            'punch' => $punchLabel,
                            'timetable_id' => $timetable->id,
                            'timetable_name' => $timetable->name,
                        ]);
                        $priorSameDay->push($attendance);
                        continue;
                    }
                } elseif ($this->shouldSkipCheckInAnchor(
                    $punchTime,
                    $limits['check_in_limit_min'],
                    $prevDateAttendance,
                    $priorSameDay,
                    $date,
                    $timetable,
                    $timetablesSource,
                    $masaJedaHours,
                )) {
                    $this->logGrouping('COLLECT_SKIP: skip anchor (masa jeda / cross-day pagi)', [
                        'punch' => $punchLabel,
                        'timetable_id' => $timetable->id,
                        'timetable_name' => $timetable->name,
                    ]);
                    $priorSameDay->push($attendance);
                    continue;
                }

                $anchorFound = true;
                $this->logGrouping('COLLECT_ANCHOR', [
                    'punch' => $punchLabel,
                    'timetable_id' => $timetable->id,
                    'timetable_name' => $timetable->name,
                    'ot_max' => $checkoutCollectUpperLimit->format('Y-m-d H:i'),
                ]);
            }

            $this->logGrouping('COLLECT_TAKE', [
                'punch' => $punchLabel,
                'timetable_id' => $timetable->id,
                'timetable_name' => $timetable->name,
            ]);
            $collected->push($attendance);
            $priorSameDay->push($attendance);
        }

        $this->logGrouping('COLLECT_HASIL', [
            'timetable_id' => $timetable->id,
            'timetable_name' => $timetable->name,
            'anchor_found' => $anchorFound,
            'ot_max' => $checkoutCollectUpperLimit->format('Y-m-d H:i'),
            'punches' => $this->punchTimesFromCollection($collected),
        ]);

        return $collected;
    }

    private function isPunchInDayShiftCheckInWindow(
        Carbon $punchTime,
        Carbon $date,
        Collection $timetablesSource,
    ): bool {
        foreach ($timetablesSource as $item) {
            $other = $item->timetable;
            if ($other->cross_day ?? 0) {
                continue;
            }

            $dayLimits = $this->getTimetableWindowLimits($date, $other);
            if ($punchTime->between($dayLimits['check_in_limit_min'], $dayLimits['check_in_limit_plus'])) {
                return true;
            }
        }

        return false;
    }

    private function getCrossDayHardUpperLimit(
        Carbon $nextDate,
        Collection $timetablesSource,
    ): Carbon {
        $hardUpper = null;

        foreach ($timetablesSource as $item) {
            $other = $item->timetable;
            if (!($other->cross_day ?? 0)) {
                continue;
            }

            $nightLimits = $this->getTimetableWindowLimits($nextDate, $other);
            if ($hardUpper === null || $nightLimits['check_in_limit_min']->lt($hardUpper)) {
                $hardUpper = $nightLimits['check_in_limit_min']->copy();
            }
        }

        if ($hardUpper === null) {
            return $nextDate->copy()->setTime(12, 0, 0);
        }

        return $hardUpper;
    }

    private function fetchCrossDayPunches(
        Timetable $timetable,
        Carbon $date,
        array $limits,
        Collection $attendanceEmployee,
        Collection $collectedPunches,
        Collection $timetablesSource,
        ?array $employee = null,
    ): Collection {
        $crossDay = (int) ($timetable->cross_day ?? 0);
        if ($crossDay <= 0) {
            return collect();
        }

        // Batas atas penarikan: max lembur shift malam (duration_ot_limit), dan tidak melewati
        // check-in malam berikutnya.
        $otUpper = $this->getCheckoutCollectUpperLimit($limits);
        $crossDayPunches = collect();

        for ($i = 0; $i < $crossDay; $i++) {
            $nextDate = $date->copy()->addDays($i + 1);
            $nextDateString = $nextDate->format('Y-m-d');

            $nextDateAttendance = $attendanceEmployee->get($nextDateString, collect());
            if ($nextDateAttendance->isEmpty()) {
                continue;
            }

            $nightHardUpper = $this->getCrossDayHardUpperLimit($nextDate, $timetablesSource);
            $hardUpper = $otUpper->lt($nightHardUpper) ? $otUpper->copy() : $nightHardUpper->copy();

            $sortedNext = $nextDateAttendance->sortBy('punch_time')->values();

            foreach ($sortedNext as $index => $attendance) {
                $punchTime = Carbon::parse($attendance['punch_time']);

                if ($punchTime->gte($hardUpper)) {
                    break;
                }

                $inDayShiftCheckIn = $this->isPunchInDayShiftCheckInWindow(
                    $punchTime,
                    $nextDate,
                    $timetablesSource,
                );

                // Di luar window check-in shift siang: tidak ambigu, milik malam sampai batas lembur.
                // Tap terlambat yang tidak sah untuk hari berikutnya juga ikut di sini.
                if (!$inDayShiftCheckIn) {
                    $crossDayPunches->push($attendance);
                    continue;
                }

                // Punch ambigu: berada di window check-in shift siang hari berikutnya.

                // Aturan 1: kalau diambil membuat grup malam valid di Level 1, ambil untuk malam.
                $nightGroupWithPunch = $collectedPunches->merge($crossDayPunches)->push($attendance)->values();
                if ($this->resolveTimetableGroupLevel($nightGroupWithPunch, $timetable, $limits, $employee) === 1) {
                    $this->logGrouping('CROSS_DAY_AMBIL: aturan 1, malam Level 1 dengan punch ini', [
                        'punch' => $punchTime->format('Y-m-d H:i'),
                        'timetable_id' => $timetable->id,
                        'timetable_name' => $timetable->name,
                    ]);
                    $crossDayPunches->push($attendance);
                    continue;
                }

                // Aturan 2: kalau hari berikutnya membentuk grup valid dengan punch ini, punch
                // milik hari berikutnya. Penarikan berhenti di sini.
                $nextDayGroup = $sortedNext
                    ->slice($index)
                    ->filter(fn ($item) => Carbon::parse($item['punch_time'])->lt($hardUpper))
                    ->values();

                if ($this->isNextDayDayShiftGroupValid($nextDate, $nextDayGroup, $timetablesSource, $punchTime, $employee)) {
                    $this->logGrouping('CROSS_DAY_STOP: aturan 2, hari berikutnya punya grup valid', [
                        'punch' => $punchTime->format('Y-m-d H:i'),
                        'timetable_id' => $timetable->id,
                        'timetable_name' => $timetable->name,
                    ]);
                    break 2;
                }

                // Aturan 3: hari berikutnya tidak membentuk grup valid, punch diambil untuk malam
                // sebagai pulang. Penarikan lanjut sampai batas lembur.
                $this->logGrouping('CROSS_DAY_AMBIL: aturan 3, hari berikutnya tidak valid', [
                    'punch' => $punchTime->format('Y-m-d H:i'),
                    'timetable_id' => $timetable->id,
                    'timetable_name' => $timetable->name,
                ]);
                $crossDayPunches->push($attendance);
            }
        }

        return $crossDayPunches;
    }

    /**
     * Cek apakah punch ambigu (awal grup hari berikutnya) membentuk grup valid untuk
     * salah satu shift siang di hari berikutnya.
     */
    private function isNextDayDayShiftGroupValid(
        Carbon $nextDate,
        Collection $nextDayGroup,
        Collection $timetablesSource,
        Carbon $punchTime,
        ?array $employee,
    ): bool {
        if ($nextDayGroup->isEmpty()) {
            return false;
        }

        foreach ($timetablesSource as $item) {
            $dayTimetable = $item->timetable;
            if ($dayTimetable->cross_day ?? 0) {
                continue;
            }

            $dayLimits = $this->getTimetableWindowLimits($nextDate, $dayTimetable);
            if (!$punchTime->between($dayLimits['check_in_limit_min'], $dayLimits['check_in_limit_plus'])) {
                continue;
            }

            if ($this->resolveTimetableGroupLevel($nextDayGroup, $dayTimetable, $dayLimits, $employee) > 0) {
                return true;
            }
        }

        return false;
    }

    private function removePunchesFromEmployee(
        Collection $punches,
        Collection $attendanceEmployee,
    ): void {
        if ($punches->isEmpty()) {
            return;
        }

        $removeTimestamps = $punches
            ->map(fn ($item) => Carbon::parse($item['punch_time'])->timestamp)
            ->all();

        foreach ($attendanceEmployee as $dateString => $dayAttendances) {
            $attendanceEmployee[$dateString] = collect($dayAttendances)->reject(function ($attendance) use ($removeTimestamps) {
                return in_array(Carbon::parse($attendance['punch_time'])->timestamp, $removeTimestamps, true);
            })->values();
        }
    }

    private function removePunchesFromCollection(Collection $pool, Collection $toRemove): Collection
    {
        if ($toRemove->isEmpty()) {
            return $pool;
        }

        $removeTimestamps = $toRemove
            ->map(fn ($item) => Carbon::parse($item['punch_time'])->timestamp)
            ->all();

        return $pool->reject(function ($attendance) use ($removeTimestamps) {
            return in_array(Carbon::parse($attendance['punch_time'])->timestamp, $removeTimestamps, true);
        })->values();
    }

    /**
     * Operational satu bagian untuk rentang $range_dates, di-key per tanggal.
     * Hasilnya sama untuk semua karyawan di bagian itu, jadi bisa diambil sekali lalu
     * diteruskan ke attendanceTimetableGrouping() lewat $operationals_by_date.
     */
    public function getOperationalsForGrouping(Shift $department_shift, Collection $range_dates): Collection
    {
        $start_date_range = Carbon::parse($range_dates->first()['date']);
        $end_date_range = Carbon::parse($range_dates->last()['date']);
        $business_id = Session::get('business_id');

        return Operational::where('business_id', $business_id)
            ->whereBetween('date', [$start_date_range->format('Y-m-d'), $end_date_range->format('Y-m-d')])
            ->where('dept_id', $department_shift->dept_id)
            ->with([
                'operational_has_timetables.timetable' => fn($q) => $q->select(
                    'id', 'name', 
                    'check_in', 'check_out', 
                    'check_in_min', 'check_in_plus', 
                    'check_out_min', 'check_out_plus', 
                    'check_in_plusmn', 'check_out_plusmn', 
                    'warning_check_in_min', 'warning_check_in_plus', 
                    'warning_check_out_min', 'warning_check_out_plus',  
                    'cross_day', 'work_time', 'is_without_break', 
                    'ot_roundone_hr', 'ot_roundhalf_hr', 'ot_period', 
                    'ot_pay', 'enable_extra_pay', 'extra_pay', 
                    'duration_count_one_shift', 'duration_ot_limit', 'duration_ot_limit_plus',
                    'duration_rice_shift'
                ),
                'operational_has_timetables.timetable.timetable_has_break_time.break_time',
            ])
            ->get()
            ->keyBy('date');
    }

    public function attendanceTimetableGrouping(
        ?Shift $department_shift = null,
        Collection $attendance_employee,
        Collection $range_dates,
        $emp_code,
        ?array $employee = null,
        ?Collection $operationals_by_date = null,
    ) {
        if(empty($department_shift)) return $attendance_employee;

        $this->beginGroupingLog($emp_code);
        $this->logGrouping('MULAI_GROUPING', [
            'dept_id' => $department_shift->dept_id,
            'date_range' => $range_dates->pluck('date')->values()->all(),
        ]);

        $operationals = $operationals_by_date ?? $this->getOperationalsForGrouping($department_shift, $range_dates);

        $masaJedaAbsensi = 6;

        $attendance_employee_timetable = collect([]);

        $range_date_count = count($range_dates);
        foreach ($range_dates as $iDate => $range_date) {
            if ($iDate == $range_date_count - 1) {
                continue;
            }

            $date = Carbon::parse($range_date['date']);
            $date_string = $date->format('Y-m-d');

            $timetables_source = collect([]);
            $operational = $operationals->get($date_string);

            if ($operational) {
                $timetables_source = $this->sortTimetablesSource(
                    $operational->operational_has_timetables->where('status', 'active')->values(),
                );
            } else {
                $dayOfWeek = $range_date['holiday']['status'] ? 0 : $date->dayOfWeek;
                $shiftday = $department_shift->shiftdays->firstWhere('code_day', $dayOfWeek);
                if ($shiftday) {
                    $timetables_source = $this->sortTimetablesSource($shiftday->shiftday_has_timetables);
                }
            }

            $date_attendances = collect($attendance_employee->get($date_string, collect()));

            if ($timetables_source->isEmpty()) {
                continue;
            }

            $this->withGroupingLogContext(['date' => $date_string]);
            $this->logGrouping('HARI_MULAI', [
                'punches_hari_ini' => $this->punchTimesFromCollection($date_attendances),
                'urutan_timetable' => $timetables_source->map(fn ($item) => [
                    'id' => $item->timetable->id,
                    'name' => $item->timetable->name,
                    'cross_day' => (int) ($item->timetable->cross_day ?? 0),
                    'check_in' => $item->timetable->check_in,
                    'check_out' => $item->timetable->check_out,
                    'is_without_break' => (bool) $item->timetable->is_without_break,
                ])->values()->all(),
            ]);

            $attendance_timetable = collect([]);
            $prev_date_string = $date->copy()->subDay()->format('Y-m-d');
            $prev_date_attendance = collect($attendance_employee->get($prev_date_string, collect()));

            // Semua timetable yang lolos diberi level. Pemilih tiga putaran dijalankan setelah loop.
            $candidates = collect([]);

            foreach ($timetables_source as $timetableSourceItem) {
                $timetable = $timetableSourceItem->timetable;

                if ($date_attendances->isEmpty()) {
                    $this->logGrouping('HARI_SELESAI: punch habis dipakai timetable sebelumnya');
                    break;
                }

                if ($attendance_timetable->has($timetable->id)) {
                    continue;
                }

                $limits = $this->getTimetableWindowLimits($date, $timetable);
                $this->logGrouping('TIMETABLE_CEK', [
                    'timetable_id' => $timetable->id,
                    'timetable_name' => $timetable->name,
                    'windows' => $this->formatLimitsForLog($limits),
                    'sisa_punch' => $this->punchTimesFromCollection($date_attendances),
                ]);

                $collectedPunches = $this->collectPunchesForTimetable(
                    $date_attendances,
                    $timetable,
                    $date,
                    $timetables_source,
                    $prev_date_attendance,
                    $masaJedaAbsensi,
                );

                if ($collectedPunches->isEmpty()) {
                    $this->logGrouping('TIMETABLE_LOLOS: tidak ada punch terkumpul', [
                        'timetable_id' => $timetable->id,
                        'timetable_name' => $timetable->name,
                    ]);
                    continue;
                }

                $crossDayPunches = $this->fetchCrossDayPunches(
                    $timetable,
                    $date,
                    $limits,
                    $attendance_employee,
                    $collectedPunches,
                    $timetables_source,
                    $employee,
                );

                $groupPunches = $collectedPunches->merge($crossDayPunches)->values();
                if ($crossDayPunches->isNotEmpty()) {
                    $this->logGrouping('CROSS_DAY_DITAMBAH', [
                        'timetable_id' => $timetable->id,
                        'cross_day_punches' => $this->punchTimesFromCollection($crossDayPunches),
                        'group_punches' => $this->punchTimesFromCollection($groupPunches),
                    ]);
                }

                $level = $this->resolveTimetableGroupLevel($groupPunches, $timetable, $limits, $employee);

                // $groupingEmpCode = $this->groupingLogContext['emp_code'] ?? null;
                // if (in_array($groupingEmpCode, ['192341'], true)) {
                //     Log::info("[ATTENDANCE_GROUPING][{$groupingEmpCode}] resolveTimetableGroupLevel", [
                //         'date' => $date_string,
                //         'timetable_id' => $timetable->id,
                //         'timetable_name' => $timetable->name,
                //         'level' => $level,
                //         'is_without_break' => (bool) $timetable->is_without_break,
                //         'work_time' => $timetable->work_time,
                //         'windows' => $this->formatLimitsForLog($limits),
                //         'group_punches' => $this->punchTimesFromCollection($groupPunches),
                //     ]);
                // }

                if ($level <= 0) {
                    continue;
                }

                $candidates->push([
                    'timetable' => $timetable,
                    'level' => $level,
                    'collected' => $collectedPunches,
                    'cross_day' => $crossDayPunches,
                    'group' => $groupPunches,
                ]);
            }

            // Tiga putaran lintas timetable: Level 1 untuk semua kandidat dulu, lalu Level 2,
            // lalu Level 3. Di dalam satu level, urutan sortTimetablesSource() yang menentukan.
            $selected = null;
            foreach ([1, 2, 3] as $round) {
                $selected = $candidates->firstWhere('level', $round);
                if ($selected !== null) {
                    break;
                }
            }

            if ($selected !== null) {
                $selectedTimetable = $selected['timetable'];
                $attendance_timetable->put($selectedTimetable->id, $selected['group']);
                $this->logGrouping('TIMETABLE_TERPAKAI', [
                    'timetable_id' => $selectedTimetable->id,
                    'timetable_name' => $selectedTimetable->name,
                    'level' => $selected['level'],
                    'group_punches' => $this->punchTimesFromCollection($selected['group']),
                ]);

                $date_attendances = $this->removePunchesFromCollection($date_attendances, $selected['collected']);
                // Hapus dari pool bersama juga (same-day + cross-day), supaya hari
                // berikutnya tidak memakai ulang punch yang sudah masuk timetable terpilih.
                $this->removePunchesFromEmployee(
                    $selected['collected']->merge($selected['cross_day'])->values(),
                    $attendance_employee,
                );

                $this->logGrouping('TIMETABLE_STOP: pemenang putaran level ' . $selected['level'], [
                    'timetable_id' => $selectedTimetable->id,
                    'timetable_name' => $selectedTimetable->name,
                ]);
            }

            $this->logGrouping('HARI_HASIL', [
                'timetable_terpakai' => $attendance_timetable->map(fn ($punches, $tid) => [
                    'timetable_id' => $tid,
                    'punches' => $this->punchTimesFromCollection($punches),
                ])->values()->all(),
                'sisa_punch' => $this->punchTimesFromCollection($date_attendances),
            ]);

            $attendance_employee_timetable->put($date_string, $attendance_timetable);
        }

        $this->logGrouping('SELESAI_GROUPING');
        $this->endGroupingLog();

        return $attendance_employee_timetable;
    }

  
    public function shiftCheck(
        array $employee, 
        Collection $range_date = null,
        Collection $attendances,
        Timetable $timetable,
    ) {
        $empCode = $employee['emp_code'] ?? null;
        $debugEmp = in_array($empCode, ['192341'], true);

        $result = collect([
            'key' => $range_date['key'],
            'date' => $range_date['date'],
            'emp_code' => $empCode,
            'emp_name' => trim(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? '')),
            'timetable' => null,
            'working' => collect(['start_punch' => null, 'end_punch' => null, "status" => false, "info" => null]),
            'break_time' => collect(['start_punch' => null, 'end_punch' => null, "status" => false, "info" => null]),
            'operational' => collect(['date' => $range_date['date'], 'tso_status' => false, 'lb_status' => false, 'overtime_adjustment' => null, "status" => false, "info" => null]),
            'total_shifted_overtime' => 0,
            'total_hk' => 0,
            'total_hk_bonus' => 0,
            'total_jl' => 0,
            'total_hk_pay' => 0,
            'total_overtime' => 0,
            'total_food' => 0,
        ]);

        $date = Carbon::parse($range_date['date']);
        $date_string = $date->format('Y-m-d');

        $check_in = Carbon::parse($date_string ." ". $timetable->check_in);
        $check_out = Carbon::parse($date_string ." ". $timetable->check_out)->addDays($timetable->cross_day ?? 0);
        $work_time = $timetable->work_time;

        $check_in_limit_min = $check_in->copy()->subMinutes($timetable->check_in_min);
        $check_in_limit_plus = $check_in->copy()->addMinutes($timetable->check_in_plus);
        $check_out_limit_min = $check_out->copy()->subMinutes($timetable->check_out_min);
        $check_out_limit_plus = $check_out->copy()->addMinutes($timetable->check_out_plus);

        // if ($debugEmp) {
        //     Log::info("[SHIFT_CHECK][{$empCode}] START", [
        //         'date' => $date_string,
        //         'timetable_id' => $timetable->id,
        //         'timetable_name' => $timetable->name,
        //         'check_in_window' => [
        //             $check_in_limit_min->format('Y-m-d H:i'),
        //             $check_in_limit_plus->format('Y-m-d H:i'),
        //         ],
        //         'check_out_window' => [
        //             $check_out_limit_min->format('Y-m-d H:i'),
        //             $check_out_limit_plus->format('Y-m-d H:i'),
        //         ],
        //         'work_time' => $work_time,
        //         'punches' => $attendances->map(fn ($item) => $item['punch_time'] ?? null)->values()->all(),
        //         'attendance_count' => $attendances->count(),
        //     ]);
        // }

        $warning_check_in_limit_min = $check_in->copy()->subMinutes($timetable->warning_check_in_min);
        $warning_check_in_limit_plus = $check_in->copy()->addMinutes($timetable->warning_check_in_plus);
        $warning_check_out_limit_min = $check_out->copy()->subMinutes($timetable->warning_check_out_min);
        $warning_check_out_limit_plus = $check_out->copy()->addMinutes($timetable->warning_check_out_plus);

        $first_attendance = $attendances->first();
        $last_attendance = null;
        $first_break_time = null;
        $last_break_time = null;

        $attendance_count = $attendances->count();
        if($attendance_count > 1) {
            $last_attendance = $attendances->last();
        }

        if($attendance_count > 2) {
            $limits = [
                'check_in_limit_plus' => $check_in_limit_plus,
                'check_out_limit_min' => $check_out_limit_min,
            ];
            $break_time_attendance = $attendances->filter(function ($item) use ($limits) {
                $punch_time = Carbon::parse($item['punch_time']);
                return $this->isBreakPunchInShiftWindow($punch_time, $limits);
            });

            $break_time_attendance_count = $break_time_attendance->count();
            if($break_time_attendance_count > 0) {
                $first_break_time = $break_time_attendance->first();
                if($break_time_attendance_count > 1) {
                    $last_break_time = $break_time_attendance->last();
                }
            }
        } 

        $result['working']['start_punch'] = $first_attendance ? $first_attendance['punch_time'] : null;
        $result['working']['end_punch'] =  $last_attendance ? $last_attendance['punch_time'] : null;
        $result['break_time']['start_punch'] = $first_break_time ? $first_break_time['punch_time'] : null;
        $result['break_time']['end_punch'] = $last_break_time ? $last_break_time['punch_time'] : null;

        $duration_break_time = $this->getTimetableDurationBreakTime($timetable, $employee);
        $hasBreakPunches = !empty($result['break_time']['start_punch']) && !empty($result['break_time']['end_punch']);
        $check_out_limit_break_time = $this->resolveCheckOutLimitBreakTime(
            $check_out_limit_min,
            $duration_break_time,
            $hasBreakPunches,
            (bool) $timetable->is_without_break,
        );
       
        if(!empty($result['working']['start_punch']) && !empty($result['working']['end_punch'])) {
            $start_punch = Carbon::parse($result['working']['start_punch']);
            $end_punch = Carbon::parse($result['working']['end_punch']);

            if ($start_punch->between($check_in_limit_min, $check_in_limit_plus)) {
                $result['timetable'] = collect([
                    'id' => $timetable->id,
                    'name' => $timetable->name,
                    'check_in' => $timetable->check_in,
                    'check_in_min' => $timetable->check_in_min,
                    'check_in_plus' => $timetable->check_in_plus,
                    'check_in_plus' => $timetable->check_in_plus,
                    'warning_check_in_min' => $timetable->warning_check_in_min,
                    'warning_check_in_plus' => $timetable->warning_check_in_plus,
                    'check_out' => $timetable->check_out,
                    'check_out_min' => $timetable->check_out_min,
                    'check_out_plus' => $timetable->check_out_plus,
                    'warning_check_out_min' => $timetable->warning_check_out_min,
                    'warning_check_out_plus' => $timetable->warning_check_out_plus,
                    'cross_day' => $timetable->cross_day,
                    'work_time' => $timetable->work_time,
                    'ot_roundone_hr' => $timetable->ot_roundone_hr,
                    'ot_roundhalf_hr' => $timetable->ot_roundhalf_hr,
                    'ot_period' => $timetable->ot_period,
                    'ot_pay' => $timetable->ot_pay,
                    'enable_extra_pay' => $timetable->enable_extra_pay,
                    'extra_pay' => $timetable->extra_pay,
                    'duration_rice_shift' => $timetable->duration_rice_shift,
                    'duration_count_one_shift' => $timetable->duration_count_one_shift,
                    'duration_break_time' => $duration_break_time,
                    'is_without_break' => $timetable->is_without_break,
                ]);

                if($start_punch->gt($warning_check_in_limit_plus)) {
                    $diffInMinutes = $start_punch->diffInMinutes($warning_check_in_limit_plus);
                    $hours = floor($diffInMinutes / 60);
                    $minutes = $diffInMinutes % 60;
                    if ($hours > 0) {
                        $formattedDiff = "{$hours} jam " . ($minutes > 0 ? "{$minutes} menit" : "");
                    } else {
                        $formattedDiff = "{$minutes} menit";
                    }

                    $result['working']['status'] = false;
                    $result['working']['info'] = "Absensi terlambat $formattedDiff";
                } else if($end_punch->lt($warning_check_out_limit_min)) {
                    $diffInMinutes = $end_punch->diffInMinutes($warning_check_out_limit_min);
                    $hours = floor($diffInMinutes / 60);
                    $minutes = $diffInMinutes % 60;
                    if ($hours > 0) {
                        $formattedDiff = "{$hours} jam " . ($minutes > 0 ? "{$minutes} menit" : "");
                    } else {
                        $formattedDiff = "{$minutes} menit";
                    }

                    $result['working']['status'] = false;
                    $result['working']['info'] = "Absensi kurang $formattedDiff";
                } else if($end_punch->gte($check_out_limit_break_time)) {
                    $result['working']['status'] = true;
                    $result['working']['info'] = 'Absensi sudah sesuai jadwal';
                } else {
                    $working_duration = $start_punch->diffInMinutes($end_punch);
                    if($working_duration >= ($work_time / 2)) {
                        $result['working']['status'] = false;
                        $result['working']['info'] = 'Absensi pulang setengah hari';
                    } else {
                        $result['working']['status'] = false;
                        $result['working']['info'] = 'Absensi pulang tidak sesuai jadwal';
                    }
                }
            } else {
                $result['working']['status'] = false;
                $result['working']['info'] = 'Absensi tidak sesuai jadwal';
            }
        } else if(empty($result['working']['start_punch']) && empty($result['working']['end_punch'])) {
            $result['working']['status'] = false;
            $result['working']['info'] = 'Tidak ada absensi';
        } else if(empty($result['working']['start_punch'])) {
            $result['working']['status'] = false;
            $result['working']['info'] = 'Tidak ada absensi di waktu datang kerja';
        } else if(empty($result['working']['end_punch'])) {
            $result['working']['status'] = false;
            $result['working']['info'] = 'Tidak ada absensi di waktu pulang kerja';
        }

        if($duration_break_time != 0) {
            if(!empty($result['break_time']['start_punch']) && !empty($result['break_time']['end_punch'])) {
                $start_break_time_punch = Carbon::parse($result['break_time']['start_punch']);
                $end_break_time_punch = Carbon::parse($result['break_time']['end_punch']);

                $break_duration = $start_break_time_punch->diffInMinutes($end_break_time_punch);
                if($break_duration > $duration_break_time) {
                    $result['break_time']['status'] = false;

                    $exceeded_minutes = $duration_break_time - $break_duration;
                    $formatted_time = $this->formatDuration($exceeded_minutes);

                    $result['break_time']['info'] = "Istirahat melebihi batas " . ($formatted_time);
                } else if($break_duration < $duration_break_time) {
                    $result['break_time']['status'] = true;

                    $exceeded_minutes = $duration_break_time - $break_duration;
                    $formatted_time = $this->formatDuration($exceeded_minutes);

                    $result['break_time']['info'] = "Istirahat kurang $formatted_time";
                } else {
                    $result['break_time']['status'] = true;
                    $result['break_time']['info'] = 'Istirahat sudah sesuai jadwal';
                }
            } else if(empty($result['working']['start_punch']) && empty($result['working']['end_punch'])) {
                $result['working']['status'] = true;
                $result['working']['info'] = 'Tidak ada absensi';
            } else if(empty($result['break_time']['start_punch'])) {
                $result['break_time']['status'] = true;
                $result['break_time']['info'] = 'Tidak ada absensi di waktu awal istirahat';
            } else if(empty($result['break_time']['end_punch'])) {
                $result['break_time']['status'] = true;
                $result['break_time']['info'] = 'Tidak ada absensi di waktu selesai istirahat';
            }
        } else { 
            if(!empty($result['break_time']['start_punch'])|| !empty($result['break_time']['end_punch'])) {
                $result['break_time']['status'] = false;
                $result['break_time']['info'] = 'Terdapat absensi di waktu istrahat, padahal dijadwal tidak ada';
            }
        }

        // if ($debugEmp) {
        //     Log::info("[SHIFT_CHECK][{$empCode}] RESULT", [
        //         'date' => $date_string,
        //         'timetable_set' => !empty($result['timetable']),
        //         'timetable_name' => $result['timetable']['name'] ?? null,
        //         'start_punch' => $result['working']['start_punch'],
        //         'end_punch' => $result['working']['end_punch'],
        //         'working_status' => $result['working']['status'],
        //         'working_info' => $result['working']['info'],
        //         'check_in_limit_min' => $check_in_limit_min->format('Y-m-d H:i'),
        //         'check_in_limit_plus' => $check_in_limit_plus->format('Y-m-d H:i'),
        //     ]);
        // }

        return $result;
    }

    public function operationalCheck(
        array $employee, 
        Collection $range_date = null,
        Collection $shift_data,
        Operational $operational,
    ) {
        $result = collect([
            'tso_status' => false,
            'lb_status' => false,
            'overtime_adjustment' => null,
            'status' => false,
            'info' => null,
        ]);

        $date = Carbon::parse($range_date['date']);
        $date_string = $date->format('Y-m-d');

        if(!empty($shift_data['timetable'])) {
            $timetable_operational = $operational->operational_has_timetables
            ? $operational->operational_has_timetables->firstWhere('timetable_id', $shift_data['timetable']['id'])
            : null;

            if ($timetable_operational && $timetable_operational->status === 'active') {
                $duration_break_time = $shift_data['timetable']['duration_break_time'];
                $end_punch = Carbon::parse($shift_data['working']['end_punch']);
                
                $check_out = Carbon::parse($date_string ." ". $shift_data['timetable']['check_out'])->addDays($shift_data['timetable']['cross_day'] ?? 0);
                $check_out_limit_min = $check_out->copy()->subMinutes($shift_data['timetable']['check_out_min']);
                $hasBreakPunches = !empty($shift_data['break_time']['start_punch']) && !empty($shift_data['break_time']['end_punch']);
                $check_out_limit_break_time = $this->resolveCheckOutLimitBreakTime(
                    $check_out_limit_min,
                    $duration_break_time,
                    $hasBreakPunches,
                    (bool) ($shift_data['timetable']['is_without_break'] ?? false),
                );

                if ($shift_data['total_shifted_overtime'] > 0) {
                    $total_overtime = $shift_data['total_jl'] * ($shift_data['total_shifted_overtime'] + 1);
                } else {
                    $total_overtime = $shift_data['total_jl'];
                }

                if ($end_punch->gte($check_out_limit_break_time)) {
                    if ($total_overtime == $timetable_operational->ot_limit) {
                        // OPERATIONAL SUDAH SEASUAI
                        $result['status'] = true;
                        $result['info'] = 'Absensi sudah sesuai operational';
                    } else if ($total_overtime < $timetable_operational->ot_limit) {
                        // LEMBUR LEBIH KECIL,DARI WAKTU LEMBUR OPERATIONAL
                        $result['status'] = false;
                        $result['info'] = 'Lembur karyawan tidak sesuai operational';
                        $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
                    } else if ($total_overtime > $timetable_operational->ot_limit) {
                        // LEMBUR LEBIH BESAR,DARI WAKTU LEMBUR OPERATIONAL
                        $result['status'] = false;
                        $result['info'] = 'Lembur karyawan tidak sesuai operational';
                        $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
                    }
                } else {
                    // OPERATIONAL HADIR, KARYAWAN HADIR TETAPI TIDAK SESUAI DENGAN SHIFT
                    $result['status'] = false;
                    $result['info'] = 'Absensi tidak sesuai operational';
                    $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
                }
            } else {
                $result['status'] = false;
                $result['info'] = 'Operasional diliburkan, tetapi karyawan masuk';
            }
        } else {
            $result['status'] = true;
            $result['lb_status'] = true;
            $result['info'] = 'Sudah sesuai, karena (OPERATIONAL DILIBURKAN DAN KARYAWAN TIDAK MASUK)';
        }
        // if(count($attendance_dailly_data['shifts']) != 0) {
        //     $shift_data = $attendance_dailly_data['shifts'][0];

        //     if(!empty($shift_data['timetable'])) {
        //         $timetable_operational = $operational->operational_has_timetables
        //         ? $operational->operational_has_timetables->firstWhere('timetable_id', $shift_data['timetable']['id'])
        //         : null;

        //         // Log::info("timetable_operational === ");
        //         // Log::info($timetable_operational);

        //         if ($timetable_operational && $timetable_operational->status === 'active') {
        //             $end_punch = Carbon::parse($shift_data['working']['end_punch']);
                    
        //             $check_out = Carbon::parse($date_string ." ". $shift_data['timetable']['check_out'])->addDays($shift_data['timetable']['cross_day'] ?? 0);
        //             $check_out_limit_min = $check_out->copy()->subMinutes($shift_data['timetable']['check_out_min']);
        //             $check_out_limit_break_time = $check_out_limit_min->copy();
        //             if(empty($shift_data['break_time']['start_punch']) || empty($shift_data['break_time']['end_punch'])) {
        //                 if(!$shift_data['timetable']['is_without_break']) {
        //                     $check_out_limit_break_time->subMinutes($duration_break_time);
        //                 }
        //             }

        //             if ($shift_data['total_shifted_overtime'] > 0) {
        //                 $total_overtime = $shift_data['total_jl'] * ($shift_data['total_shifted_overtime'] + 1);
        //             } else {
        //                 $total_overtime = $shift_data['total_jl'];
        //             }

        //             if ($end_punch->gte($check_out_limit_break_time)) {
        //                 if ($total_overtime == $timetable_operational->ot_limit) {
        //                     // OPERATIONAL SUDAH SEASUAI
        //                     $result['status'] = true;
        //                     $result['info'] = 'Absensi sudah sesuai operational';
        //                 } else if ($total_overtime < $timetable_operational->ot_limit) {
        //                     // LEMBUR LEBIH KECIL,DARI WAKTU LEMBUR OPERATIONAL
        //                     $result['status'] = false;
        //                     $result['info'] = 'Lembur karyawan tidak sesuai operational';
        //                     $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
        //                 } else if ($total_overtime > $timetable_operational->ot_limit) {
        //                     // LEMBUR LEBIH BESAR,DARI WAKTU LEMBUR OPERATIONAL
        //                     $result['status'] = false;
        //                     $result['info'] = 'Lembur karyawan tidak sesuai operational';
        //                     $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
        //                 }
        //             } else {
        //                 // OPERATIONAL HADIR, KARYAWAN HADIR TETAPI TIDAK SESUAI DENGAN SHIFT
        //                 $result['status'] = false;
        //                 $result['info'] = 'Absensi tidak sesuai operational';
        //                 $result['overtime_adjustment'] = $lembur - $timetable_operational->ot_limit;
        //             }
        //         } else {
        //             $result['status'] = false;
        //             $result['info'] = 'Operasional diliburkan, tetapi karyawan masuk';
        //         }
        //     } else {
        //         $result['status'] = false;
        //         $result['info'] = 'Operasional diliburkan, tetapi karyawan masuk';
        //     }
            
        // } else {
        //     $result['status'] = true;
        //     $result['lb_status'] = true;
        //     $result['info'] = 'Sudah sesuai, karena (OPERATIONAL DILIBURKAN DAN KARYAWAN TIDAK MASUK)';

        // }

        // if ($timetable_operational->status == 'active') {
        //     $end_punch = Carbon::parse($shift_data['working']['end_punch']);
            
        //     $check_out = Carbon::parse($date_string ." ". $shift_data['timetable']['check_out'])->addDays($shift_data['timetable']['cross_day'] ?? 0);
        //     $check_out_limit_min = $check_out->copy()->subMinutes($shift_data['timetable']['check_out_min']);
        //     $check_out_limit_break_time = $check_out_limit_min->copy();
        //     if(empty($shift_data['break_time']['start_punch']) || empty($shift_data['break_time']['end_punch'])) {
        //         if(!$shift_data['timetable']['is_without_break']) {
        //             $check_out_limit_break_time->subMinutes($duration_break_time);
        //         }
        //     }

        //     if ($shift_data['total_shifted_overtime'] > 0) {
        //         $total_overtime = $shift_data['total_jl'] * ($shift_data['total_shifted_overtime'] + 1);
        //     } else {
        //         $total_overtime = $shift_data['total_jl'];
        //     }

        //     if ($end_punch->gte($check_out_limit_break_time)) {
        //         if ($total_overtime == $timetable_operational->ot_limit) {
        //             // OPERATIONAL SUDAH SEASUAI
        //             $result['status'] = true;
        //             $result['info'] = 'Absensi sudah sesuai operational';
        //         } else if ($total_overtime < $timetable_operational->ot_limit) {
        //             // LEMBUR LEBIH KECIL,DARI WAKTU LEMBUR OPERATIONAL
        //             $result['status'] = false;
        //             $result['info'] = 'Lembur karyawan tidak sesuai operational';
        //             $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
        //         } else if ($total_overtime > $timetable_operational->ot_limit) {
        //             // LEMBUR LEBIH BESAR,DARI WAKTU LEMBUR OPERATIONAL
        //             $result['status'] = false;
        //             $result['info'] = 'Lembur karyawan tidak sesuai operational';
        //             $result['overtime_adjustment'] = $total_overtime - $timetable_operational->ot_limit;
        //         }
        //     } else {
        //         // OPERATIONAL HADIR, KARYAWAN HADIR TETAPI TIDAK SESUAI DENGAN SHIFT
        //         $result['status'] = false;
        //         $result['info'] = 'Absensi tidak sesuai operational';
        //         $result['overtime_adjustment'] = $lembur - $timetable_operational->ot_limit;
        //     }

        // } else {
        //     $result['status'] = false;

        //     $result['lb_status'] = true;

        //     $result['info'] = 'Operasional diliburkan, tetapi karyawan masuk';
        // }

        // $tso_db = AttendanceTso::where('tso_date', $date_string)
        //     ->where('emp_id', $employee['id'])
        //     ->where('operational_id', $operational->id)
        //     ->where('timetable_id', $shift_data['timetable']['id'])
        //     ->first();

        // if (!empty($tso_db)) {
        //     $result['tso_status'] = true;
        //     $result['status'] = true;
        //     $result['info'] = 'kehadiran karyawan telah Disetujui';
        // }


        // $lb_db = AttendanceLb::where('tso_date', $date_string)
        // ->where('emp_id', $employee['id'])
        // ->where('operational_id', $operational->id)
        // ->where('timetable_id', $shift_data['timetable']['id'])
        // ->first();

        // if (!empty($attendance_lb_db)) {
        //     $result['lb_status'] = true;
        // }

        return $result;
    }

    public function checkLb(
        array $employee, 
        Collection $range_date = null,
        Collection $attendance_data
    ) {
        $result = collect(['status' => false]);

        $date = Carbon::parse($range_date['date']);
        $date_string = $date->format('Y-m-d');

        $lb_db = AttendanceLb::where('lb_date', $date_string)->where('emp_id', $employee['id'])->first();
        if (!empty($lb_db)) {
            $result['status'] = $lb_db->lb_status == 'accept';
        } 

        return $result;
    }
   
    public function calculatedSalary(
        Collection $shift_data,
    ) {
        $result = collect(['total_hk' => 0, 'total_hk_bonus' => 0]);
        
        $date = Carbon::parse($shift_data['date']);
        $date_string = $date->format('Y-m-d');

        $check_in = Carbon::parse($date_string . " " . $shift_data['timetable']['check_in']);
        $check_out = Carbon::parse($date_string . " " . $shift_data['timetable']['check_out']);
        $work_time = $shift_data['timetable']['work_time'];

        $check_in_limit_min = $check_in->copy()->subMinutes($shift_data['timetable']['check_in_min']);
        $check_in_limit_plus = $check_in->copy()->addMinutes($shift_data['timetable']['check_in_plus']);
        $check_out_limit_min = $check_out->copy()->subMinutes($shift_data['timetable']['check_out_min']);
        $check_out_limit_plus = $check_out->copy()->addMinutes($shift_data['timetable']['check_out_plus']);

        $duration_break_time = $shift_data['timetable']['duration_break_time'];
        $hasBreakPunches = !empty($shift_data['break_time']['start_punch']) && !empty($shift_data['break_time']['end_punch']);
        $check_out_limit_break_time = $this->resolveCheckOutLimitBreakTime(
            $check_out_limit_min,
            $duration_break_time,
            $hasBreakPunches,
            (bool) ($shift_data['timetable']['is_without_break'] ?? false),
        );

        $start_punch = Carbon::parse($shift_data['working']['start_punch']);
        $end_punch = Carbon::parse($shift_data['working']['end_punch']);

        // if (in_array($shift_data['emp_code'] ?? null, ['192341'], true)) {
        //     Log::info('[HALF_DAY_CHECK]', [
        //         'emp_code' => $shift_data['emp_code'] ?? null,
        //         'emp_name' => $shift_data['emp_name'] ?? null,
        //         'date' => $date_string,
        //         'timetable' => $shift_data['timetable']['name'] ?? null,
        //         'start_punch' => $start_punch->format('Y-m-d H:i:s'),
        //         'end_punch' => $end_punch->format('Y-m-d H:i:s'),
        //     ]);
        // }
        // Log::info($check_out);
        // Log::info($shift_data['timetable']);
        // Log::info($check_out_limit_min);
        // Log::info($check_out_limit_break_time);
        // Log::info($end_punch);

        if ($start_punch->between($check_in_limit_min, $check_in_limit_plus)) {
            if($end_punch->gte($check_out_limit_break_time)) {
                // Log::info("jalan ek sini kan");
                $result['total_hk'] += 1;

                if($shift_data['timetable']['enable_extra_pay']) {
                    $result['total_hk_bonus'] += $shift_data['timetable']['extra_pay'];
                }
            } else {
                $working_duration = $start_punch->diffInMinutes($end_punch);
                $half_work_time = $work_time / 2;
                $is_half_day = $working_duration >= $half_work_time;

                // Log::info('[HALF_DAY_CHECK]', [
                //     'emp_code' => $shift_data['emp_code'] ?? null,
                //     'emp_name' => $shift_data['emp_name'] ?? null,
                //     'date' => $date_string,
                //     'timetable' => $shift_data['timetable']['name'] ?? null,
                //     'start_punch' => $start_punch->format('Y-m-d H:i:s'),
                //     'end_punch' => $end_punch->format('Y-m-d H:i:s'),
                //     'working_duration' => $working_duration,
                //     'work_time' => $work_time,
                //     'half_work_time' => $half_work_time,
                //     'check_out_limit_break_time' => $check_out_limit_break_time->format('Y-m-d H:i:s'),
                //     'is_half_day' => $is_half_day,
                // ]);

                if($is_half_day) {
                    $result['total_hk'] += 0.5;

                    if($shift_data['timetable']['enable_extra_pay']) {
                        $result['total_hk_bonus'] += $shift_data['timetable']['extra_pay'];
                    }
                }
            }
        }

        return $result;
    }

    public function calculatedOvertime(
        Collection $shift_data,
    ) {
        $result = collect([
            'total_shifted_overtime' => 0,
            'total_jl' => 0,
            'total_overtime' => 0,
        ]);

        $date = Carbon::parse($shift_data['date']);
        $date_string = $date->format('Y-m-d');

        $check_in = Carbon::parse($date_string . " " . $shift_data['timetable']['check_in']);
        $check_out = Carbon::parse($date_string . " " . $shift_data['timetable']['check_out']);
        $check_out_cross_day = $check_out->copy()->addDays($shift_data['timetable']['cross_day'] ?? 0);

        $check_out_limit_break_time = $this->resolveCheckOutLimitBreakTime(
            $check_out_cross_day,
            (int) ($shift_data['timetable']['duration_break_time'] ?? 0),
            !empty($shift_data['break_time']['start_punch']) && !empty($shift_data['break_time']['end_punch']),
            (bool) ($shift_data['timetable']['is_without_break'] ?? false),
        );
        
        $start_punch = Carbon::parse($shift_data['working']['start_punch']);
        $end_punch = Carbon::parse($shift_data['working']['end_punch']);

        // if ($start_punch->lt($check_in)) {
        //     $minutes = $start_punch->diffInMinutes($check_in);
        //     $hours = intdiv($minutes, 60);
        //     $remaining_minutes = $minutes % 60;

        //     $result['total_jl'] += $hours;

        //     if (!empty($shift_data['timetable']['ot_roundone_hr']) && !empty($shift_data['timetable']['ot_roundhalf_hr'])) {
        //         if ($remaining_minutes >= $shift_data['timetable']['ot_roundhalf_hr'] && $remaining_minutes < $shift_data['timetable']['ot_roundone_hr']) {
        //             $result['total_jl'] += 0.5;
        //         } else if ($remaining_minutes >= $shift_data['timetable']['ot_roundone_hr']) {
        //             $result['total_jl'] += 1;
        //         }
        //     }
        // }

        if ($end_punch->gte($check_out_limit_break_time)) {
            $minutes = $end_punch->diffInMinutes($check_out_limit_break_time);
            $hours = intdiv($minutes, 60);
            $remaining_minutes = $minutes % 60;

            $result['total_jl'] += $hours;

            if (!empty($shift_data['timetable']['ot_roundone_hr']) && !empty($shift_data['timetable']['ot_roundhalf_hr'])) {
                if ($remaining_minutes >= $shift_data['timetable']['ot_roundhalf_hr'] && $remaining_minutes < $shift_data['timetable']['ot_roundone_hr']) {
                    $result['total_jl'] += 0.5;
                } else if ($remaining_minutes >= $shift_data['timetable']['ot_roundone_hr']) {
                    $result['total_jl'] += 1;
                }
            }
        }

        if (!empty($shift_data['timetable']['duration_count_one_shift'])) {
            if ($shift_data['timetable']['duration_count_one_shift'] <= $result['total_jl']) {
                $result['total_shifted_overtime'] += floor($result['total_jl'] / ($shift_data['timetable']['duration_count_one_shift']));
                $result['total_jl'] = $result['total_jl'] - ($shift_data['timetable']['duration_count_one_shift'] * $result['total_shifted_overtime']);
            }
        }
        
        if ($shift_data['timetable']['ot_period'] && $shift_data['timetable']['ot_pay']) {
            $result['total_overtime'] += ((($result['total_jl'] ?? 0) * 60) / $shift_data['timetable']['ot_period']) * $shift_data['timetable']['ot_pay'];
        } else {
            $result['total_overtime'] += $result['total_jl'];
        }

        return $result;
    }

    public function calculatedFood(
        Collection $shift_data,
    ) {
        $result = collect(['total_food' => 0]);
        if ($shift_data['total_shifted_overtime'] > 0) {
            $lembur = $shift_data['total_jl'] * ($shift_data['total_shifted_overtime'] + 1);
        } else {
            $lembur = $shift_data['total_jl'];
        }

        if (!empty($shift_data['timetable']['duration_rice_shift']) && $lembur > $shift_data['timetable']['duration_rice_shift']) {
            $result['total_food'] += floor($lembur / $shift_data['timetable']['duration_rice_shift']);
        }

        return $result;
    }

    /**
     * Ambil data kasbon semua karyawan satu bagian sekaligus, supaya calculatedLoan()
     * tidak menjalankan query per karyawan. Query dan filternya sama dengan calculatedLoan().
     *
     * @param Collection $employees karyawan satu bagian (setiap item punya 'id')
     * @return array{kasbons: Collection, last_payments: Collection}
     */
    public function prefetchLoanData($start_date, $end_date, array $department, Collection $employees): array
    {
        $business_id = Session::get('business_id');
        $emp_ids = $employees->pluck('id')->filter(fn ($id) => $id !== null)->unique()->values()->all();

        $kasbons = collect();
        $last_payments = collect();

        if (!empty($emp_ids)) {
            $kasbons = EmployeeDebt::with(['employee_debt_pays' => function ($query) {
                    $query->select('id', 'employee_debt_id', 'debt_payment_date', 'payment');
                }])
                ->where('business_id', $business_id)
                ->where('paid', 0)
                ->whereIn('emp_id', $emp_ids)
                ->get()
                ->groupBy('emp_id');
        }

        // Pembayaran periode terakhir hanya dibutuhkan kalau ada karyawan yang punya kasbon.
        if ($kasbons->isNotEmpty()) {
            $latest_td_id = SalaryArchiveTh::whereDate('start_date', '>=', $start_date)
                ->whereDate('end_date', '<=', $end_date)
                ->where('dept_id', $department['id'])
                ->join('salary_archive_tds as td', 'td.salary_archive_th_id', '=', 'salary_archive_ths.id')
                ->orderByDesc('td.created_at')
                ->value('td.id');

            $last_payments = SalaryArchiveTdEmp::whereIn('emp_id', $kasbons->keys()->all())
                ->where('salary_archive_td_id', $latest_td_id)
                ->orderBy('id')
                ->get()
                ->groupBy('emp_id')
                ->map(fn ($rows) => $rows->first());
        }

        return ['kasbons' => $kasbons, 'last_payments' => $last_payments];
    }

    public function calculatedLoan(
        $start_date,
        $end_date,
        array|null $department = null, 
        array|null $employee = null,
        $final_total,
        ?array $loan_prefetch = null,
    ) {
        $result = collect([
            'employee_debt_id' => null,
            'total_loan_paid' => 0,
            'total_loan_balance' => 0,
            'loan_installment_count' => '0/0',
            'total_loan_paid_for_payroll' => 0,
            'total_loan_balance_for_payroll' => 0,
            'loan_installment_count_for_payroll' => '0/0',
        ]);

        $business_id = Session::get('business_id');

        // Ambil semua kasbon aktif karyawan
        if ($loan_prefetch !== null) {
            $kasbons = $loan_prefetch['kasbons']->get($employee['id'], collect());
        } else {
            $kasbons = EmployeeDebt::with(['employee_debt_pays' => function ($query) {
                    $query->select('id', 'employee_debt_id', 'debt_payment_date', 'payment');
                }])
                ->where('business_id', $business_id)
                ->where('paid', 0)
                ->where('emp_id', $employee['id'])
                ->get();
        }

        $firstKasbon = $kasbons->first();
        if (!$firstKasbon) return $result;
        $result['employee_debt_id'] = $firstKasbon->id;

        if ($loan_prefetch !== null) {
            $last_kasbon_payment = $loan_prefetch['last_payments']->get($employee['id']);
        } else {
            $latest_td_id = SalaryArchiveTh::whereDate('start_date', '>=', $start_date)
                ->whereDate('end_date', '<=', $end_date)
                ->where('dept_id', $department['id'])
                ->join('salary_archive_tds as td', 'td.salary_archive_th_id', '=', 'salary_archive_ths.id')
                ->orderByDesc('td.created_at')
                ->value('td.id');

            $last_kasbon_payment = SalaryArchiveTdEmp::where('emp_id', $employee['id'])
                ->where('salary_archive_td_id', $latest_td_id)
                ->first();
        }

        // Total hutang dan cicilan
        $totalKasbon = $kasbons->sum('debt');
        $cicilan = $kasbons->sum('instalment');
        $totalPembayaran = $kasbons->flatMap->employee_debt_pays->sum('payment');

        $paid_before_this_period = $totalPembayaran;
        if ($last_kasbon_payment && $last_kasbon_payment->kasbon_pay_value) {
            $paid_before_this_period -= $last_kasbon_payment->kasbon_pay_value;
        }

        // Helper function
        $calculateInstallmentInfo = function ($totalKasbon, $cicilan, $totalPaid) {
            $count = '0/0';
            if ($cicilan > 0) {
                $totalCount = ceil($totalKasbon / $cicilan);
                $current = min(floor($totalPaid / $cicilan) + 1, $totalCount);
                $count = "{$current}/{$totalCount}";
            }
            return $count;
        };

        // === FOR PAYROLL ===
        $toPayForPayroll = min($cicilan, $totalKasbon - $paid_before_this_period, $final_total);
        $result['total_loan_paid_for_payroll'] = $toPayForPayroll;
        $result['total_loan_balance_for_payroll'] = max(0, $totalKasbon - $paid_before_this_period);
        $result['loan_installment_count_for_payroll'] = $calculateInstallmentInfo($totalKasbon, $cicilan, $paid_before_this_period);

        // === TOTAL (TERMASUK CICILAN SEKARANG) ===
        $toPay = min($cicilan, $totalKasbon - $totalPembayaran, $final_total);
        $result['total_loan_paid'] = $toPay;
        $result['total_loan_balance'] = max(0, $totalKasbon - $totalPembayaran - $toPay);
        $result['loan_installment_count'] = $calculateInstallmentInfo($totalKasbon, $cicilan, $totalPembayaran);

        return $result;

    }

    /**
     * Jabatan permanen (yang punya bonus jabatan) untuk banyak karyawan sekaligus.
     * Kondisinya sama dengan query di calculatedJobBonus(), hanya diambil satu kali.
     *
     * @param Collection $employees setiap item punya 'id' (id BioTime = kolom emp_id)
     * @return array<string, Collection> emp_id => Collection<Position>
     */
    public function prefetchJobBonusPositions(Collection $employees): array
    {
        $emp_ids = $employees->pluck('id')->filter(fn ($id) => $id !== null)->unique()->values()->all();
        if (empty($emp_ids)) {
            return [];
        }

        $positions = Position::where('permanently', '!=', 0)
            ->whereHas('employee_has_position.employee', function ($e) use ($emp_ids) {
                $e->whereIn('emp_id', $emp_ids);
            })
            ->with(['employee_has_position' => function ($query) use ($emp_ids) {
                $query->whereHas('employee', function ($e) use ($emp_ids) {
                    $e->whereIn('emp_id', $emp_ids);
                })->with('employee:id,emp_id');
            }])
            ->get();

        $by_employee = [];
        foreach ($positions as $position) {
            foreach ($position->employee_has_position as $employee_position) {
                $emp_id = $employee_position->employee->emp_id ?? null;
                if ($emp_id === null) {
                    continue;
                }
                // Dikunci per id jabatan supaya satu jabatan tidak terhitung dobel.
                $by_employee[(string) $emp_id][$position->id] = $position;
            }
        }

        return array_map(fn ($items) => collect(array_values($items)), $by_employee);
    }

    public function calculatedJobBonus(
        array $employee, 
        Carbon $start_date_work_day,
        Carbon $end_date_work_day,
        Carbon $start_date_overtime,
        Carbon $end_date_overtime,
        ?Collection $prefetched_positions = null
    ) {
        $result = collect(['total_job_bonus' => 0]);

        $start_date = min($start_date_work_day, $start_date_overtime)->subDay();
        $end_date = max($end_date_work_day, $end_date_overtime)->addDay();

        $position = $prefetched_positions ?? Position::where('permanently', '!=', 0)->whereHas('employee_has_position.employee', function ($e) use ($employee) {
            $e->where('emp_id', $employee['id']);
        })->get();

        if($position->isNotEmpty()) {
            $payment_period_diff = $this->calculatePaymentPeriodDiff($employee['payment_period'], $start_date, $end_date);
            $total_extra_pay = $position->sum('extra_pay');

            $result['total_job_bonus'] += $total_extra_pay * $payment_period_diff;
        }

        return $result;
    }
    
    /**
     * Laporan telat masuk untuk satu tanggal (working-report).
     * Grouping tanggal sebelumnya dijalankan dulu supaya punch milik hari itu
     * (termasuk yang fisiknya jatuh di tanggal dipilih) habis terpakai.
     * Absen masuk tanggal dipilih adalah sisa punch yang jatuh di window
     * check-in jadwal, tanpa menunggu grupnya lolos level.
     * Telat dihitung dari jam jadwal. Toleransi hanya menentukan keterangan.
     * Tidak mengubah shiftCheck() supaya perhitungan gaji tidak ikut berubah.
     *
     * Status per baris: telat | belum_masuk | ok
     */
    public function getLateCheckInReport(Carbon $date, string|array|null $department_codes = null): Collection
    {
        // Pengambilan punch per bagian berurutan bisa lebih lama dari batas default PHP.
        @set_time_limit(300);

        $date = $date->copy()->startOfDay();
        $date_string = $date->format('Y-m-d');

        $list_department = $this->getDepartment();
        $list_position = $this->getPosition();

        // Kosong = semua bagian.
        $departments_bios = $this->resolveDepartmentsFromCodes($department_codes);

        // 1. Karyawan dari bagian yang dipilih, atau semua bagian kalau kosong.
        $list_employee_all = $this->getEmployee($departments_bios, $list_department, $list_position);

        // 2. Punch D-1 sampai D diambil satu bagian per satu, lalu digabung.
        $attendances = $this->fetchPunchesForDepartments(
            $date->copy()->subDay()->startOfDay(),
            $date->copy()->endOfDay(),
            $list_employee_all,
            $list_department,
        );
        $attendance_grouping = $this->groupingAttendance($attendances);

        // 3. Hanya karyawan yang punya punch di tanggal D yang diproses.
        $list_employee = $list_employee_all
            ->filter(fn ($employee) => collect($attendance_grouping->get($employee['emp_code'], collect()))->has($date_string))
            ->values();

        if ($list_employee->isEmpty()) {
            return collect();
        }

        // 4. Jadwal dibaca dari database lokal, lalu dicek per karyawan.
        return $this->buildLateCheckInRows($date, $departments_bios, $list_department, $list_employee, $attendance_grouping);
    }

    /**
     * Ambil punch D-1 sampai D satu bagian per satu. Setiap bagian diambil lewat
     * fetchPunchesPaged(), lalu hasilnya disimpan dan digabung. Jeda kecil antar bagian
     * supaya server tidak dibebani sekaligus. Bagian yang gagal dicatat di $lastFailedDepartments.
     */
    private function fetchPunchesForDepartments(Carbon $start, Carbon $end, Collection $list_employee, Collection $list_department): Collection
    {
        $department_ids = $list_employee
            ->map(fn ($employee) => $employee['department']['id'] ?? null)
            ->filter()
            ->unique()
            ->values();

        $this->lastFailedDepartments = [];
        $punches = collect();

        foreach ($department_ids as $index => $department_id) {
            if ($index > 0) {
                usleep(200000);
            }

            $punches = $punches->merge($this->fetchPunchesPaged($start, $end, $department_id));

            if (!$this->lastPunchFetchComplete) {
                $name = $list_department->firstWhere('id', $department_id)['dept_name'] ?? (string) $department_id;
                $this->lastFailedDepartments[] = $name;
            }
        }

        // Punch lokal (tabel Transaction) hanya ditambahkan sekali, supaya tidak dobel per bagian.
        $local = Transaction::whereBetween('punch_time', [$start, $end])
            ->orderBy('punch_time', 'ASC')
            ->get();
        foreach ($local as $item) {
            $punches->push($item->toArray());
        }

        return $punches->sortBy('punch_time')->values();
    }

    /**
     * Ambil punch satu bagian dari API halaman per halaman. Tiap halaman kecil supaya
     * server tidak memuat seluruh data dalam satu request. Bentuk datanya sama dengan
     * getMergeAttendance() untuk jalur bagian.
     */
    private function fetchPunchesPaged(Carbon $start, Carbon $end, int|string $department_id): Collection
    {
        $page_size = 200;
        $max_pages = 500;
        $department_ids = (string) $department_id;

        $items = collect();
        $seen_ids = [];
        $total = null;
        $this->lastPunchFetchComplete = true;

        for ($page = 1; $page <= $max_pages; $page++) {
            // API mengembalikan data kosong saat gagal (timeout/server sibuk), jadi dicoba ulang.
            $page_items = collect();
            $res = [];
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                if ($attempt > 1) {
                    usleep(300000);
                }

                $res = $this->service->get_transaction_reports([
                    'page' => $page,
                    'page_size' => $page_size,
                    'start_date' => $start->format('Y-m-d'),
                    'end_date' => $end->format('Y-m-d'),
                    'departments' => $department_ids,
                ]);

                $page_items = collect($res['data'] ?? []);
                if ($page_items->isNotEmpty()) {
                    break;
                }

                // Halaman pertama kosong dengan count 0 berarti memang tidak ada data.
                if ($page === 1 && (int) ($res['count'] ?? 0) === 0 && $attempt >= 2) {
                    break;
                }
                // Sudah terkumpul semua menurut count, tidak perlu mencoba lagi.
                if ($total !== null && $items->count() >= $total) {
                    break;
                }
            }

            if ($total === null) {
                $total = (int) ($res['count'] ?? 0);
            }

            if ($page_items->isEmpty()) {
                if ($total > 0 && $items->count() < $total) {
                    $this->lastPunchFetchComplete = false;
                    Log::warning("working-report: halaman punch {$page} gagal, terkumpul {$items->count()} dari {$total}");
                }
                break;
            }

            // Kalau API mengabaikan paginasi, halaman berikutnya tidak membawa data baru.
            $new_items = $page_items->filter(function ($item) use (&$seen_ids) {
                $id = $item['id'] ?? null;
                if ($id === null) {
                    return true;
                }
                if (isset($seen_ids[$id])) {
                    return false;
                }
                $seen_ids[$id] = true;

                return true;
            });
            if ($new_items->isEmpty()) {
                if ($items->count() < $total) {
                    $this->lastPunchFetchComplete = false;
                    Log::warning("working-report: API mengabaikan paginasi di halaman {$page}, terkumpul {$items->count()} dari {$total}");
                }
                break;
            }

            $items = $items->merge($new_items);
            if ($items->count() >= $total) {
                break;
            }
        }

        // Log::info("working-report: bagian {$department_id} punch terkumpul {$items->count()} dari " . ($total ?? 0) . " (D-1 s/d D)");

        return $items->map(function ($item) {
            return [
                "id" => $item['id'],
                "emp_code" => $item['emp_code'],
                "first_name" => $item['first_name'],
                "last_name" => $item['last_name'],
                "dept_code" => $item['dept_code'],
                "dept_name" => $item['dept_name'],
                "position_code" => $item['position_code'],
                "position_name" => $item['position_name'],
                "punch_time" => $item['att_date'] . " " . $item['punch_time'] . ":00",
                "punch_state" => $item['punch_state'],
                "verify_type" => $item['verify_type'],
                "work_code" => $item['work_code'],
                "area_alias" => null,
                "terminal_alias" => null,
                "source" => $item['source'],
            ];
        })->values();
    }

    private function buildLateCheckInRows(
        Carbon $date,
        Collection $departments_bios,
        Collection $list_department,
        Collection $list_employee,
        Collection $attendance_grouping,
    ): Collection {
        $date_string = $date->format('Y-m-d');
        $now = Carbon::now();

        $employee_dept_group = $list_employee->groupBy([fn ($item) => $item['department']['id']]);

        // Rentang D-1 .. D+1. D-1 dipakai untuk menarik punch shift malam, D+1 hanya penanda.
        $range_dates = $this->getRangeDate($date->copy(), $date->copy(), $date->copy(), $date->copy());

        $shifts = $this->getShift($departments_bios);
        $operationals = $this->getOperationals($date->copy(), $date->copy(), $date->copy(), $date->copy(), $departments_bios);

        $range_date = $range_dates->firstWhere('date', $date_string);
        $is_holiday = (bool) ($range_date['holiday']['status'] ?? false);

        $rows = collect();

        foreach ($employee_dept_group as $key_dept_id => $employees) {
            $department = $list_department->where('id', $key_dept_id)->first();
            if (empty($department)) {
                continue;
            }

            $department_shift = $shifts->where('dept_id', $key_dept_id)->first();
            if (empty($department_shift) || empty($department_shift->shiftdays)) {
                continue;
            }

            // attendanceTimetableGrouping() memakai keyBy('date'), jadi kalau ada lebih dari satu baris, yang terakhir menang.
            $department_operational = $operationals->where('dept_id', $key_dept_id)->where('date', $date_string)->last();
            $schedule = $this->getLateCheckInSchedule($department_operational, $department_shift, $date, $is_holiday);
            if ($schedule->isEmpty()) {
                continue;
            }

            foreach ($employees as $employee) {
                $attendance_employees = $attendance_grouping->get($employee['emp_code'], collect());

                // Punch mentah tanggal D diambil sebelum grouping, karena grouping mengubah pool.
                $raw_today = collect($attendance_employees->get($date_string, collect()))->values();

                $base = [
                    'department' => $department,
                    'employee' => collect($employee),
                    // Daftar punch tanggal D untuk dialog punch (sama dengan "Daftar punch" di kartu absen).
                    'punches' => $raw_today
                        ->map(fn ($item) => !empty($item['punch_time']) ? Carbon::parse($item['punch_time'])->format('H:i') : null)
                        ->filter()
                        ->sort()
                        ->values()
                        ->all(),
                ];

                $timetable_groups = $this->attendanceTimetableGrouping($department_shift, $attendance_employees, $range_dates, $employee['emp_code'], $employee);

                // Hari D sudah punya grup valid (level 1/2/3): pakai timetable dan punch grup itu,
                // sama persis dengan kartu absen. Tidak ada pencocokan window sendiri.
                $today_groups = collect($timetable_groups->get($date_string, collect()));
                if ($today_groups->isNotEmpty()) {
                    $group_timetable_id = $today_groups->keys()->first();
                    $group_punches = collect($today_groups->first());
                    $group_timetable = $this->resolveGroupTimetable($group_timetable_id, $department_operational, $department_shift, $date, $is_holiday);
                    $group_first_punch = $group_punches
                        ->filter(fn ($item) => !empty($item['punch_time']))
                        ->map(fn ($item) => Carbon::parse($item['punch_time']))
                        ->sort()
                        ->first();

                    if ($group_timetable !== null && $group_first_punch !== null) {
                        $rows->push($this->makeLateCheckInRow($base, $group_timetable, $date_string, $group_first_punch, $now));
                        continue;
                    }
                }

                // Hari D belum punya grup valid (hari belum lengkap): cocokkan punch sisa ke window check-in.
                // Punch hari D yang sudah dipakai grup D-1 yang valid (pulang shift lintas hari) dikeluarkan.
                $prev_date_string = $date->copy()->subDay()->format('Y-m-d');
                $used_by_prev = collect($timetable_groups->get($prev_date_string, collect()))
                    ->flatten(1)
                    ->filter(fn ($item) => !empty($item['punch_time']) && Carbon::parse($item['punch_time'])->format('Y-m-d') === $date_string)
                    ->map(fn ($item) => Carbon::parse($item['punch_time'])->timestamp)
                    ->all();

                $candidates = $raw_today
                    ->reject(fn ($item) => in_array(Carbon::parse($item['punch_time'])->timestamp, $used_by_prev, true))
                    ->unique(fn ($item) => Carbon::parse($item['punch_time'])->format('Y-m-d H:i:s'))
                    ->sortBy(fn ($item) => Carbon::parse($item['punch_time'])->timestamp)
                    ->values();

                $matched = $this->matchCheckInPunch($schedule, $date, $candidates);
                if ($matched !== null) {
                    $rows->push($this->makeLateCheckInRow($base, $matched['timetable'], $date_string, $matched['punch'], $now));
                    continue;
                }

                // Tidak ada punch di window check-in: bisa jadi masuk setelah window berakhir (telat berat).
                $matched = $this->matchLateBeyondWindow($schedule, $date, $candidates);
                if ($matched !== null) {
                    $rows->push($this->makeLateCheckInRow($base, $matched['timetable'], $date_string, $matched['punch'], $now));
                    continue;
                }

                $row = $this->makeLateCheckInRow($base, $schedule->first(), $date_string, null, $now);
                if ($row !== null) {
                    $rows->push($row);
                }
            }
        }

        return $rows;
    }

    /**
     * Punch masuk adalah punch paling awal yang jatuh di window check-in salah satu jadwal.
     * Window memakai check_in_min dan check_in_plus, sama seperti grouping.
     */
    private function matchCheckInPunch(Collection $schedule, Carbon $date, Collection $punches): ?array
    {
        $matched = null;

        foreach ($punches as $item) {
            if (empty($item['punch_time'])) {
                continue;
            }

            $punch = Carbon::parse($item['punch_time']);

            foreach ($schedule as $timetable) {
                $limits = $this->getTimetableWindowLimits($date, $timetable);
                if (!$punch->between($limits['check_in_limit_min'], $limits['check_in_limit_plus'])) {
                    continue;
                }

                if ($matched === null || $punch->lt($matched['punch'])) {
                    $matched = [
                        'timetable' => $timetable,
                        'punch' => $punch,
                    ];
                }

                break;
            }

            if ($matched !== null) {
                break;
            }
        }

        return $matched;
    }

    /**
     * Masuk setelah window check-in berakhir. Punch paling awal yang jatuh setelah
     * check_in_plus dan sebelum batas awal pulang dianggap absen masuk yang telat berat.
     * Punch di sekitar jam pulang tidak dihitung, supaya lupa absen masuk tidak terbaca telat seharian.
     */
    private function matchLateBeyondWindow(Collection $schedule, Carbon $date, Collection $punches): ?array
    {
        // Punch sebelum window paling awal adalah sisa shift sebelumnya, bukan absen masuk.
        $earliest_start = $schedule
            ->map(fn (Timetable $timetable) => $this->getTimetableWindowLimits($date, $timetable)['check_in_limit_min'])
            ->min();
        if ($earliest_start === null) {
            return null;
        }

        // Hanya punch paling awal yang tersisa yang boleh dianggap absen masuk.
        // Punch yang lebih sore bukan absen masuk, jadi tidak dicari satu per satu.
        $first = $punches
            ->filter(fn ($item) => !empty($item['punch_time']) && Carbon::parse($item['punch_time'])->gte($earliest_start))
            ->first();
        if ($first === null) {
            return null;
        }

        $punch = Carbon::parse($first['punch_time']);

        foreach ($schedule as $timetable) {
            $limits = $this->getTimetableWindowLimits($date, $timetable);
            $upper = $limits['check_out_limit_min']->gt($limits['check_in_limit_plus'])
                ? $limits['check_out_limit_min']
                : $limits['check_out'];

            if ($punch->gt($limits['check_in_limit_plus']) && $punch->lt($upper)) {
                return ['timetable' => $timetable, 'punch' => $punch];
            }
        }

        return null;
    }

    /**
     * Cari objek Timetable untuk id timetable hasil grouping, urutannya sama dengan getAttendance():
     * operational aktif dulu, lalu shiftday hari itu.
     */
    private function resolveGroupTimetable(
        int|string $timetable_id,
        ?Operational $operational,
        Shift $department_shift,
        Carbon $date,
        bool $is_holiday,
    ): ?Timetable {
        if (!empty($operational)) {
            $operational_timetable = $operational->operational_has_timetables
                ->where('timetable_id', $timetable_id)
                ->where('status', 'active')
                ->first();
            if (!empty($operational_timetable?->timetable)) {
                return $operational_timetable->timetable;
            }
        }

        $shiftday = $department_shift->shiftdays->firstWhere('code_day', $is_holiday ? 0 : $date->dayOfWeek);
        $shiftday_timetable = $shiftday?->shiftday_has_timetables->where('timetable.id', $timetable_id)->first();
        if (!empty($shiftday_timetable?->timetable)) {
            return $shiftday_timetable->timetable;
        }

        return Timetable::find($timetable_id);
    }

    /**
     * Jadwal masuk untuk satu tanggal. Operational dipakai dulu, lalu shiftday.
     * Hasil diurutkan dari jam check-in paling awal.
     */
    private function getLateCheckInSchedule(
        ?Operational $operational,
        Shift $department_shift,
        Carbon $date,
        bool $is_holiday,
    ): Collection {
        if (!empty($operational)) {
            $timetables = $operational->operational_has_timetables
                ->where('status', 'active')
                ->map(fn ($item) => $item->timetable)
                ->filter();
        } else {
            // Sama seperti attendanceTimetableGrouping(): hari libur memakai jadwal code_day 0.
            $shiftday = $department_shift->shiftdays->firstWhere('code_day', $is_holiday ? 0 : $date->dayOfWeek);
            $timetables = $shiftday
                ? $shiftday->shiftday_has_timetables->map(fn ($item) => $item->timetable)->filter()
                : collect();
        }

        return $timetables
            ->sortBy(fn (Timetable $timetable) => (string) $timetable->check_in)
            ->values();
    }

    /**
     * Susun satu baris laporan. Mengembalikan null jika belum waktunya masuk (belum ada punch dan jadwal belum lewat).
     */
    private function makeLateCheckInRow(
        array $base,
        Timetable $timetable,
        string $date_string,
        ?Carbon $first_punch,
        Carbon $now,
    ): ?array {
        $check_in = Carbon::parse($date_string . ' ' . $timetable->check_in);
        $tolerance_until = $check_in->copy()->addMinutes((int) ($timetable->warning_check_in_plus ?? 0));

        $common = array_merge($base, [
            'date' => $date_string,
            'timetable_id' => $timetable->id,
            'timetable_name' => $timetable->name,
            'check_in' => $check_in->format('H:i'),
            'tolerance_minutes' => (int) ($timetable->warning_check_in_plus ?? 0),
            'tolerance_until' => $tolerance_until->format('H:i'),
            'first_punch' => $first_punch?->format('H:i'),
        ]);

        if ($first_punch === null) {
            if ($now->lte($tolerance_until)) {
                return null;
            }

            $late = intdiv($now->timestamp - $check_in->timestamp, 60);

            return array_merge($common, [
                'status' => 'belum_masuk',
                'late_minutes' => $late,
                'within_tolerance' => false,
                'info' => "Belum absen masuk. Jadwal {$check_in->format('H:i')}, sudah lewat {$late} menit",
            ]);
        }

        if ($first_punch->gt($check_in)) {
            $late = intdiv($first_punch->timestamp - $check_in->timestamp, 60);

            if ($late > 0) {
                $within = $first_punch->lte($tolerance_until);

                return array_merge($common, [
                    'status' => 'telat',
                    'late_minutes' => $late,
                    'within_tolerance' => $within,
                    'info' => "Terlambat {$late} menit (" . ($within ? 'masih dalam toleransi' : 'melewati toleransi') . ')',
                ]);
            }
        }

        $early = intdiv(max(0, $check_in->timestamp - $first_punch->timestamp), 60);

        return array_merge($common, [
            'status' => 'ok',
            'late_minutes' => 0,
            'within_tolerance' => true,
            'info' => $early > 0
                ? "Masuk {$first_punch->format('H:i')}, lebih awal {$early} menit"
                : "Masuk tepat waktu {$first_punch->format('H:i')}",
        ]);
    }

    public function getAttendanceDisplayValue(Collection $attendance_data) {
        $result = collect(['text_value' => null]);

        if ($attendance_data['total_jl'] != 0 || $attendance_data['total_hk'] != 0) {
            if ($attendance_data['salary_included'] && $attendance_data['overtime_included']) {
                if($attendance_data['total_hk'] > 0) {
                    if ($attendance_data['total_hk'] == 0.5) {
                        if ($attendance_data['total_jl'] > 0) {
                            $result['text_value'] =  '1/2 (' . $attendance_data['total_jl'] . ')';
                        } else {
                            $result['text_value'] = '1/2';
                        }
                    } else if ($attendance_data['total_hk'] > 0.5) {
                        if ($attendance_data['is_holiday'] && $attendance_data['total_hk'] == 1) {
                            $result['text_value'] = '';
                        } else {
                            $result['text_value'] = (string)($attendance_data['total_jl']);
                        }

                    }

                    if ($attendance_data['operational_status_list']->contains('lb_status', true)) {
                        $result['text_value'] .= ' LB';
                    }
                    // if ($attendance_data['operational']['lb_status']) {
                    //     $result['text_value'] += ' LB';
                    // }
                } else {
                    $result['text_value'] = 'X';
                }
            } else if ($attendance_data['salary_included']) {
                if ($attendance_data['total_hk'] == 0.5) {
                    if ($attendance_data['total_jl'] <= 0) {
                        $result['text_value'] = '1/2';
                    } else {
                        $result['text_value'] =  '1/2 (' . $attendance_data['total_jl'] . ')';
                    }

                    if ($attendance_data['operational_status_list']->contains('lb_status', true)) {
                        $result['text_value'] .= ' LB';
                    }
                    // if ($attendance_data['operational']['lb_status']) {
                    //     $result['text_value'] += ' LB';
                    // }
                } else if ($attendance_data['total_hk'] > 0.5) {
                    $result['text_value'] = '';
                } else {
                    $result['text_value'] = 'X';
                }
            } else if ($attendance_data['overtime_included']) {
                $result['text_value'] = (string)($attendance_data['total_jl']);
            }
        } else if ($attendance_data['total_jl'] == 0 && $attendance_data['total_hk'] == 0 && $attendance_data['operational_status_list']->contains('lb_status', true)) {
            $result['text_value'] = 'LB';
        } else if ($attendance_data['total_jl'] == 0 && $attendance_data['total_hk'] == 0) {
            if($attendance_data['is_holiday']) {
                $result['text_value'] = '';
            } else {
                if ($attendance_data['salary_included'] && $attendance_data['overtime_included']) {
                    $result['text_value'] = 'X';
                } else if ($attendance_data['salary_included']) {
                    $result['text_value'] = 'X';
                } else if ($attendance_data['overtime_included']) {
                    $result['text_value'] = '0';
                }
            }
        } 

        return $result;
    }

    public function getAttendance(
        Carbon $start_date_work_day = null,
        Carbon $end_date_work_day = null,
        Carbon $start_date_overtime = null,
        Carbon $end_date_overtime = null,
        string|array|null $department_codes = null
    ) {
        try {
            if (!$start_date_work_day || !$end_date_work_day || !$start_date_overtime || !$end_date_overtime) {
                throw new \InvalidArgumentException("Semua parameter tanggal harus diisi.");
            }
    
            $business_id = Session::get('business_id');
            $business = Business::where('id', $business_id)->select('id', 'pending_day')->first();

            $list_department = $this->getDepartment();
            $list_position = $this->getPosition();

            $departments_bios = $this->resolveDepartmentsFromCodes($department_codes, $list_department);

            // Data karyawan dan punch (jalur bagian) hanya bergantung pada daftar bagian,
            // jadi diambil bersamaan.
            $prefetched = null;
            if ($departments_bios->isNotEmpty()) {
                [, , $start_date_new, $end_date_new] = $this->getAttendanceFetchWindow(
                    $start_date_work_day->copy(),
                    $end_date_work_day->copy(),
                    $start_date_overtime->copy(),
                    $end_date_overtime->copy()
                );
                $prefetched = $this->prefetchEmployeesAndTransactions($departments_bios, $start_date_new, $end_date_new);
            }

            $list_employee = $this->getEmployee($departments_bios, $list_department, $list_position, $prefetched['employees'] ?? null);
            $employee_dept_group = $list_employee->groupBy([fn ($item) => $item['department']['id']]);
            $list_emp_code = $employee_dept_group
                ->flatMap(fn($employees) => collect($employees)->pluck('emp_code'))
                ->all();

            $range_dates = $this->getRangeDate($start_date_work_day->copy(), $end_date_work_day->copy(), $start_date_overtime->copy(), $end_date_overtime->copy());
            $attendances = $this->getMergeAttendance($start_date_work_day->copy(), $end_date_work_day->copy(), $start_date_overtime->copy(), $end_date_overtime->copy(), $list_emp_code, $departments_bios, $prefetched['transactions'] ?? null);
            $attendance_grouping = $this->groupingAttendance($attendances);

            $shifts = $this->getShift($departments_bios);
            $operationals = $this->getOperationals($start_date_work_day->copy(), $end_date_work_day->copy(), $start_date_overtime->copy(), $end_date_overtime->copy(), $departments_bios);

            $range_dates_filter = $range_dates->filter(fn ($item) => !$item['is_addition_date'])->values();

            $start_date = min($start_date_work_day, $start_date_overtime);
            $end_date = max($end_date_work_day, $end_date_overtime);
            $result = collect([
                'range_dates' => $range_dates_filter,
                'start_date' => $start_date,
                'end_date' => $end_date,
                'start_date_work_day' => $start_date_work_day,
                'end_date_work_day' => $end_date_work_day,
                'start_date_overtime' => $start_date_overtime,
                'end_date_overtime' => $end_date_overtime,
                'departments' => collect()
            ]);

            if ($employee_dept_group->isEmpty()) return $result;

            // Bonus jabatan semua karyawan diambil sekali, bukan satu query per karyawan.
            $job_bonus_positions = $this->prefetchJobBonusPositions($list_employee);

            foreach ($employee_dept_group as $key_dept_id => $employees) {
                $department = $list_department->where('id', $key_dept_id)->first();
                if (empty($department)) {
                    continue;
                }
                $department_shift = $shifts->where('dept_id', $key_dept_id)->first();
                $department_operational = $operationals->where('dept_id', $key_dept_id);

                // Operational untuk grouping dan data kasbon sama untuk semua karyawan di bagian ini.
                $grouping_operationals = !empty($department_shift)
                    ? $this->getOperationalsForGrouping($department_shift, $range_dates)
                    : null;
                $loan_prefetch = $this->prefetchLoanData($start_date_work_day, $end_date_work_day, $department, collect($employees));

                $attendance_reports = collect([
                    'department' => $department,
                    'employees' => collect(),
                    'total_hk' => 0,
                    'total_jl' => 0,
                    'total_salary' => 0,
                    'total_overtime' => 0,
                    'total_loan_paid' => 0,
                    'total_loan_balance' => 0,
                    'total_loan_paid_for_payroll' => 0,
                    'total_loan_balance_for_payroll' => 0,
                    'total_tbhn_plus_u_libur' => 0,
                    'total_job_bonus' => 0,
                    'total_food' => 0,
                    'final_total' => 0,
                    'final_total_for_payroll' => 0,
                ]);

                foreach ($employees as $employee) {
                    $attendance_report_employee_data = collect([
                        'employee' => collect($employee),
                        'attendances' => collect(),
                        'punches_by_date' => collect(),
                        'total_hk' => 0,
                        'total_jl' => 0,
                        'total_salary' => 0,
                        'total_overtime' => 0,
                        'employee_debt_id' => null,
                        'total_loan_paid_for_payroll' => 0,
                        'total_loan_balance_for_payroll' => 0,
                        'loan_installment_count_for_payroll' => null,
                        'total_loan_paid' => 0,
                        'total_loan_balance' => 0,
                        'loan_installment_count' => null,
                        'total_tbhn_plus_u_libur' => 0,
                        'total_food' => 0,
                        'total_job_bonus' => 0,
                        'final_total' => 0,
                        'final_total_for_payroll' => 0,
                    ]);

                    $attendance_employees = $attendance_grouping->get($employee['emp_code'], collect());

                    $range_date_count_for_punches = count($range_dates);
                    $punches_by_date = collect();
                    foreach ($range_dates as $iDate => $range_date) {
                        if ($range_date_count_for_punches - 1 == $iDate || !empty($range_date['is_addition_date'])) {
                            continue;
                        }

                        $date_string = Carbon::parse($range_date['date'])->format('Y-m-d');
                        $day_punches = collect($attendance_employees->get($date_string, collect()))
                            ->map(function ($item) {
                                if (empty($item['punch_time'])) {
                                    return null;
                                }

                                return Carbon::parse($item['punch_time'])->format('H:i');
                            })
                            ->filter()
                            ->sort()
                            ->values()
                            ->all();

                        $punches_by_date->put($date_string, $day_punches);
                    }
                    $attendance_report_employee_data['punches_by_date'] = $punches_by_date;

                    // if (in_array($employee['emp_code'] ?? null, ['192341'], true)) {
                    //     Log::info("[ATTENDANCE_GROUPING][{$employee['emp_code']}] BEFORE", [
                    //         'emp_code' => $employee['emp_code'],
                    //         'dept_id' => $department_shift->dept_id ?? null,
                    //         'has_shift' => !empty($department_shift),
                    //         'raw_punches_by_date' => $attendance_employees->map(function ($dayPunches, $date) {
                    //             return [
                    //                 'date' => $date,
                    //                 'punches' => collect($dayPunches)->map(fn ($item) => $item['punch_time'] ?? null)->values()->all(),
                    //             ];
                    //         })->values()->all(),
                    //     ]);
                    // }

                    $attendance_employee_timetables = $this->attendanceTimetableGrouping($department_shift, $attendance_employees, $range_dates, $employee['emp_code'], $employee, $grouping_operationals);

                    // if (in_array($employee['emp_code'] ?? null, ['192341'], true)) {
                    //     Log::info("[ATTENDANCE_GROUPING][{$employee['emp_code']}] attendance_employee_timetables", [
                    //         'emp_code' => $employee['emp_code'],
                    //         'is_empty' => $attendance_employee_timetables->isEmpty(),
                    //         'dates' => $attendance_employee_timetables->keys()->values()->all(),
                    //         'data' => $attendance_employee_timetables->map(function ($timetableGroups, $date) {
                    //             return collect($timetableGroups)->map(function ($punches, $timetableId) {
                    //                 return [
                    //                     'timetable_id' => $timetableId,
                    //                     'punch_count' => collect($punches)->count(),
                    //                     'punches' => collect($punches)->map(fn ($item) => $item['punch_time'] ?? null)->values()->all(),
                    //                 ];
                    //             })->all();
                    //         })->all(),
                    //     ]);
                    // }

                    $calculated_job_bonus = $this->calculatedJobBonus($employee, $start_date_work_day->copy(), $end_date_work_day->copy(), $start_date_overtime->copy(), $end_date_overtime->copy(), $job_bonus_positions[(string) $employee['id']] ?? collect());
                    $attendance_report_employee_data['total_job_bonus'] += $calculated_job_bonus['total_job_bonus'];

                    $range_date_count = count($range_dates);
                    foreach ($range_dates as $iDate => $range_date) {
                        if ($range_date_count - 1 != $iDate && !$range_date['is_addition_date']) {
                            $date = Carbon::parse($range_date['date']);
                            $date_string = $date->format('Y-m-d');

                            $attendance_dailly_data = collect([
                                'date' => $date_string,
                                'key' => $range_date['key'],
                                'total_hk' => 0,
                                'total_hk_holiday' => 0,
                                'total_day_salary' => 0,
                                'total_jl' => 0,
                                'total_overtime' => 0,
                                'total_tbhn_plus_u_libur' => 0,
                                'total_food' => 0,
                                'total_shifted_overtime' => 0,
                                'text_value' => null,
                                'shifts' => collect(),
                                'working_status_list' => collect([]),
                                'break_time_status_list' => collect([]),
                                'operational_status_list' => collect([]),
                                'is_holiday' => $range_date['holiday']['status'],
                                'salary_included' => $range_date['salary_included'],
                                'overtime_included' => $range_date['overtime_included'],
                            ]);

                            $operational = $department_operational->where('date', $date_string)->first();
                            $timetable_attendances = $attendance_employee_timetables->get($date_string, collect());

                            if(empty($department_shift) || empty($department_shift->shiftdays)) continue;
                            $dayOfWeek = $range_date['holiday']['status']? 0: $date->dayOfWeek; 
                            $shiftday = $department_shift->shiftdays->where('code_day', $dayOfWeek)->first();

                            if($timetable_attendances->isNotEmpty()) {
                                foreach ($timetable_attendances as $key => $attendances) {
                                    $timetable = null;
                                    if(!empty($operational)) {
                                        $timetable_operational = $operational->operational_has_timetables
                                            ->where('timetable_id', $key)
                                            ->where('status', 'active')
                                            ->first();
                                        if(!empty($timetable_operational)) $timetable = $timetable_operational->timetable;
                                    }

                                    if(empty($timetable)) {
                                        $shiftday_has_timetable = $shiftday->shiftday_has_timetables->where('timetable.id', $key)->first();
                                        if (empty($shiftday_has_timetable)) continue;
                                        $timetable = $shiftday_has_timetable->timetable;
                                    }
    
                                    $shift_data = $this->shiftCheck($employee, $range_date, $attendances, $timetable);
                                    if(!empty($shift_data['timetable'])) {
                                        if ($range_date['overtime_included']) {
                                            $overtime_calculated = $this->calculatedOvertime($shift_data);
                                            $shift_data['total_shifted_overtime'] += $overtime_calculated['total_shifted_overtime'];
                                            $shift_data['total_jl'] += $overtime_calculated['total_jl'];
                                            $shift_data['total_overtime'] += $overtime_calculated['total_overtime'];
                                        }

                                        $food_calculated = $this->calculatedFood($shift_data);
                                        $shift_data['total_food'] += $food_calculated['total_food'];

                                        if ($range_date['salary_included']) {
                                            $salary_calculated = $this->calculatedSalary($shift_data);
                                            $shift_data['total_hk'] += $salary_calculated['total_hk'];
                                            $shift_data['total_hk_bonus'] += $salary_calculated['total_hk_bonus'];
                                        }

                                        $shift_data['total_hk'] += $shift_data['total_shifted_overtime'];

                                        if( isset($employee['daily_salary'])  && !empty($employee['daily_salary']) ) {
                                            $shift_data['total_hk_pay'] += $shift_data['total_hk'] * $employee['daily_salary'];
                                        }

                                        // if($employee['emp_code'] == '250101') {
                                        //     if (!empty($operational)) {
                                        //         $operational_data = $this->operationalCheck($employee, $range_date, $shift_data, $operational);
                                        //         $shift_data['operational']['tso_status'] = $operational_data['tso_status'];
                                        //         $shift_data['operational']['lb_status'] = $operational_data['lb_status'];
                                        //         $shift_data['operational']['overtime_adjustment'] = $operational_data['overtime_adjustment'];
                                        //         $shift_data['operational']['status'] = $operational_data['status'];
                                        //         $shift_data['operational']['info'] = $operational_data['info'];
                                        //     }

                                        //     if ($operational_data['lb_status']) {
                                        //         $attendance_dailly_data['total_tbhn_plus_u_libur'] += $department['sitting_money'] ?? 0;
                                        //     }
                                        //     // $ld_data  = $this->checkLb($employee, $range_date, $attendance_dailly_data);
                                        //     // $attendance_dailly_data['operational']['lb_status'] = $ld_data['status'];
                                        // }
                                    }

                                    if (!empty($operational)) {
                                        $operational_data = $this->operationalCheck($employee, $range_date, $shift_data, $operational);
                                        $shift_data['operational']['tso_status'] = $operational_data['tso_status'];
                                        $shift_data['operational']['lb_status'] = $operational_data['lb_status'];
                                        $shift_data['operational']['overtime_adjustment'] = $operational_data['overtime_adjustment'];
                                        $shift_data['operational']['status'] = $operational_data['status'];
                                        $shift_data['operational']['info'] = $operational_data['info'];

                                        if ($operational_data['lb_status'] && empty($shift_data['timetable']) && !$range_date['holiday']['status']) {
                                            $attendance_dailly_data['total_tbhn_plus_u_libur'] += $department['sitting_money'] ?? 0;
                                        }
                                    } else {
                                        $shift_data['operational']['status'] = true;
                                    }

                                    if(!empty($shift_data['working'])) {
                                        $attendance_dailly_data['working_status_list']->push($shift_data['working']);
                                    } 
                                    if(!empty($shift_data['break_time'])) {
                                        $attendance_dailly_data['break_time_status_list']->push($shift_data['break_time']);
                                    } 
                                    if(!empty($shift_data['operational'])) {
                                        $attendance_dailly_data['operational_status_list']->push($shift_data['operational']);
                                    } 

                                    $attendance_dailly_data['shifts']->push($shift_data);
                                }
                            } else {
                                if (!$range_date['holiday']['status']) {
                                    $attendance_dailly_data['working_status_list']->push([
                                        "info" => 'Tidak ada absensi',
                                        "status" => false,
                                    ]);

                                    // $attendance_dailly_data['break_time_status_list']->push([
                                    //     "info" => 'Tidak ada absensi',
                                    //     "status" => false,
                                    // ]);
                                }
                            }

                            // //   if($employee['emp_code'] == '191201') {
                            //     if (!empty($operational)) {
                            //         $operational_data = $this->operationalCheck($employee, $range_date, $attendance_dailly_data, $operational);
                            //         // $shift_data['operational']['tso_status'] = $operational_data['tso_status'];
                            //         // $shift_data['operational']['lb_status'] = $operational_data['lb_status'];
                            //         // $shift_data['operational']['overtime_adjustment'] = $operational_data['overtime_adjustment'];
                            //         // $shift_data['operational']['status'] = $operational_data['status'];
                            //         // $shift_data['operational']['info'] = $operational_data['info'];
                            //         // $attendance_dailly_data['operational_status_list']->push($shift_data['operational']);
                            //         // Log::info($operational_data);

                            //         if ($operational_data['lb_status']) {
                            //             $attendance_dailly_data['total_tbhn_plus_u_libur'] += $department['sitting_money'] ?? 0;
                            //         }
    
                            //         $attendance_dailly_data['operational_status_list']->push($operational_data);
                            //     }

                            //     // $ld_data  = $this->checkLb($employee, $range_date, $attendance_dailly_data);
                            //     // $attendance_dailly_data['operational']['lb_status'] = $ld_data['status'];

                            //     // if ($attendance_dailly_data['operational']['lb_status']) {
                            //     //     $attendance_dailly_data['total_tbhn_plus_u_libur'] += $department['sitting_money'] ?? 0;
                            //     // }
                            // // }
                                
                            if ($range_date['holiday']['status'] && isset($department['still_paid']) && $department['still_paid']) {
                                $attendance_dailly_data['total_hk_holiday'] += 1;
                                $attendance_dailly_data['total_hk'] += 1;
                            }

                            // Log::info($attendance_dailly_data);

                            foreach ($attendance_dailly_data['shifts'] as $shift) {
                                $attendance_dailly_data['total_hk'] += $shift['total_hk'];
                                $attendance_dailly_data['total_tbhn_plus_u_libur'] += $shift['total_hk_bonus'];
                                $attendance_dailly_data['total_jl'] += $shift['total_jl'];
                                $attendance_dailly_data['total_overtime'] += $shift['total_overtime'];
                                $attendance_dailly_data['total_food'] += $shift['total_food'];
                                $attendance_dailly_data['total_shifted_overtime'] += $shift['total_shifted_overtime'];
                            }

                            $display_value = $this->getAttendanceDisplayValue($attendance_dailly_data);
                            $attendance_dailly_data['text_value'] = $display_value['text_value'];

                            if(isset($employee['daily_salary']) && !empty($employee['daily_salary'])) {
                                $attendance_dailly_data['total_day_salary'] += $attendance_dailly_data['total_hk'] * $employee['daily_salary'];
                            }

                            $attendance_report_employee_data['attendances']->push($attendance_dailly_data);
                        }
                    }

                    foreach ($attendance_report_employee_data['attendances'] as $attendance) {
                        $attendance_report_employee_data['total_hk'] += $attendance['total_hk'];
                        $attendance_report_employee_data['total_tbhn_plus_u_libur'] += $attendance['total_tbhn_plus_u_libur'];
                        $attendance_report_employee_data['total_jl'] += $attendance['total_jl'];
                        $attendance_report_employee_data['total_overtime'] += $attendance['total_overtime'];
                        $attendance_report_employee_data['total_food'] += $attendance['total_food'];
                    }

                    if(isset($employee['daily_salary']) && !empty($employee['daily_salary'])) {
                        $attendance_report_employee_data['total_salary'] += $attendance_report_employee_data['total_hk'] * $employee['daily_salary'];
                    }

                    $attendance_report_employee_data['final_total'] += $attendance_report_employee_data['total_salary'] 
                        + $attendance_report_employee_data['total_overtime'] 
                        + $attendance_report_employee_data['total_tbhn_plus_u_libur'] 
                        + $attendance_report_employee_data['total_job_bonus'];
                    $attendance_report_employee_data['final_total_for_payroll'] = $attendance_report_employee_data['final_total'] ;

                    // kasbon
                    $calculated_loan = $this->calculatedLoan($start_date_work_day, $end_date_work_day, $department, $employee, $attendance_report_employee_data['final_total'], $loan_prefetch);
                    $attendance_report_employee_data['employee_debt_id'] = $calculated_loan['employee_debt_id'];

                    $attendance_report_employee_data['total_loan_paid'] += $calculated_loan['total_loan_paid'];
                    $attendance_report_employee_data['total_loan_balance'] += $calculated_loan['total_loan_balance'];
                    $attendance_report_employee_data['loan_installment_count'] = $calculated_loan['loan_installment_count'];

                    $attendance_report_employee_data['total_loan_paid_for_payroll'] += $calculated_loan['total_loan_paid_for_payroll'];
                    $attendance_report_employee_data['total_loan_balance_for_payroll'] += $calculated_loan['total_loan_balance_for_payroll'];
                    $attendance_report_employee_data['loan_installment_count_for_payroll'] = $calculated_loan['loan_installment_count_for_payroll'];

                    $attendance_report_employee_data['final_total'] -= $attendance_report_employee_data['total_loan_paid'];
                    $attendance_report_employee_data['final_total_for_payroll'] -= $attendance_report_employee_data['total_loan_paid'];

                    $attendance_reports['employees']->push($attendance_report_employee_data);
                }

                foreach ($attendance_reports['employees'] as $employee) {
                    $attendance_reports['total_hk'] += $employee['total_hk'];
                    $attendance_reports['total_jl'] += $employee['total_jl'];
                    $attendance_reports['total_salary'] += $employee['total_salary'];
                    $attendance_reports['total_overtime'] += $employee['total_overtime'];
                    $attendance_reports['total_loan_paid_for_payroll'] += $employee['total_loan_paid_for_payroll'];
                    $attendance_reports['total_loan_balance_for_payroll'] += $employee['total_loan_balance_for_payroll'];
                    $attendance_reports['total_loan_paid'] += $employee['total_loan_paid'];
                    $attendance_reports['total_loan_balance'] += $employee['total_loan_balance'];
                    $attendance_reports['total_tbhn_plus_u_libur'] += $employee['total_tbhn_plus_u_libur'];
                    $attendance_reports['total_job_bonus'] += $employee['total_job_bonus'];
                    $attendance_reports['total_food'] += $employee['total_food'];
                    $attendance_reports['final_total'] += $employee['final_total'];
                    $attendance_reports['final_total_for_payroll'] += $employee['final_total_for_payroll'];
                }

                $result['departments']->push($attendance_reports);
            }


            return $result;
        } catch (\InvalidArgumentException $e) {
            Log::warning("Invalid argument: " . $e->getMessage());
            throw $e;
        } catch (\Exception $e) {
            Log::emergency("File:" . $e->getFile() . " Line:" . $e->getLine() . " Message:" . $e->getMessage());
        }
    }
    

}
