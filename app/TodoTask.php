<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class TodoTask extends Model
{
    public const STATUSES = [
        'planned' => 'Direncanakan',
        'in_progress' => 'Sedang dikerjakan',
        'done' => 'Selesai',
    ];

    public const PRIORITIES = [
        'low' => ['label' => 'Rendah', 'text' => '#166534', 'background' => '#dcfce7'],
        'medium' => ['label' => 'Sedang', 'text' => '#854d0e', 'background' => '#fef3c7'],
        'high' => ['label' => 'Tinggi', 'text' => '#9a3412', 'background' => '#ffedd5'],
        'urgent' => ['label' => 'Mendesak', 'text' => '#991b1b', 'background' => '#fee2e2'],
    ];

    protected $fillable = [
        'period', 'indicator', 'todo_rhk_id', 'priority', 'title', 'unit', 'target_quantity', 'target_quality',
        'target_credit', 'actual_quantity', 'actual_quality', 'actual_credit', 'status', 'notes',
    ];

    protected $casts = ['period' => 'date'];

    public function rhk()
    {
        return $this->belongsTo(TodoRhk::class, 'todo_rhk_id');
    }

    public function getPriorityStyleAttribute(): array
    {
        return self::PRIORITIES[$this->priority] ?? self::PRIORITIES['medium'];
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status];
    }

    public function getAchievementAttribute(): ?float
    {
        return $this->actual_quality === null ? null : ($this->target_quality + $this->actual_quality) / 2;
    }
}
