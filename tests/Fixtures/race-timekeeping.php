<?php

use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Support\AttendanceImports;
use App\Support\Timekeeping;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\TimekeepingFixtures;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$schema = DB::connection()->getDatabaseName();
if (! app()->environment('testing') || preg_match('/_race_[0-9a-f]{6}$/D', $schema) !== 1) {
    throw new RuntimeException('Timekeeping race fixtures require a disposable test schema.');
}

$review = app(Timekeeping::class);
$action = $argv[1];
if ($action === 'setup') {
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
    $actor = User::factory()->admin()->create();
    $manager = User::factory()->withRole('department_head')->create();
    [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager);
    $review->prepare($group, $period, null, null);
    $day = (int) DB::table('timekeeping_days')->where('payroll_period_id', $period->id)->value('id');
    $review->decide($manager, $day, 1, 'approve_time', null, null);
    $batch = TimekeepingFixtures::batch($employee, $actor, '08:00', '2027-01-11 17:00');
    echo json_encode([
        'actor' => $actor->id, 'group' => $group->id, 'period' => $period->id, 'batch' => $batch,
        'revision' => $review->checklist($group, $period)['revision'],
    ], JSON_THROW_ON_ERROR);

    return;
}
if ($action === 'inspect') {
    $period = PayrollPeriod::query()->findOrFail((int) $argv[2]);
    echo json_encode([
        'locked' => $period->locked_at !== null,
        'imported' => DB::table('attendance_punches')->where('attendance_import_id', (int) $argv[3])->exists(),
    ], JSON_THROW_ON_ERROR);

    return;
}

[, , $actor, $first, $second, $revision] = $argv;
$hold = ($argv[6] ?? null) === 'hold';
DB::listen(function (QueryExecuted $query) use ($action): void {
    $table = $action === 'import' ? 'attendance_imports' : 'companies';
    if (str_contains($query->sql, $table) && str_contains(strtolower($query->sql), 'for update')) {
        echo "waiting\n";
        flush();
    }
});

$perform = function () use ($action, $actor, $first, $second, $revision, $review): void {
    if ($action === 'import') {
        app(AttendanceImports::class)->confirm(Company::current(), (int) $actor, (int) $first, false);
    } else {
        $review->lock(PayrollGroup::query()->findOrFail((int) $first), PayrollPeriod::query()->findOrFail((int) $second), $revision, (int) $actor);
    }
};

try {
    if ($hold) {
        DB::transaction(function () use ($perform): void {
            $perform();
            echo "applied\n";
            flush();
            if (fgets(STDIN) !== "commit\n") {
                throw new RuntimeException('The test did not release the first transaction.');
            }
        });
    } else {
        $perform();
    }

    echo json_encode(['result' => 'success'], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['errors' => $exception->errors()], JSON_THROW_ON_ERROR);
}
