<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'title', 'description', 'modality', 'status', 'is_demo', 'rules_approved', 'resolution', 'opens_at', 'closes_at', 'disclosure_starts_at', 'disclosure_ends_at', 'schedule', 'rubric', 'public_documents', 'results_published_at', 'evaluation_template'])]
class RecruitmentCall extends Model
{
    use HasFactory;

    protected $appends = ['accepting_applications', 'evaluation_mode'];

    protected $hidden = ['evaluation_template'];

    public function getEvaluationModeAttribute(): ?string
    {
        return $this->evaluation_template ? 'nombramiento_referencia' : null;
    }

    protected function casts(): array
    {
        return ['opens_at' => 'datetime', 'closes_at' => 'datetime', 'disclosure_starts_at' => 'datetime', 'disclosure_ends_at' => 'datetime', 'schedule' => 'array', 'rubric' => 'array', 'public_documents' => 'array', 'is_demo' => 'boolean', 'rules_approved' => 'boolean', 'results_published_at' => 'datetime', 'evaluation_template' => 'array'];
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('status', '!=', 'BORRADOR')
            ->where(fn (Builder $dates) => $dates->whereNull('disclosure_starts_at')->orWhere('disclosure_starts_at', '<=', now()));
    }

    public function scopeInDisclosure(Builder $query): Builder
    {
        $now = now()->startOfSecond();

        return $query->whereIn('status', ['PUBLICADA', 'EN_EVALUACION'])
            ->where(fn (Builder $dates) => $dates->where('disclosure_ends_at', '>=', $now)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('disclosure_ends_at')->where('status', 'PUBLICADA')->where('closes_at', '>=', $now)));
    }

    public function isPubliclyVisible(): bool
    {
        return $this->status !== 'BORRADOR' && ($this->disclosure_starts_at === null || $this->disclosure_starts_at->lte(now()));
    }

    public function getAcceptingApplicationsAttribute(): bool
    {
        return $this->status === 'PUBLICADA' && $this->isPubliclyVisible() && now()->startOfSecond()->betweenIncluded($this->opens_at, $this->closes_at);
    }

    public function vacancies(): HasMany
    {
        return $this->hasMany(Vacancy::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }
}
