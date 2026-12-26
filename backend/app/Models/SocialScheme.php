<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A social-security scheme and category: which fund, on what base, and the
 * employee and employer rates of each contribution.
 */
class SocialScheme extends Model
{
    use Auditable;

    public const FUNDS = ['cnss', 'cnrps'];

    protected $fillable = ['code', 'fund', 'name', 'category', 'base_mode', 'fixed_base', 'components', 'is_default', 'to_confirm', 'source', 'is_active'];

    protected $attributes = ['category' => '', 'base_mode' => 'salary', 'is_default' => false, 'to_confirm' => false, 'source' => '', 'is_active' => true];

    protected function casts(): array
    {
        return ['components' => 'array', 'fixed_base' => 'decimal:3', 'is_default' => 'boolean', 'to_confirm' => 'boolean', 'is_active' => 'boolean'];
    }

    /** The scheme that applies: the chosen one, the fund's default, or none when not insured. */
    public static function resolve(?string $fund, ?int $id): ?self
    {
        if ($fund === 'none') {
            return null;
        }
        $fund = $fund ?: 'cnss';
        $chosen = $id ? static::find($id) : null;

        return $chosen && $chosen->fund === $fund ? $chosen
            : static::where('fund', $fund)->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** Contributions as [{label, employee_rate, employer_rate, base}], rates in %. */
    public function contributions(): array
    {
        if ($this->components) {
            return $this->components;
        }
        $s = PayrollSetting::current();
        $rows = [['label' => 'CNSS', 'employee_rate' => $s->cnss_employee_rate * 100, 'employer_rate' => $s->cnss_employer_rate * 100, 'base' => 'gross']];
        if ($s->job_loss_employee_rate + $s->job_loss_employer_rate > 0) {
            $rows[] = ['label' => "Fonds perte d'emploi", 'employee_rate' => $s->job_loss_employee_rate * 100, 'employer_rate' => $s->job_loss_employer_rate * 100, 'base' => 'gross'];
        }

        return $rows;
    }

    public function toApi(): array
    {
        $rows = $this->contributions();

        return [
            'id' => $this->id, 'code' => $this->code, 'fund' => $this->fund, 'name' => $this->name, 'category' => $this->category,
            'base_mode' => $this->base_mode, 'fixed_base' => $this->fixed_base === null ? null : (float) $this->fixed_base,
            'components' => array_map(fn ($c) => ['label' => $c['label'], 'base' => $c['base'] ?? 'gross',
                'employee_rate' => round((float) $c['employee_rate'], 4), 'employer_rate' => round((float) $c['employer_rate'], 4)], $rows),
            'uses_settings' => ! $this->components,
            'employee_rate' => round(array_sum(array_column($rows, 'employee_rate')), 4),
            'employer_rate' => round(array_sum(array_column($rows, 'employer_rate')), 4),
            'is_default' => $this->is_default, 'to_confirm' => $this->to_confirm, 'source' => $this->source, 'is_active' => $this->is_active,
        ];
    }
}
