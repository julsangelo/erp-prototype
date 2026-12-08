<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the Purchasing permission keys and roles (buyer, department head, operations head,
 * finance approver) to databases created before they joined the catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSynchronizer)->sync();
    }

    public function down(): void
    {
        // Additive only: roles may already be assigned to users, so nothing is removed.
    }
};
