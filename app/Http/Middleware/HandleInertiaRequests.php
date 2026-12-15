<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Inventory\ApprovalController;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\QualityHoldService;
use App\Inventory\ReplenishmentService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\ProductionOrder;
use App\Models\PurchasingSetting;
use App\Models\RecostJob;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;
use stdClass;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => fn () => $this->auth($user),
            'features' => fn () => $this->features($user),
            'inventory' => fn () => $this->inventory($user),
            'purchasing' => fn () => $this->purchasing($user),
            'navBadges' => fn () => $this->badges($user),
            'recostMenu' => fn () => $user !== null && RecostJob::menuVisible(),
        ];
    }

    /** @return array{user: array{id: int, name: string, email: string}|null, permissions: list<string>} */
    private function auth(?User $user): array
    {
        return [
            'user' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'permissions' => $user === null ? [] : $user->permissionKeys(),
        ];
    }

    /**
     * Feature flags of the current company; an empty object for guests.
     *
     * @return array<string, bool>|stdClass
     */
    private function features(?User $user): array|stdClass
    {
        return $user === null ? new stdClass : InventorySetting::current()->featureMap();
    }

    /** @return array{profile: string, profile_label: string}|null */
    private function inventory(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $profile = InventorySetting::current()->business_profile;

        return ['profile' => $profile->value, 'profile_label' => $profile->label()];
    }

    /**
     * Purchasing feature switches and profile of the current company; null for guests.
     *
     * @return array{features: array<string, bool>, profile: string, profile_label: string}|null
     */
    private function purchasing(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $settings = PurchasingSetting::current();

        return [
            'features' => $settings->featureMap(),
            'profile' => $settings->business_profile->value,
            'profile_label' => $settings->business_profile->label(),
        ];
    }

    /**
     * Sidebar badge counts, only for signed-in users and only for what they can see.
     *
     * production = open production orders on the floor (released, in progress, or completed awaiting close).
     *
     * @return array{approvals: int, qc: int, replen: int, production: int}
     */
    private function badges(?User $user): array
    {
        $badges = ['approvals' => 0, 'qc' => 0, 'replen' => 0, 'production' => 0];

        if ($user === null || ! $user->hasPermission('inventory.items.view')) {
            return $badges;
        }

        $approver = $user->hasPermission('inventory.counts.approve')
            || array_filter(ApprovalController::TYPES, fn (DocumentType $type): bool => $user->hasPermission($type->approvalPermission())) !== [];

        if ($approver) {
            $badges['approvals'] = ApprovalController::waitingDocuments($user)->count() + ApprovalController::waitingCounts($user)->count();
        }

        if (InventorySetting::current()->enabled(Feature::QualityHold)) {
            $badges['qc'] = app(QualityHoldService::class)->heldLots()->count();
        }

        $badges['replen'] = app(ReplenishmentService::class)->countBelowMin();

        if (InventorySetting::current()->enabled(Feature::Manufacturing) && $user->hasPermission('manufacturing.view')) {
            $badges['production'] = ProductionOrder::query()
                ->where('company_id', Company::current()->id)
                ->whereIn('status', [ProductionOrderStatus::Released, ProductionOrderStatus::InProgress, ProductionOrderStatus::Completed])
                ->count();
        }

        return $badges;
    }
}
