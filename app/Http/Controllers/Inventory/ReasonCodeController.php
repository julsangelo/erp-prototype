<?php

namespace App\Http\Controllers\Inventory;

use App\Accounting\AccountMapper;
use App\Accounting\ChartAccountRule;
use App\Accounting\ChartBootstrapper;
use App\Accounting\Enums\MappingScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\Enums\ReasonAffects;
use App\Inventory\Enums\RecordStatus;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\ReasonCode;
use App\Models\StockDocument;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Reason codes. System codes (CNT, OPN) are read-only; codes used on documents can only be
 * deactivated; nothing is ever deleted.
 */
class ReasonCodeController extends Controller
{
    use SetupPages;

    public function index(): Response
    {
        Gate::authorize('inventory.settings.manage');
        $companyId = Company::current()->id;
        $used = StockDocument::query()->where('company_id', $companyId)->whereNotNull('reason_code_id')->distinct()->pluck('reason_code_id')
            ->map(fn ($id): int => (int) $id)->all();

        return Inertia::render('inventory/setup/reason-codes', [
            'reasonCodes' => ReasonCode::query()->where('company_id', $companyId)->orderBy('code')->get()
                ->map(fn (ReasonCode $reason): array => [
                    'id' => $reason->id,
                    'code' => $reason->code,
                    'name' => $reason->name,
                    'affects' => $reason->affects->value,
                    'affects_label' => $reason->affects->label(),
                    'gl_account' => $this->accountCode($reason),
                    'requires_approval' => $reason->requires_approval,
                    'required_attachments' => $reason->required_attachments ?? [],
                    'is_system' => $reason->is_system,
                    'status' => $reason->status->value,
                    'in_use' => in_array($reason->id, $used, true),
                ])->values()->all(),
            // Picker over the chart: adjustment and loss accept the same types (cost of sales or expense).
            'glAccounts' => ChartAccountRule::options('adjustment'),
            'affectsOptions' => array_map(fn (ReasonAffects $affects): array => ['value' => $affects->value, 'label' => $affects->label()], ReasonAffects::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $this->normaliseCode($request);
        $data = $request->validate($this->rules($companyId, null));

        $reason = DB::transaction(function () use ($request, $data, $companyId): ReasonCode {
            $reason = new ReasonCode(['company_id' => $companyId, 'is_system' => false, ...$this->attributes($data)]);
            $reason->created_by = $this->actorId($request);
            $reason->save();
            $this->saveAccountMapping($reason, $data['gl_account'] ?? null, $request);

            ActivityLogger::record('reason_code.created', $reason, "Created reason code {$reason->code}.", ['after' => $this->snapshot($reason)]);

            return $reason;
        }, attempts: 3);

        Inertia::flash('message', "Reason code {$reason->code} created.");

        return to_route('inventory.reason-codes.index');
    }

    public function update(Request $request, ReasonCode $reasonCode): RedirectResponse
    {
        if ($reasonCode->is_system) {
            $this->fail('reason_code', "{$reasonCode->code} is a system reason code and cannot be edited.");
        }

        $this->normaliseCode($request);
        $data = $request->validate([
            ...$this->rules(Company::current()->id, $reasonCode),
            'status' => ['required', Rule::enum(RecordStatus::class)],
        ]);

        DB::transaction(function () use ($request, $data, $reasonCode): void {
            $reason = ReasonCode::query()->whereKey($reasonCode->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($reason);
            $reason->fill([...$this->attributes($data), 'status' => RecordStatus::from($this->text($data['status']))]);
            $reason->updated_by = $this->actorId($request);
            $reason->save();
            if ($before['affects'] !== $reason->affects->value) {
                app(AccountMapper::class)->set($reason->company_id, ChartBootstrapper::reasonRole($before['affects']), MappingScope::ReasonCode, $reason->id, null, $this->actorId($request));
            }
            $this->saveAccountMapping($reason, $data['gl_account'] ?? null, $request);
            $after = $this->snapshot($reason);
            $changed = array_keys(array_diff_assoc(
                array_map(fn ($value): string => (string) json_encode($value), $before),
                array_map(fn ($value): string => (string) json_encode($value), $after),
            ));
            if (array_diff($changed, ['status']) !== [] && StockDocument::query()->where('reason_code_id', $reason->id)->exists()) {
                $this->fail('reason_code', "{$before['code']} is used on stock documents: it can only be deactivated.");
            }

            if ($changed !== []) {
                ActivityLogger::record('reason_code.updated', $reason, "Updated reason code {$reason->code}.", ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Reason code saved.');

        return to_route('inventory.reason-codes.index');
    }

    /** @return array<string, list<mixed>> */
    private function rules(int $companyId, ?ReasonCode $reason): array
    {
        $affects = (string) request()->input('affects');
        // The saved code is only exempt while the reason keeps its role (scrap → loss, others → adjustment).
        $unchanged = $reason !== null && $reason->affects->value === $affects ? $this->accountCode($reason) : null;

        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('reason_codes', 'code')->where('company_id', $companyId)->ignore($reason?->id)],
            'name' => ['required', 'string', 'max:255'],
            'affects' => ['required', Rule::enum(ReasonAffects::class)],
            'gl_account' => ['nullable', 'string', 'max:30', new ChartAccountRule(ChartBootstrapper::reasonRole($affects), $unchanged)],
            'requires_approval' => ['boolean'],
            'required_attachments' => ['nullable', 'array', 'max:10'],
            'required_attachments.*' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attachments = [];

        foreach (is_array($data['required_attachments'] ?? null) ? $data['required_attachments'] : [] as $label) {
            $label = $this->nullableText($label);

            if ($label !== null && ! in_array($label, $attachments, true)) {
                $attachments[] = $label;
            }
        }

        return [
            'code' => strtoupper($this->text($data['code'])),
            'name' => $this->text($data['name']),
            'affects' => ReasonAffects::from($this->text($data['affects'])),
            'requires_approval' => (bool) ($data['requires_approval'] ?? false),
            'required_attachments' => $attachments === [] ? null : $attachments,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(ReasonCode $reason): array
    {
        return [
            'code' => $reason->code,
            'name' => $reason->name,
            'affects' => $reason->affects->value,
            'gl_account' => $this->accountCode($reason),
            'requires_approval' => $reason->requires_approval,
            'required_attachments' => $reason->required_attachments,
            'status' => $reason->status->value,
        ];
    }

    private function accountCode(ReasonCode $reason): ?string
    {
        $mapping = AccountRoleMapping::query()->with('account')->where('company_id', $reason->company_id)
            ->where('role', ChartBootstrapper::reasonRole($reason->affects->value))
            ->where('scope_type', MappingScope::ReasonCode)->where('scope_id', $reason->id)->first();

        if ($mapping?->account?->code !== null) {
            return $mapping->account->code;
        }

        return Schema::hasColumn('reason_codes', 'gl_account') ? $reason->gl_account : null;
    }

    private function saveAccountMapping(ReasonCode $reason, mixed $code, Request $request): void
    {
        $account = is_string($code) && $code !== ''
            ? GlAccount::query()->where('company_id', $reason->company_id)->where('code', $code)->first()
            : null;

        $role = ChartBootstrapper::reasonRole($reason->affects->value);
        $mappingExists = AccountRoleMapping::query()->where('company_id', $reason->company_id)->where('role', $role)
            ->where('scope_type', MappingScope::ReasonCode)->where('scope_id', $reason->id)->exists();
        if (! $mappingExists && $account !== null && $code === $this->accountCode($reason)
            && Schema::hasColumn('reason_codes', 'gl_account') && app(AccountMapper::class)->refusal($role, $account) !== null) {
            return;
        }

        app(AccountMapper::class)->set(
            $reason->company_id,
            $role,
            MappingScope::ReasonCode,
            $reason->id,
            $account,
            $this->actorId($request),
        );
    }
}
