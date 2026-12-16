<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AbsensiGuru extends Model
{
    protected $fillable = ['guru_id', 'tanggal', 'waktu', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'waktu' => 'datetime',
        ];
    }

    public function guru(): BelongsTo
    {
        return $this->belongsTo(Guru::class);
    }
}
