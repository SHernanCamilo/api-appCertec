<?php

namespace App\Policies;

use App\Models\ReportDefinition;
use App\Models\User;

class ReportDefinitionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ReportDefinition $report): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, ReportDefinition $report): bool
    {
        return true;
    }

    public function delete(User $user, ReportDefinition $report): bool
    {
        return true;
    }

    public function generate(User $user): bool
    {
        return true;
    }
}
