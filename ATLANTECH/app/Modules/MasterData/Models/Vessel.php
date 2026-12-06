<?php

namespace App\Modules\MasterData\Models;

use Database\Factories\MasterData\VesselFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Block coefficient (Cb), GT and DWT are per call: they live on berthing_request.
 * `call_sign` is required and written only by the Backend (DEC-64). `flag_state` is also written by the BAPLIE worker, so
 * it is not fillable (CT-15): the Backend sets it only while NULL, explicitly with `forceFill()`.
 * `updated_at` is the version token for the 409 check.
 */
#[Table(name: 'vessels')]
#[DateFormat('Y-m-d H:i:s.u')]
#[Fillable(['imo_number', 'name', 'vessel_type_id', 'loa', 'beam', 'max_draft', 'net_tonnage', 'moulded_depth', 'call_sign'])]
#[UseFactory(VesselFactory::class)]
class Vessel extends Model
{
    /** @use HasFactory<VesselFactory> */
    use HasFactory;

    /**
     * The table has no `created_at` column.
     *
     * @var string|null
     */
    public const CREATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'loa' => 'decimal:2',
            'beam' => 'decimal:2',
            'max_draft' => 'decimal:2',
            'moulded_depth' => 'decimal:2',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<VesselType, $this>
     */
    public function vesselType(): BelongsTo
    {
        return $this->belongsTo(VesselType::class, 'vessel_type_id');
    }
}
