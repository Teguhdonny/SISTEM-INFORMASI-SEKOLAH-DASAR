<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RegistrationPeriod;
use App\Models\SiswaPpdb;
use App\Services\FonnteWhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class PendaftaranController extends Controller
{
    public function createDocumentUploadUrl(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nisn_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'jenis' => ['required', 'in:akta,kk'],
        ]);

        $period = RegistrationPeriod::query()->first();
        if (! $period?->acceptsRegistrationsAt(now('Asia/Jakarta'))) {
            return response()->json(['success' => false, 'message' => 'Registrasi daftar ulang sedang ditutup.'], 403);
        }

        $student = SiswaPpdb::query()
            ->where('nisn_hash', $validated['nisn_hash'])
            ->where('dicatat_admin', true)
            ->where('tahun_ajaran', $period->tahun_ajaran)
            ->where('status_diterima', true)
            ->first();

        if (! $student) {
            return response()->json(['success' => false, 'message' => 'Data siswa tidak valid untuk daftar ulang.'], 422);
        }

        $existingRegistration = $student->daftarUlang()->first();
        if ($existingRegistration !== null && $existingRegistration->status !== 'Ditolak') {
            $status = $existingRegistration->status ?? 'Menunggu Verifikasi';

            return response()->json([
                'success' => false,
                'message' => 'Siswa sudah mengirim daftar ulang dengan status '.$status.'. Pengajuan baru hanya dapat dikirim jika status sebelumnya ditolak.',
                'status' => $status,
            ], 409);
        }

        $baseUrl = rtrim((string) config('services.supabase.url'), '/');
        $serviceKey = (string) config('services.supabase.service_key');
        $bucket = (string) config('services.supabase.bucket');
        if ($baseUrl === '' || $serviceKey === '' || $bucket === '') {
            return response()->json(['success' => false, 'message' => 'Penyimpanan dokumen belum dikonfigurasi di server.'], 503);
        }
        if (str_starts_with($serviceKey, 'sb_publishable_')) {
            return response()->json(['success' => false, 'message' => 'Key server Supabase harus berupa secret/service_role, bukan publishable key.'], 503);
        }

        $path = 'mobile/'.$validated['nisn_hash'].'/'.$validated['jenis'].'-'.Str::uuid().'.jpg';
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));

        try {
            $supabaseRequest = Http::connectTimeout(5)
                ->timeout(15)
                ->withHeaders(['apikey' => $serviceKey]);
            if (str_starts_with($serviceKey, 'eyJ')) {
                $supabaseRequest = $supabaseRequest->withToken($serviceKey);
            }
            $response = $supabaseRequest->post("{$baseUrl}/storage/v1/object/upload/sign/".rawurlencode($bucket)."/{$encodedPath}");

            if (! $response->successful()) {
                return response()->json(['success' => false, 'message' => 'Supabase gagal menyiapkan upload dokumen.'], 502);
            }

            $token = $response->json('token');
            if (! is_string($token) || $token === '') {
                return response()->json(['success' => false, 'message' => 'Supabase tidak mengembalikan token upload.'], 502);
            }

            return response()->json([
                'success' => true,
                'bucket' => $bucket,
                'path' => $path,
                'token' => $token,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'message' => 'Tidak dapat terhubung ke penyimpanan dokumen.'], 502);
        }
    }

    // Mengambil semua data pendaftar (untuk ditampilkan di list Android)
    public function index(): JsonResponse
    {
        $tahunAjaran = RegistrationPeriod::query()->value('tahun_ajaran');
        $pendaftaran = SiswaPpdb::query()
            ->where('dicatat_admin', true)
            ->where('status_diterima', true)
            ->whereNotNull('tahun_ajaran')
            ->where('tahun_ajaran', $tahunAjaran)
            ->orderBy('nama_siswa')
            ->get(['id', 'nama_siswa', 'jenjang', 'tahun_ajaran']);

        return response()->json([
            'success' => true,
            'message' => 'List data pendaftaran',
            'data' => $pendaftaran,
        ], 200);
    }

    public function storeEncrypted(Request $request, FonnteWhatsAppService $whatsapp): JsonResponse
    {
        $validated = $request->validate([
            'no_pendaftaran' => ['required', 'string', 'max:50'],
            'nisn_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'nisn_enc' => ['required', 'string'],
            'nama_siswa_enc' => ['required', 'string'],
            'tanggal_lahir_enc' => ['required', 'string'],
            'nama_wali_enc' => ['required', 'string'],
            'no_wa_enc' => ['required', 'string'],
            'jenis_kelamin' => ['required', 'in:L,P'],
            'kelas' => ['required', 'string', 'max:50'],
            'asal_sekolah' => ['required', 'string', 'max:150'],
            'fcm_token' => ['nullable', 'string', 'max:255'],
        ]);

        $aesKey = base64_decode((string) config('services.registration.aes_key'), true);
        $hmacKey = base64_decode((string) config('services.registration.hmac_key'), true);

        if ($aesKey === false || strlen($aesKey) !== 32 || $hmacKey === false || $hmacKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Layanan registrasi belum dikonfigurasi.',
            ], 500);
        }

        $nisn = $this->decryptAndroidValue($validated['nisn_enc'], $aesKey);
        $namaSiswa = $this->decryptAndroidValue($validated['nama_siswa_enc'], $aesKey);
        $namaWali = $this->decryptAndroidValue($validated['nama_wali_enc'], $aesKey);
        $noWhatsapp = $this->decryptAndroidValue($validated['no_wa_enc'], $aesKey);
        $tanggalLahir = $this->decryptAndroidValue($validated['tanggal_lahir_enc'], $aesKey);

        if ($nisn === null || $namaSiswa === null || $namaWali === null || $noWhatsapp === null || $tanggalLahir === null) {
            return response()->json([
                'success' => false,
                'message' => 'Data registrasi tidak dapat dibaca. Periksa konfigurasi kunci aplikasi.',
            ], 422);
        }

        $expectedHash = hash_hmac('sha256', trim($nisn), $hmacKey);
        if (! hash_equals($expectedHash, $validated['nisn_hash'])) {
            return response()->json([
                'success' => false,
                'message' => 'Verifikasi NISN gagal. Silakan cek ulang NISN.',
            ], 422);
        }

        $request->merge([
            'nisn' => trim($nisn),
            'nama_siswa' => trim($namaSiswa),
            'nama_wali' => trim($namaWali),
            'no_whatsapp' => trim($noWhatsapp),
        ]);

        return $this->store($request, $whatsapp);
    }

    // Menambah pendaftaran baru dari aplikasi Android
    public function store(Request $request, FonnteWhatsAppService $whatsapp): JsonResponse
    {
        $registrationPeriod = RegistrationPeriod::query()->first();
        if (! $registrationPeriod?->acceptsRegistrationsAt(now('Asia/Jakarta'))) {
            return response()->json([
                'success' => false,
                'message' => 'Registrasi daftar ulang sedang ditutup.',
            ], 403);
        }

        $validated = $request->validate([
            'nisn' => ['required', 'digits:10'],
            'nama_siswa' => ['required', 'string', 'max:150'],
            'nama_wali' => ['required', 'string', 'max:100'],
            'no_whatsapp' => ['required', 'regex:/^[0-9]{8,20}$/'],
            'tanggal_verifikasi' => ['nullable', 'date'],
            'jam_verifikasi' => ['nullable', 'string'],
            'file_akta' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'file_kk' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'file_akta_path' => ['nullable', 'string', 'max:180', 'regex:/^mobile\/[a-f0-9]{64}\/akta-[a-f0-9-]{36}\.jpg$/'],
            'file_kk_path' => ['nullable', 'string', 'max:180', 'regex:/^mobile\/[a-f0-9]{64}\/kk-[a-f0-9-]{36}\.jpg$/'],
        ], [
            'file_akta.required_without' => 'Akta Kelahiran wajib diunggah.',
            'file_kk.required_without' => 'Kartu Keluarga wajib diunggah.',
        ]);

        validator($validated, [
            'file_akta' => ['required_without:file_akta_path'],
            'file_akta_path' => ['required_without:file_akta'],
            'file_kk' => ['required_without:file_kk_path'],
            'file_kk_path' => ['required_without:file_kk'],
        ])->validate();

        $siswa = SiswaPpdb::query()
            ->where('dicatat_admin', true)
            ->where('tahun_ajaran', $registrationPeriod->tahun_ajaran)
            ->where('nisn', $validated['nisn'])
            ->where('nama_siswa', $validated['nama_siswa'])
            ->where('status_diterima', true)
            ->first();

        if (! $siswa) {
            return response()->json([
                'success' => false,
                'message' => 'Data nama dan NISN tidak cocok dengan daftar siswa yang diterima PPDB.',
            ], 422);
        }

        $nisnHash = hash_hmac('sha256', trim($validated['nisn']), (string) base64_decode((string) config('services.registration.hmac_key'), true));
        foreach (['file_akta_path', 'file_kk_path'] as $pathField) {
            if (isset($validated[$pathField]) && ! str_starts_with($validated[$pathField], 'mobile/'.$nisnHash.'/')) {
                return response()->json(['success' => false, 'message' => 'Path dokumen tidak sesuai dengan data siswa.'], 422);
            }
        }

        $daftarUlangLama = $siswa->daftarUlang()->first();
        if ($daftarUlangLama !== null && $daftarUlangLama->status !== 'Ditolak') {
            $status = $daftarUlangLama->status ?? 'Menunggu Verifikasi';

            return response()->json([
                'success' => false,
                'message' => 'Siswa sudah mengirim daftar ulang dengan status '.$status.'. Pengajuan baru hanya dapat dikirim jika status sebelumnya ditolak.',
                'status' => $status,
            ], 409);
        }

        // Jika ada upload file Akta dari Android
        $fileAktaPath = null;
        if (isset($validated['file_akta_path'])) {
            $fileAktaPath = $validated['file_akta_path'];
        } elseif ($request->hasFile('file_akta')) {
            $fileAktaPath = $request->file('file_akta')->store('dokumen_ppdb', 'public');
        }

        // Jika ada upload file KK dari Android
        $fileKkPath = null;
        if (isset($validated['file_kk_path'])) {
            $fileKkPath = $validated['file_kk_path'];
        } elseif ($request->hasFile('file_kk')) {
            $fileKkPath = $request->file('file_kk')->store('dokumen_ppdb', 'public');
        }

        // Simpan data relasi daftar ulang / berkas
        $dataDaftarUlang = [
            'nama_wali' => $validated['nama_wali'],
            'no_whatsapp' => $validated['no_whatsapp'],
            'file_akta' => $fileAktaPath,
            'file_kk' => $fileKkPath,
            'status' => 'Menunggu Verifikasi',
            'catatan_admin' => null,
        ];

        if ($daftarUlangLama !== null) {
            $daftarUlangLama->update($dataDaftarUlang);
            $daftarUlang = $daftarUlangLama->refresh();
        } else {
            $daftarUlang = $siswa->daftarUlang()->create($dataDaftarUlang);
        }

        $whatsapp->sendAdminNewApplicationAlert('daftar_ulang', $siswa->nama_siswa, $siswa->nisn);
        $whatsapp->sendDaftarUlangSubmitted($daftarUlang);

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran berhasil dikirim dan tersimpan di database web!',
        ], 200);
    }

    private function decryptAndroidValue(string $encoded, string $key): ?string
    {
        $payload = base64_decode($encoded, true);
        if ($payload === false || strlen($payload) < 28) {
            return null;
        }

        $iv = substr($payload, 0, 12);
        $tag = substr($payload, -16);
        $ciphertext = substr($payload, 12, -16);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return $plaintext === false ? null : $plaintext;
    }

    // Melihat detail satu siswa berdasarkan ID
    public function show($id)
    {
        $tahunAjaran = RegistrationPeriod::query()->value('tahun_ajaran');
        $siswa = SiswaPpdb::query()
            ->where('dicatat_admin', true)
            ->where('status_diterima', true)
            ->whereNotNull('tahun_ajaran')
            ->where('tahun_ajaran', $tahunAjaran)
            ->find($id, ['id', 'nama_siswa', 'jenjang', 'tahun_ajaran']);

        if (! $siswa) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        return response()->json(['success' => true, 'data' => $siswa], 200);
    }

    // Mengubah data pendaftar dari Android
    public function update(Request $request, $id)
    {
        $siswa = SiswaPpdb::find($id);
        if (! $siswa) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        $validated = $request->validate([
            'nama_siswa' => ['sometimes', 'required', 'string', 'max:150'],
            'nisn' => ['sometimes', 'required', 'digits:10'],
            'jenjang' => ['sometimes', 'required', 'string'],
            'asal_sekolah' => ['sometimes', 'required', 'string'],
        ]);

        $siswa->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Data pendaftaran berhasil diperbarui!',
            'data' => $siswa,
        ], 200);
    }

    // Menghapus data pendaftar
    public function destroy($id)
    {
        $siswa = SiswaPpdb::find($id);
        if (! $siswa) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        $siswa->delete();

        return response()->json([
            'success' => true,
            'message' => 'Data pendaftaran berhasil dihapus!',
        ], 200);
    }

    public function validasi(Request $request, int $id, FonnteWhatsAppService $whatsapp): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:Menunggu Verifikasi,Diterima,Ditolak'],
        ]);

        try {
            // 1. GUNAKAN SiswaPpdb (sesuai nama model Anda) dan relasi daftarUlang
            $siswa = SiswaPpdb::query()->where('dicatat_admin', true)->with('daftarUlang')->findOrFail($id);

            // 2. Pastikan relasi daftarUlang ada
            if ($siswa->daftarUlang) {
                $siswa->daftarUlang->update([
                    'status' => $validated['status'],
                ]);
                $whatsapp->sendStatusUpdate($siswa->daftarUlang);

                return response()->json([
                    'success' => true,
                    'message' => 'Status berhasil diperbarui',
                    'data' => $siswa->daftarUlang,
                ]);
            }

            return response()->json(['success' => false, 'message' => 'Data daftar ulang tidak ditemukan'], 404);

        } catch (\Exception $e) {
            // Kirimkan pesan teknisnya ke Android jika error
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan server: '.$e->getMessage(),
            ], 500);
        }
    }
}
