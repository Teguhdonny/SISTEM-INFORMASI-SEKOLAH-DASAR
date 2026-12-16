<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RegistrationPeriod;
use App\Models\SiswaPpdb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RegistrasiController extends Controller
{
    /**
     * Dipanggil aplikasi Android: GET /api/registrasi/cek?nisn=...
     */
    public function cek(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nisn' => ['required', 'digits:10'],
        ]);

        $encodedKey = config('services.registration.hmac_key');
        $key = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;

        if ($key === false || $key === '') {
            return response()->json([
                'success' => false,
                'message' => 'Layanan registrasi belum dikonfigurasi.',
            ], 500);
        }

        $registrationPeriod = RegistrationPeriod::query()->first();
        $hash = hash_hmac('sha256', trim($validated['nisn']), $key);
        $studentQuery = SiswaPpdb::query()
            ->where('dicatat_admin', true)
            ->where('status_diterima', true)
            ->when($registrationPeriod?->tahun_ajaran, function ($query, string $tahunAjaran): void {
                $query->where('tahun_ajaran', $tahunAjaran);
            });

        $siswa = (clone $studentQuery)->where('nisn_hash', $hash)->first();

        if (! $siswa) {
            $siswa = (clone $studentQuery)->where('nisn', trim($validated['nisn']))->first();
        }

        if (! $siswa) {
            return response()->json([
                'success' => false,
                'message' => 'NISN tidak ditemukan di data PPDB',
            ]);
        }

        $daftarUlang = $siswa->daftarUlang()->first();
        $bolehDaftarUlang = $daftarUlang === null || $daftarUlang->status === 'Ditolak';

        return response()->json([
            'success' => true,
            'dibuka' => $registrationPeriod?->acceptsRegistrationsAt(now('Asia/Jakarta')) ?? false,
            'data' => [
                'no_pendaftaran' => $siswa->no_pendaftaran,
                'nama_siswa' => $siswa->nama_siswa,
                'sudah_daftar_ulang' => $daftarUlang !== null,
                'boleh_daftar_ulang' => $bolehDaftarUlang,
                'status' => $daftarUlang?->status ?? ($daftarUlang === null ? 'Belum Daftar Ulang' : 'Menunggu Verifikasi'),
            ],
        ]);
    }
}
