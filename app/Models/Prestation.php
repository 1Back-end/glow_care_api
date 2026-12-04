<?php

namespace App\Models;

use App\Enums\PrestationCategory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Prestation extends Model
{
    use HasFactory, SoftDeletes, HasUuids;

    protected $table = 'prestations';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'establishment_uuid',
        'name',
        'category',
        'price',
        'duration',
        'description',
        'file',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'duration' => 'integer',
        'is_active' => 'boolean',
        'category'  => PrestationCategory::class,
    ];
    protected $appends = ['public_file','public_category_label','public_duration_label'];

    public function getPublicFileAttribute(): ?string
    {
        if (!$this->file) {
            return null;
        }

        if (Str::startsWith($this->file, ['http://', 'https://'])) {
            return $this->file;
        }

        $cleanPath = ltrim(preg_replace('#^/?storage/#', '', $this->file), '/');
        $defaultDisk = config('filesystems.default', 'public');
        $disk = $defaultDisk;

        if (method_exists($this, 'medias')) {
            $media = $this->relationLoaded('medias')
                ? $this->medias->firstWhere('path', $this->file) ?? $this->medias->firstWhere('path', $cleanPath)
                : $this->medias()->whereIn('path', array_unique([$this->file, $cleanPath]))->latest('uuid')->first();

            $disk = $media?->disk ?: $defaultDisk;
        } elseif (method_exists($this, 'media')) {
            $media = $this->relationLoaded('media') ? $this->media : $this->media()->first();
            $disk = $media?->disk ?: $defaultDisk;
        }

        try {
            return Storage::disk($disk)->url($cleanPath);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function getPublicCategoryLabelAttribute(): string
    {
        return PrestationCategory::safeLabel($this->category);
    }
    public function getPublicDurationLabelAttribute(): string
    {
        $minutes = $this->duration ?? 0;

        if ($minutes < 60) {
            return "{$minutes} min";
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        if ($remainingMinutes === 0) {
            return "{$hours}h";
        }

        return "{$hours}h " . ($remainingMinutes < 10 ? "0" : "") . "{$remainingMinutes} min";
    }
    public function medias(): MorphMany
    {
        return $this->morphMany(Medias::class, 'mediable');
    }

    // Relations
    public function establishment()
    {
        return $this->belongsTo(Establishment::class, 'establishment_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
    public function scopeVisibleTo($query, ?User $user)
    {
        return $query->when(
            $user?->is_sub_user,
            fn ($q) => $q->where('created_by', $user->id)
        );
    }
}
