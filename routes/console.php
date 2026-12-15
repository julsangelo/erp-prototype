<?php

use App\Inventory\Recost\RecostService;
use App\Models\Role;
use App\Models\User;
use App\Support\ShiftPattern;
use App\UserStatus;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('users:grant-admin {email}', function (string $email): int {
    $user = User::query()->where('email', $email)
        ->where('status', UserStatus::Active)
        ->where('setup_pending', false)
        ->first();

    if ($user === null) {
        $this->error('No active account with a password matches that email.');

        return 1;
    }

    $user->update(['role_id' => Role::forKey('admin')->id]);
    $this->info('Administrator access granted.');

    return 0;
})->purpose('Grant administrator access to an existing active account');

Schedule::command('hr:process-leave-policies')->daily()->timezone(ShiftPattern::DefaultTimezone)->withoutOverlapping();

Artisan::command('inventory:process-recost-queue', function (RecostService $recost): int {
    $processed = $recost->processQueued();
    $this->info("Built {$processed} recost preview(s).");

    return 0;
})->purpose('Build queued recost previews');

Schedule::command('inventory:process-recost-queue')->dailyAt('02:00')->timezone(ShiftPattern::DefaultTimezone)->withoutOverlapping();
