<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SiswaPpdb extends Model
{
    use HasFactory;

    protected $table = 'siswa_ppdb';

    protected $fillable = [
        'no_pendaftaran',
        'nik',
        'nisn',
        'nama_siswa',
        'jenis_kelamin',
        'jenjang',
        'tahun_ajaran',
        'asal_sekolah',
        'status_diterima',
        'dicatat_admin',
    ];

    protected static function booted(): void
    {
        static::saving(function (SiswaPpdb $siswa): void {
            if (blank($siswa->nisn) || (! $siswa->isDirty('nisn') && filled($siswa->nisn_hash))) {
                return;
            }

            $encodedKey = config('services.registration.hmac_key');
            $key = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;

            if ($key === false || $key === '') {
                throw new \RuntimeException('Kunci HMAC registrasi belum dikonfigurasi.');
            }

            $siswa->nisn_hash = hash_hmac('sha256', trim((string) $siswa->nisn), $key);
        });
    }

    // Relasi One-to-One ke tabel daftar_ulang
    public function daftarUlang(): HasOne
    {
        return $this->hasOne(DaftarUlang::class, 'id_siswa_ppdb');
    }
}
