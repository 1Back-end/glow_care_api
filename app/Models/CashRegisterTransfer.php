<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CashRegisterTransfer extends Model
{
    use SoftDeletes,HasUuids,HasFactory;

    protected $table = 'cash_register_transfers';

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'code',
        'establishment_uuid',
        'cash_register_uuid',
        'cash_register_session_uuid',
        'amount',
        'status',
        'user_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {

            if (empty($model->code)) {
                DB::transaction(function () use ($model) {
                    $prefix = 'TRF';
                    $yearMonth = now()->format('Ym');

                    $latestInvoice = static::where('establishment_uuid', $model->establishment_uuid)
                        ->where('code', 'like', $prefix . $yearMonth . '%')
                        ->orderBy('code', 'desc')
                        ->lockForUpdate()
                        ->first();

                    if ($latestInvoice) {
                        $lastSequence = intval(substr($latestInvoice->code, -4));
                        $nextSequence = $lastSequence + 1;
                    } else {
                        $nextSequence = 1;
                    }

                    $model->code = $prefix . $yearMonth . str_pad($nextSequence, 4, '0', STR_PAD_LEFT);
                });
            }
        });
    }

    public function establishment()
    {
        return $this->belongsTo(Establishment::class, 'establishment_uuid', 'uuid');
    }

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_uuid', 'uuid');
    }

    public function cashRegisterSession()
    {
        return $this->belongsTo(CashRegisterSession::class, 'cash_register_session_uuid', 'uuid');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
