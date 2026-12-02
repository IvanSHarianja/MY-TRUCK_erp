<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AssetType;
use App\Models\User;
use App\Policies\Concerns\UsesRoleMatrix;

class AssetTypePolicy
{
    use UsesRoleMatrix;

    public function viewAny(User $user): bool { return $this->checkTenantAccess($user); }
    public function view(User $user, AssetType $type): bool { return $this->checkTenantAccess($user); }
    public function create(User $user): bool { return $this->check($user, Permission::MasterDataManage); }
    public function update(User $user, AssetType $type): bool { return $this->check($user, Permission::MasterDataManage); }
    public function delete(User $user, AssetType $type): bool { return $this->check($user, Permission::MasterDataManage); }
    public function deleteAny(User $user): bool { return $this->check($user, Permission::MasterDataManage); }
}
