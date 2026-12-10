<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VendorRubric extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['criteria' => 'array', 'approval_stages' => 'array', 'scoring_policy' => 'array'];

    public function scopeApplicable($query, string $area, string $kind)
    {
        return $query->where(['status' => 'published', 'area' => $area, 'kind' => $kind]);
    }
}
