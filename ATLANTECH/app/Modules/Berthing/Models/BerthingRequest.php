<?php

namespace App\Modules\Berthing\Models;

use App\Modules\Access\Models\User;
use App\Modules\Berthing\Enums\BerthingRequestSource;
use App\Modules\Berthing\Enums\BerthingRequestStatus;
use App\Modules\Berthing\Enums\DataSource;
use App\Modules\MasterData\Models\ExternalSystem;
use App\Modules\MasterData\Models\Terminal;
use App\Modules\MasterData\Models\Vessel;
use Closure;
use Database\Factories\Berthing\BerthingRequestFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * status = current state; history in berthing_request_status_history (same transaction). Return for revision only from SUBMITTED; ENTRY_WINDOW_CONFIRMED may be reopened to CUSTOMS_APPROVED while no plan is confirmed. Cancel only before Preliminary Approval.
 * `updated_at` is the version token for the 409 check.
 *
 * `status` is not fillable, and changing it on a stored request throws unless `BerthingRequestTransitions` does it through
 * `changingStatus()` (P3-G2 Q2, DEC-02). A new request is inserted with its first status (`SUBMITTED`, set with
 * `forceFill`); factories insert any status for tests.
 */
#[Table(name: 'berthing_requests')]
#[DateFormat('Y-m-d H:i:s.u')]
#[Fillable(['vessel_id', 'requested_terminal_id', 'source', 'external_system_id', 'external_reference', 'submitted_by', 'requested_eta', 'arrival_draft', 'departure_draft', 'previous_port', 'next_port', 'draft_source', 'eta_source', 'ports_source', 'block_coefficient', 'gross_tonnage', 'deadweight_tonnes', 'loading_container_count', 'carrier_voyage_number'])]
#[UseFactory(BerthingRequestFactory::class)]
class BerthingRequest extends Model
{
    /** @use HasFactory<BerthingRequestFactory> */
    use HasFactory;

    private static bool $statusChangeAllowed = false;

    /**
     * Runs `$write` with status changes allowed. Only `BerthingRequestTransitions` calls it (architecture test).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    public static function changingStatus(Closure $write): mixed
    {
        self::$statusChangeAllowed = true;

        try {
            return $write();
        } finally {
            self::$statusChangeAllowed = false;
        }
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            if ($request->isDirty('status') && ! self::$statusChangeAllowed) {
                throw new LogicException('The status of a berthing request changes only through BerthingRequestTransitions.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => BerthingRequestSource::class,
            'requested_eta' => 'datetime',
            'arrival_draft' => 'decimal:2',
            'departure_draft' => 'decimal:2',
            'draft_source' => DataSource::class,
            'eta_source' => DataSource::class,
            'ports_source' => DataSource::class,
            'block_coefficient' => 'decimal:3',
            'loading_container_count' => 'integer',
            'status' => BerthingRequestStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ExternalSystem, $this>
     */
    public function externalSystem(): BelongsTo
    {
        return $this->belongsTo(ExternalSystem::class, 'external_system_id');
    }

    /**
     * @return BelongsTo<Terminal, $this>
     */
    public function requestedTerminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class, 'requested_terminal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<Vessel, $this>
     */
    public function vessel(): BelongsTo
    {
        return $this->belongsTo(Vessel::class, 'vessel_id');
    }

    /**
     * @return HasMany<BerthingRequestCargo, $this>
     */
    public function berthingRequestCargos(): HasMany
    {
        return $this->hasMany(BerthingRequestCargo::class, 'berthing_request_id');
    }

    /**
     * @return HasMany<BerthingRequestStatusHistory, $this>
     */
    public function berthingRequestStatusHistories(): HasMany
    {
        return $this->hasMany(BerthingRequestStatusHistory::class, 'berthing_request_id');
    }
}
