<?php

use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Support\AttendanceImports;
use App\Support\Timekeeping;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Output\ConsoleOutput;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (($argv[1] ?? null) === 'setup') {
    $schema = DB::connection()->getDatabaseName();
    if (! app()->environment('testing') || preg_match('/_race_[0-9a-f]{6}$/D', $schema) !== 1) {
        throw new RuntimeException('Timekeeping race setup requires a disposable test schema.');
    }

    exit(Artisan::call('migrate', ['--force' => true], new ConsoleOutput));
}

[, $action, $actor, $first, $second, $revision] = $argv;

DB::listen(function (QueryExecuted $query) use ($action): void {
    $table = $action === 'import' ? 'attendance_imports' : 'companies';
    if (str_contains($query->sql, $table) && str_contains(strtolower($query->sql), 'for update')) {
        echo "waiting\n";
        flush();
    }
});

try {
    if ($action === 'import') {
        app(AttendanceImports::class)->confirm(Company::current(), (int) $actor, (int) $first, false);
    } else {
        app(Timekeeping::class)->lock(PayrollGroup::query()->findOrFail($first), PayrollPeriod::query()->findOrFail($second), $revision, (int) $actor);
    }

    echo json_encode(['result' => 'success'], JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['errors' => $exception->errors()], JSON_THROW_ON_ERROR);
}
