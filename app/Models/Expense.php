<?php

namespace App\Models;

use App\Enums\ExpenseStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'expenses';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'expense_categories_uuid',
        'regulation_methods_uuid',
        'establishment_uuid',
        'user_id',
        'created_by',
        'updated_by',
        'label',
        'description',
        'amount',
        'expense_date',
        'status',
        'validated_at',
        'validated_by',
        'cancelled_at',
        'cancelled_by',
        'reason_of_cancelled',
    ];

    protected $casts = [
        'amount'       => 'decimal:2',
        'expense_date' => 'date',
        'status'       => ExpenseStatusEnum::class,
    ];

    protected $appends = ['status_label'];

    public function getStatusLabelAttribute(): string
    {
        return ExpenseStatusEnum::safeLabel($this->status);
    }

    protected static function boot()
    {
        parent::boot();

        $generateExpenseCode = function ($model) {
            if (!empty($model->code)) {
                return;
            }

            $prefix = 'DEPS';
            $yearMonth = now()->format('Ym');
            $pattern = $prefix . $yearMonth;

            $query = static::withTrashed()
                ->where('code', 'like', $pattern . '%');

            if ($model->exists && !empty($model->uuid)) {
                $query->where('uuid', '!=', $model->uuid);
            }

            $latestExpense = $query->orderBy('code', 'desc')->first();

            $nextSequence = $latestExpense
                ? ((int) substr($latestExpense->code, -4)) + 1
                : 1;

            $model->code = $pattern . str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
        };

        static::creating($generateExpenseCode);
        static::updating($generateExpenseCode);
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_categories_uuid', 'uuid');
    }

    public function regulationMethod(): BelongsTo
    {
        return $this->belongsTo(RegulationMethod::class, 'regulation_methods_uuid', 'uuid');
    }

    public function establishment(): BelongsTo
    {
        return $this->belongsTo(Establishment::class, 'establishment_uuid', 'uuid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }

    /*
    |--------------------------------------------------------------------------
    | Scopes locaux utiles
    |--------------------------------------------------------------------------
    */

    public function scopeForEstablishment(Builder $query, ?string $establishmentUuid): Builder
    {
        if (empty($establishmentUuid)) {
            return $query;
        }

        return $query->where('establishment_uuid', $establishmentUuid);
    }

    public function scopeVisibleToUser(Builder $query, ?User $user): Builder
    {
        if (!$user) {
            return $query;
        }
        if ((bool) $user->is_sub_user) {
            return $query->where(function (Builder $subQuery) use ($user) {
                $subQuery->where('created_by', $user->id)
                    ->orWhere('user_id', $user->id);
            });
        }
        return $query;
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by', 'id');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by', 'id');
    }
}

