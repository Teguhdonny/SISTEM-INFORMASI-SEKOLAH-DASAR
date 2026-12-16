<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbsensiGuru;
use App\Models\DaftarUlang;
use App\Models\Guru;
use App\Models\RegistrationPeriod;
use App\Models\SiswaPpdb;
use App\Services\FonnteWhatsAppService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminMobileController extends Controller
{
    private const ABSENSI_LATITUDE = -7.8025674;

    private const ABSENSI_LONGITUDE = 111.9798355;

    private const ABSENSI_RADIUS_METERS = 250;

    public function guru(): JsonResponse
    {
        $data = Guru::query()->orderBy('nama')->get()->map(fn (Guru $guru): array => $this->guruPayload($guru));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storeGuru(Request $request): JsonResponse
    {
        return $this->saveGuru($request);
    }

    public function updateGuru(Request $request, Guru $guru): JsonResponse
    {
        return $this->saveGuru($request, $guru);
    }

    public function destroyGuru(Guru $guru): JsonResponse
    {
        $photo = $guru->foto;
        $guru->delete();
        if ($photo) {
            Storage::disk('public')->delete($photo);
        }

        return response()->json(['success' => true, 'message' => 'Data guru berhasil dihapus.']);
    }

    private function saveGuru(Request $request, ?Guru $guru = null): JsonResponse
    {
        $isNew = $guru === null;
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:100'],
            'nip' => [$isNew ? 'required' : 'nullable', 'digits:18', Rule::unique('guru', 'nip')->ignore($guru?->id)],
            'lulusan' => ['nullable', 'string', 'max:2000'],
            'bagian' => ['required', 'string', 'max:100'],
            'kompetensi' => ['nullable', 'string', 'max:2000'],
            'foto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'nip.digits' => 'NIP harus terdiri dari tepat 18 digit angka.',
            'nip.unique' => 'NIP ini sudah terdaftar.',
            'foto.max' => 'Ukuran foto maksimal 2 MB.',
        ]);

        if (! $isNew && empty($validated['nip'])) {
            $validated['nip'] = $guru->nip;
        }

        $validated['lulusan'] = $this->normalizeLineList($validated['lulusan'] ?? '', 10, 200);
        $validated['kompetensi'] = $this->normalizeLineList($validated['kompetensi'] ?? '', 20, 100);

        $oldPhoto = $guru?->foto;
        if ($request->hasFile('foto')) {
            $validated['foto'] = $request->file('foto')->store('guru', 'public');
        }

        $guru ??= new Guru;
        $guru->fill($validated)->save();

        if ($request->hasFile('foto') && $oldPhoto) {
            Storage::disk('public')->delete($oldPhoto);
        }

        return response()->json([
            'success' => true,
            'message' => $isNew ? 'Data guru berhasil disimpan.' : 'Data guru berhasil diperbarui.',
            'data' => $this->guruPayload($guru->refresh()),
        ], $isNew ? 201 : 200);
    }

    private function guruPayload(Guru $guru): array
    {
        return [
            'id' => (string) $guru->id,
            'nip' => $guru->nip ?? '',
            'nama' => $guru->nama,
            'bagian' => $guru->bagian,
            'lulusan' => $guru->lulusan ?? '',
            'kompetensi' => $guru->kompetensi ?? '',
            'foto' => $guru->foto ? '/storage/'.$guru->foto : '',
        ];
    }

    private function normalizeLineList(string $value, int $maxItems, int $maxLength): string
    {
        $items = collect(preg_split('/\R/', $value) ?: [])
            ->map(fn (string $item): string => trim($item))
            ->filter()
            ->values();

        validator(['items' => $items->all()], [
            'items' => ['array', 'max:'.$maxItems],
            'items.*' => ['string', 'max:'.$maxLength],
        ])->validate();

        return $items->implode("\n");
    }

    public function dashboard(): JsonResponse
    {
        if ($this->aesKey() === null) {
            return $this->encryptionNotConfigured();
        }

        $totalGuru = Guru::query()->count();
        $daftarUlangPpdbAdmin = DaftarUlang::query()
            ->whereHas('siswaPpdb', fn (Builder $query) => $query->where('dicatat_admin', true));
        $menunggu = (clone $daftarUlangPpdbAdmin)
            ->where(fn (Builder $query) => $query->where('status', 'Menunggu Verifikasi')->orWhereNull('status'))
            ->count();
        $disetujui = (clone $daftarUlangPpdbAdmin)->whereIn('status', ['Diterima', 'Disetujui'])->count();
        $ditolak = (clone $daftarUlangPpdbAdmin)->where('status', 'Ditolak')->count();

        return response()->json([
            'success' => true,
            'total_guru' => $totalGuru,
            'hadir_hari_ini' => AbsensiGuru::query()->whereDate('tanggal', today('Asia/Jakarta'))->count(),
            'total_ppdb' => SiswaPpdb::query()->where('dicatat_admin', true)->count(),
            'menunggu' => $menunggu,
            'disetujui' => $disetujui,
            'ditolak' => $ditolak,
            'data' => SiswaPpdb::query()
                ->where('dicatat_admin', true)
                ->whereHas('daftarUlang')
                ->with(['daftarUlang', 'daftarUlang.siswaPpdb'])
                ->latest('updated_at')
                ->limit(5)
                ->get()
                ->map(fn (SiswaPpdb $siswa): array => $this->daftarUlangPayload($siswa->daftarUlang))
                ->values(),
        ]);
    }

    public function ppdb(): JsonResponse
    {
        $aesKey = $this->aesKey();
        if ($aesKey === null) {
            return $this->encryptionNotConfigured();
        }

        $data = SiswaPpdb::query()
            ->where('dicatat_admin', true)
            ->orderBy('nama_siswa')
            ->get()
            ->map(fn (SiswaPpdb $siswa): array => [
                'id' => (string) $siswa->id,
                'nama_enc' => $this->encryptValue((string) $siswa->nama_siswa, $aesKey),
                'nik_enc' => $this->encryptValue((string) $siswa->nik, $aesKey),
                'nisn_enc' => $this->encryptValue((string) $siswa->nisn, $aesKey),
                'no_daftar' => $siswa->no_pendaftaran,
                'jk' => match ($siswa->jenis_kelamin) {
                    'L', 'Laki-laki' => 'Laki-laki',
                    'P', 'Perempuan' => 'Perempuan',
                    default => $siswa->jenis_kelamin,
                },
                'periode' => $siswa->tahun_ajaran,
            ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storePpdb(Request $request): JsonResponse
    {
        return $this->savePpdb($request);
    }

    public function updatePpdb(Request $request, SiswaPpdb $siswaPpdb): JsonResponse
    {
        abort_unless($siswaPpdb->dicatat_admin, 404);

        return $this->savePpdb($request, $siswaPpdb);
    }

    public function destroyPpdb(SiswaPpdb $siswaPpdb): JsonResponse
    {
        abort_unless($siswaPpdb->dicatat_admin, 404);
        $siswaPpdb->delete();

        return response()->json(['success' => true, 'message' => 'Data siswa dihapus.']);
    }

    public function daftarUlang(): JsonResponse
    {
        if ($this->aesKey() === null) {
            return $this->encryptionNotConfigured();
        }

        $data = DaftarUlang::query()
            ->whereHas('siswaPpdb', fn ($query) => $query->where('dicatat_admin', true))
            ->with('siswaPpdb')
            ->latest('updated_at')
            ->get()
            ->map(fn (DaftarUlang $item): array => $this->daftarUlangPayload($item));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function showDaftarUlang(DaftarUlang $daftarUlang): JsonResponse
    {
        if ($this->aesKey() === null) {
            return $this->encryptionNotConfigured();
        }

        $daftarUlang->load('siswaPpdb');
        abort_unless($daftarUlang->siswaPpdb?->dicatat_admin, 404);

        return response()->json(['success' => true, 'data' => $this->daftarUlangPayload($daftarUlang, true)]);
    }

    public function validasiDaftarUlang(Request $request, DaftarUlang $daftarUlang, FonnteWhatsAppService $whatsapp): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['Diterima', 'Ditolak'])],
            'catatan' => ['nullable', 'required_if:status,Ditolak', 'string', 'max:2000'],
        ]);
        $daftarUlang->load('siswaPpdb');
        abort_unless($daftarUlang->siswaPpdb?->dicatat_admin, 404);
        $daftarUlang->update([
            'status' => $validated['status'],
            'catatan_admin' => $validated['status'] === 'Ditolak' ? trim((string) ($validated['catatan'] ?? '')) : null,
        ]);
        $whatsapp->sendStatusUpdate($daftarUlang->refresh());

        return response()->json(['success' => true, 'message' => 'Status daftar ulang diperbarui.']);
    }

    public function absensiHariIni(): JsonResponse
    {
        $data = AbsensiGuru::query()
            ->with('guru:id,nama')
            ->whereDate('tanggal', today('Asia/Jakarta'))
            ->orderBy('waktu')
            ->get()
            ->map(fn (AbsensiGuru $item): array => [
                'nama' => $item->guru?->nama ?? '-',
                'waktu' => $item->waktu?->timezone('Asia/Jakarta')->format('H:i') ?? '-',
                'status' => 'Hadir',
            ]);

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function simpanAbsensi(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'guru_id' => ['required', 'integer', 'exists:guru,id'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $distance = $this->distanceInMeters(
            (float) $validated['lat'],
            (float) $validated['lng'],
            self::ABSENSI_LATITUDE,
            self::ABSENSI_LONGITUDE,
        );
        if ($distance > self::ABSENSI_RADIUS_METERS) {
            return response()->json(['success' => false, 'message' => 'Lokasi berada di luar area sekolah.'], 422);
        }

        AbsensiGuru::query()->updateOrCreate(
            ['guru_id' => $validated['guru_id'], 'tanggal' => today('Asia/Jakarta')->toDateString()],
            [
                // Simpan sebagai UTC agar sesuai dengan timezone database dan model.
                'waktu' => now('Asia/Jakarta')->utc(),
                'latitude' => $validated['lat'],
                'longitude' => $validated['lng'],
            ],
        );

        return response()->json(['success' => true, 'message' => 'Absensi berhasil dicatat.']);
    }

    private function savePpdb(Request $request, ?SiswaPpdb $siswa = null): JsonResponse
    {
        $aesKey = $this->aesKey();
        if ($aesKey === null) {
            return $this->encryptionNotConfigured();
        }

        $validated = $request->validate([
            'nisn_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'nisn_enc' => ['required', 'string'],
            'nik_enc' => ['required', 'string'],
            'nama_enc' => ['required', 'string'],
            'jenis_kelamin' => ['required', Rule::in(['Laki-laki', 'Perempuan'])],
        ]);

        $nisn = $this->decryptValue($validated['nisn_enc'], $aesKey);
        $nik = $this->decryptValue($validated['nik_enc'], $aesKey);
        $nama = $this->decryptValue($validated['nama_enc'], $aesKey);
        $hmacKey = $this->hmacKey();
        if ($nisn === null || $nik === null || $nama === null) {
            return response()->json(['success' => false, 'message' => 'Data siswa tidak dapat dibaca. Periksa kesesuaian kunci AES Android dan Laravel.'], 422);
        }
        if ($hmacKey === null) {
            return response()->json(['success' => false, 'message' => 'Konfigurasi HMAC Laravel tidak valid.'], 503);
        }
        if (! hash_equals(hash_hmac('sha256', trim($nisn), $hmacKey), $validated['nisn_hash'])) {
            return response()->json(['success' => false, 'message' => 'Hash NISN tidak cocok. Samakan kunci HMAC Android dan Laravel.'], 422);
        }

        validator(['nik' => trim($nik), 'nisn' => trim($nisn), 'nama_siswa' => trim($nama)], [
            'nik' => ['required', 'digits:16', Rule::unique('siswa_ppdb', 'nik')->ignore($siswa?->id)],
            'nisn' => ['required', 'digits:10', Rule::unique('siswa_ppdb', 'nisn')->ignore($siswa?->id)],
            'nama_siswa' => ['required', 'string', 'max:150'],
        ])->validate();

        $tahunAjaranAktif = RegistrationPeriod::query()->value('tahun_ajaran');
        if (! $tahunAjaranAktif && (! $siswa || ! $siswa->tahun_ajaran)) {
            return response()->json(['success' => false, 'message' => 'Atur tahun ajaran aktif sebelum menambahkan data siswa PPDB.'], 422);
        }

        $siswa ??= new SiswaPpdb;
        $dataSiswa = [
            'nisn' => trim($nisn),
            'nik' => trim($nik),
            'nama_siswa' => trim($nama),
            'jenis_kelamin' => $validated['jenis_kelamin'],
            'status_diterima' => true,
            'dicatat_admin' => true,
        ];
        if (! $siswa->exists) {
            $dataSiswa['no_pendaftaran'] = 'PPDB-ADMIN-'.Str::upper(Str::random(8));
            $dataSiswa['tahun_ajaran'] = $tahunAjaranAktif;
        } elseif (! $siswa->tahun_ajaran) {
            $dataSiswa['tahun_ajaran'] = $tahunAjaranAktif;
        }
        $siswa->fill($dataSiswa)->save();

        return response()->json(['success' => true, 'message' => 'Data PPDB tersimpan.']);
    }

    private function daftarUlangPayload(DaftarUlang $item, bool $includeDocumentUrls = false): array
    {
        $student = $item->siswaPpdb;
        $key = $this->aesKey();

        return [
            'id' => (string) $item->id,
            'nama_siswa_enc' => $key ? $this->encryptValue((string) ($student?->nama_siswa ?? ''), $key) : '',
            'nisn_enc' => $key ? $this->encryptValue((string) ($student?->nisn ?? ''), $key) : '',
            'nama_wali_enc' => $key ? $this->encryptValue((string) $item->nama_wali, $key) : '',
            'no_wa_enc' => $key ? $this->encryptValue((string) $item->no_whatsapp, $key) : '',
            'kelas' => $student?->jenjang ?? '-',
            'asal_sekolah' => $student?->asal_sekolah ?? '-',
            'jenis_kelamin' => $student?->jenis_kelamin ?? '-',
            'tanggal_lahir_enc' => null,
            'status' => $item->status === 'Disetujui' ? 'Diterima' : ($item->status ?? 'Menunggu Verifikasi'),
            'file_akta' => $this->documentUrl($item->file_akta, $includeDocumentUrls),
            'file_kk' => $this->documentUrl($item->file_kk, $includeDocumentUrls),
            'catatan' => $item->catatan_admin ?? '',
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }

    private function documentUrl(?string $path, bool $includeSignedUrl): string
    {
        if (! $path) {
            return '';
        }

        if (! str_starts_with($path, 'mobile/')) {
            return asset('storage/'.$path);
        }

        if (! $includeSignedUrl) {
            return '';
        }

        $baseUrl = rtrim((string) config('services.supabase.url'), '/');
        $serviceKey = (string) config('services.supabase.service_key');
        $bucket = (string) config('services.supabase.bucket');
        if ($baseUrl === '' || $serviceKey === '' || $bucket === '') {
            return '';
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
        $supabaseRequest = Http::connectTimeout(5)
            ->timeout(15)
            ->withHeaders(['apikey' => $serviceKey]);
        if (str_starts_with($serviceKey, 'eyJ')) {
            $supabaseRequest = $supabaseRequest->withToken($serviceKey);
        }
        $response = $supabaseRequest->post("{$baseUrl}/storage/v1/object/sign/".rawurlencode($bucket)."/{$encodedPath}", ['expiresIn' => 900]);

        if (! $response->successful()) {
            return '';
        }

        $signedUrl = $response->json('signedURL');

        return is_string($signedUrl) && $signedUrl !== ''
            ? (str_starts_with($signedUrl, 'http') ? $signedUrl : $baseUrl.'/storage/v1'.$signedUrl)
            : '';
    }

    private function aesKey(): ?string
    {
        $encoded = config('services.registration.aes_key');
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;

        return is_string($key) && strlen($key) === 32 ? $key : null;
    }

    private function hmacKey(): ?string
    {
        $encoded = config('services.registration.hmac_key');
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function encryptValue(string $value, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return base64_encode($iv.$ciphertext.$tag);
    }

    private function decryptValue(string $encoded, string $key): ?string
    {
        $payload = base64_decode($encoded, true);
        if (! is_string($payload) || strlen($payload) < 28) {
            return null;
        }

        $value = openssl_decrypt(
            substr($payload, 12, -16),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            substr($payload, 0, 12),
            substr($payload, -16),
        );

        return $value === false ? null : $value;
    }

    private function encryptionNotConfigured(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Konfigurasi enkripsi belum tersedia.'], 503);
    }

    private function distanceInMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000;
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);
        $a = sin($latDelta / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
