<?php

use App\Http\Controllers\Api\AdminMobileController;
use App\Http\Controllers\Api\PendaftaranController;
use App\Http\Controllers\Api\RegistrasiController;
use App\Http\Controllers\SchoolChatbotController;
use App\Models\Berita;
use App\Models\Guru;
use App\Models\ProfilSekolah;
use App\Models\RegistrationPeriod;
use App\Models\VisiMisi;
use Illuminate\Support\Facades\Route;

Route::get('/pendaftaran', [PendaftaranController::class, 'index']);
Route::post('/pendaftaran', [PendaftaranController::class, 'store']);
Route::post('/registrasi', [PendaftaranController::class, 'storeEncrypted']);
Route::post('/registrasi/upload-url', [PendaftaranController::class, 'createDocumentUploadUrl'])->middleware('throttle:10,1');
Route::post('/pendaftaran/{id}/validasi', [PendaftaranController::class, 'validasi']);

Route::get('/registrasi/info', function () {
    $registrationPeriod = RegistrationPeriod::query()->first();

    return response()->json([
        'success' => true,
        'dibuka' => $registrationPeriod?->acceptsRegistrationsAt(now('Asia/Jakarta')) ?? false,
        'periode' => $registrationPeriod?->tahun_ajaran ?? '-',
    ]);
});

Route::get('/registrasi/cek', [RegistrasiController::class, 'cek']);

Route::post('/chatbot', SchoolChatbotController::class)
    ->middleware('throttle:10,1')
    ->name('api.chatbot.message');

Route::get('/berita', function () {
    $berita = Berita::query()
        ->where('status', 'Aktif')
        ->latest('tanggal_kegiatan')
        ->latest('id')
        ->get(['id', 'judul', 'kategori', 'tanggal_kegiatan', 'foto', 'isi'])
        ->map(fn (Berita $item): array => [
            'id' => $item->id,
            'judul' => $item->judul,
            'kategori' => $item->kategori,
            'tanggal' => $item->tanggal_kegiatan?->format('Y-m-d'),
            'foto' => $item->foto ? asset('storage/'.$item->foto) : null,
            'isi' => $item->isi,
        ]);

    return response()->json([
        'success' => true,
        'data' => $berita,
    ]);
});

Route::get('/sekolah', function () {
    $profilSekolah = ProfilSekolah::query()->first();
    $visi = VisiMisi::query()->where('kategori', 'Visi')->value('deskripsi');
    $misi = VisiMisi::query()->where('kategori', 'Misi')->orderBy('id')->pluck('deskripsi');

    return response()->json([
        'success' => true,
        'data' => [
            'nama' => $profilSekolah?->nama_sekolah ?? 'SD Negeri Pojok 2 Kota Kediri',
            'alamat' => $profilSekolah?->alamat ?? 'Jalan Mastrip Nomor 59, Kota Kediri, 64115, Jawa Timur',
            'telepon' => $profilSekolah?->kontak ?: ($profilSekolah?->no_whatsapp_admin ?: '-'),
            'visi' => $visi ?? 'MEWUJUDKAN GENERASI MUDA YANG BERAKHLAK MULIA, MANDIRI, KREATIF BERWAWASAN GLOBAL DAN PEDULI LINGKUNGAN',
            'misi' => $misi->isNotEmpty() ? $misi->implode("\n") : 'Melaksanakan pembelajaran yang efektif dan mengembangkan potensi serta karakter siswa.',
        ],
    ]);
});

Route::get('/guru', function () {
    $guru = Guru::query()
        ->orderBy('nama')
        ->get(['id', 'nip', 'nama', 'lulusan', 'bagian', 'kompetensi', 'foto'])
        ->map(fn (Guru $guru): array => [
            'id' => $guru->id,
            'nama' => $guru->nama,
            'nip' => $guru->nip ?: '-',
            'tugas' => $guru->bagian ?: ($guru->kompetensi ?: '-'),
            'jenjang' => $guru->lulusan ?: '-',
            'foto' => $guru->foto ? '/storage/'.$guru->foto : null,
        ]);

    return response()->json(['success' => true, 'data' => $guru]);
});

Route::middleware('firebase.admin')->group(function () {
    Route::get('/admin/dashboard', [AdminMobileController::class, 'dashboard']);
    Route::get('/admin/guru', [AdminMobileController::class, 'guru']);
    Route::post('/admin/guru', [AdminMobileController::class, 'storeGuru']);
    Route::put('/admin/guru/{guru}', [AdminMobileController::class, 'updateGuru']);
    Route::delete('/admin/guru/{guru}', [AdminMobileController::class, 'destroyGuru']);
    Route::get('/admin/ppdb', [AdminMobileController::class, 'ppdb']);
    Route::post('/admin/ppdb', [AdminMobileController::class, 'storePpdb']);
    Route::put('/admin/ppdb/{siswaPpdb}', [AdminMobileController::class, 'updatePpdb']);
    Route::delete('/admin/ppdb/{siswaPpdb}', [AdminMobileController::class, 'destroyPpdb']);
    Route::get('/admin/daftar-ulang', [AdminMobileController::class, 'daftarUlang']);
    Route::get('/admin/daftar-ulang/{daftarUlang}', [AdminMobileController::class, 'showDaftarUlang']);
    Route::post('/admin/daftar-ulang/{daftarUlang}/validasi', [AdminMobileController::class, 'validasiDaftarUlang']);
    Route::get('/absensi/hari-ini', [AdminMobileController::class, 'absensiHariIni']);
    Route::post('/absensi', [AdminMobileController::class, 'simpanAbsensi']);
});
