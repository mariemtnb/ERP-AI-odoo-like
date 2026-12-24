<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** One line of the retenue à la source table (rate by type of payment). */
class WithholdingRate extends Model
{
    use Auditable;

    protected $fillable = ['code', 'label', 'rate', 'threshold', 'is_active', 'declaration_line', 'tej_operation_code'];

    protected $attributes = ['threshold' => 0, 'is_active' => true, 'declaration_line' => ''];

    protected function casts(): array
    {
        return ['rate' => 'decimal:2', 'threshold' => Money::CAST, 'is_active' => 'boolean'];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'label' => $this->label,
            'rate' => (string) $this->rate,
            'threshold' => (string) $this->threshold,
            'is_active' => $this->is_active,
            'declaration_line' => $this->declaration_line,
            'tej_operation_code' => $this->tej_operation_code,
        ];
    }
}
