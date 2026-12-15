<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\MappingScope;
use App\Purchasing\Enums\PurchasingProfile;

/**
 * One system account role: the account types it accepts, its default code and where it can be overridden.
 */
final readonly class RoleDefinition
{
    /**
     * @param  list<AccountType>  $types
     * @param  array<string, string|null>  $profileCodes  profile value => default code for that profile (null: none)
     * @param  list<MappingScope>  $scopes  override scopes besides the company default
     */
    public function __construct(
        public string $key,
        public string $module,
        public string $label,
        public array $types,
        public string $defaultCode,
        public array $profileCodes = [],
        public array $scopes = [],
        public ?string $categoryColumn = null,
        public ?string $mergedFrom = null,
    ) {}

    /** Default code when a chart is seeded for the profile, or null when the profile has no such account. */
    public function codeFor(PurchasingProfile $profile): ?string
    {
        return array_key_exists($profile->value, $this->profileCodes) ? $this->profileCodes[$profile->value] : $this->defaultCode;
    }

    public function accepts(AccountType $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function overridableBy(MappingScope $scope): bool
    {
        return $scope === MappingScope::Company || in_array($scope, $this->scopes, true);
    }

    /** "Liability", or "Cost of sales or Expense" when the role accepts more than one type. */
    public function typesLabel(): string
    {
        return implode(' or ', array_map(fn (AccountType $type): string => $type->label(), $this->types));
    }

    /** Refusal shown when an account of the wrong type (or a header, archived account) is picked. */
    public function refusal(): string
    {
        return "{$this->key} needs a postable {$this->typesLabel()} account.";
    }

    public function unmappedMessage(): string
    {
        return "No account is mapped to {$this->key}. Map it in Accounting > Account mapping.";
    }
}
