<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReportDefinition extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'report_definitions';

    protected $fillable = [
        'name',
        'category',
        'page_setup',
        'layout_json',
        'parameters_json',
        'queries_json',
        'created_by',
    ];

    protected $casts = [
        'page_setup' => 'array',
        'layout_json' => 'array',
        'parameters_json' => 'array',
        'queries_json' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeByCategory($query, string $category)
    {
        return $query->where('category', $category);
    }
}
