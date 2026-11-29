<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BranchMigration;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Auth\Access\HandlesAuthorization;

class BranchMigrationPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->hasRole(['superadmin', 'super_admin', 'super-admin'])
            || $authUser->can('ViewAny:BranchMigration')
            || $authUser->can('view_any_branch::migration');
    }

    public function view(AuthUser $authUser, BranchMigration $branchMigration): bool
    {
        return $authUser->hasRole(['superadmin', 'super_admin', 'super-admin'])
            || $authUser->can('View:BranchMigration')
            || $authUser->can('view_branch::migration');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->hasRole(['superadmin', 'super_admin', 'super-admin'])
            || $authUser->can('Create:BranchMigration')
            || $authUser->can('create_branch::migration');
    }

    public function update(AuthUser $authUser, BranchMigration $branchMigration): bool
    {
        return $authUser->hasRole(['superadmin', 'super_admin', 'super-admin'])
            || $authUser->can('Update:BranchMigration')
            || $authUser->can('update_branch::migration');
    }

    public function delete(AuthUser $authUser, BranchMigration $branchMigration): bool
    {
        return $authUser->hasRole(['superadmin', 'super_admin', 'super-admin'])
            || $authUser->can('Delete:BranchMigration')
            || $authUser->can('delete_branch::migration');
    }
}

