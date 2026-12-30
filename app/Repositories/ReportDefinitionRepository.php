<?php

namespace App\Repositories;

use App\Models\ReportDefinition;
use Illuminate\Database\Eloquent\Collection;

class ReportDefinitionRepository
{
    public function findAll(): Collection
    {
        return ReportDefinition::with('creator:id,name,email')
            ->orderBy('updated_at', 'desc')
            ->get();
    }

    public function findById(int $id): ?ReportDefinition
    {
        return ReportDefinition::with('creator:id,name,email')->find($id);
    }

    public function findByCategory(string $category): Collection
    {
        return ReportDefinition::with('creator:id,name,email')
            ->byCategory($category)
            ->orderBy('updated_at', 'desc')
            ->get();
    }

    public function create(array $data): ReportDefinition
    {
        return ReportDefinition::create($data);
    }

    public function update(int $id, array $data): ReportDefinition
    {
        $report = ReportDefinition::findOrFail($id);
        $report->update($data);

        return $report->fresh(['creator:id,name,email']);
    }

    public function delete(int $id): bool
    {
        $report = ReportDefinition::findOrFail($id);

        return (bool) $report->delete();
    }
}
