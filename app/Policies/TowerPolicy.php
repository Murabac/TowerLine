<?php

namespace App\Policies;

use App\Models\Tower;
use App\Models\User;

class TowerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canTask('towers.view');
    }

    public function view(User $user, Tower $tower): bool
    {
        return $user->canTask('towers.view') && $this->inScope($user, $tower);
    }

    public function create(User $user): bool
    {
        return $user->canTask('towers.create');
    }

    public function update(User $user, Tower $tower): bool
    {
        if ($user->completesExistingTower($tower)) {
            return true;
        }

        return $user->canTask('towers.update') && $this->inScope($user, $tower);
    }

    public function delete(User $user, Tower $tower): bool
    {
        return $user->canTask('towers.delete') && $this->inScope($user, $tower);
    }

    private function inScope(User $user, Tower $tower): bool
    {
        if ($user->hasFullRegionAccess()) {
            return true;
        }

        if ($user->requiresRegions()) {
            return $user->coversRegion((int) $tower->region_id);
        }

        if ($user->isOperatorViewer()) {
            return (int) $user->operator_id === (int) $tower->operator_id;
        }

        return false;
    }
}
