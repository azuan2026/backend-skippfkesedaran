<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BahanController;
use App\Http\Controllers\BahanZipController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\InventoriController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\PegawaiController;
use App\Http\Controllers\PinjamanController;
use App\Http\Controllers\ReferenceController;
use App\Http\Controllers\SkuController;
use App\Http\Controllers\SlideController;
use App\Http\Controllers\StatistikController;
use App\Http\Controllers\TemplatController;
use App\Models\RefItem;
use Illuminate\Support\Facades\Route;

/*
| Semua laluan di bawah /api dan guna kumpulan middleware `web` (sesi + CSRF),
| kerana frontend Next.js mem-proxy /api/* dari origin yang sama.
*/

Route::pattern('jenis', implode('|', array_map(fn ($t) => preg_quote($t, '/'), array_keys(RefItem::TYPES))));

Route::prefix('api')->group(function () {
    Route::get('health', fn () => ['ok' => true]);

    // ── Auth ───────────────────────────────────────────────────────────────
    Route::prefix('auth')->middleware('throttle:auth')->group(function () {
        Route::get('google/redirect', [AuthController::class, 'googleRedirect']);
        Route::get('google/callback', [AuthController::class, 'googleCallback']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('csrf-cookie', [AuthController::class, 'csrfCookie']);
        Route::get('options', [AuthController::class, 'options']);
        // 404 kecuali DEV_LOGIN aktif dan bukan produksi (disemak dalam controller).
        Route::post('dev-login', [AuthController::class, 'devLogin']);
    });

    // ── Pengguna semasa (termasuk akaun belum aktif) ──────────────────────────
    Route::get('me', MeController::class)->middleware('auth.api:allow-inactive');

    // ── Pengguna aktif ─────────────────────────────────────────────────────────
    Route::middleware('auth.api')->group(function () {
        Route::get('ref', [ReferenceController::class, 'types']);
        Route::get('ref/{jenis}', [ReferenceController::class, 'index']);
        Route::middleware('role:superadmin')->group(function () {
            Route::post('ref/{jenis}', [ReferenceController::class, 'store']);
            Route::patch('ref/{jenis}/{id}', [ReferenceController::class, 'update'])->whereNumber('id');
        });

        Route::get('pegawai', PegawaiController::class);
        Route::get('dashboard', DashboardController::class);

        // ── Event ──────────────────────────────────────────────────────────────
        Route::prefix('events')->controller(EventController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::post('semak-pertindihan', 'conflicts');
            Route::get('{id}', 'show');
            Route::put('{id}', 'update');
            Route::post('{id}/lulus', 'approve');
            Route::post('{id}/tolak', 'reject');
            Route::post('{id}/batal', 'cancel');
            Route::post('{id}/laporan', 'report');
        });
        Route::get('events/{id}/bahan.zip', BahanZipController::class)->middleware('throttle:berat');

        // ── Templat dokumen (Fasa 2) ───────────────────────────────────────────
        Route::prefix('templat')->controller(TemplatController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('{id}', 'show');
            Route::get('{id}/muat-turun', 'download');
            Route::middleware('role:penyelaras,superadmin')->group(function () {
                Route::post('/', 'store');
                Route::put('{id}', 'update');
                Route::post('{id}/versi', 'addVersion');
                Route::delete('{id}', 'destroy');
            });
        });

        // ── SKU (Fasa 3) ────────────────────────────────────────────────────────
        Route::prefix('sku')->controller(SkuController::class)->group(function () {
            Route::get('/', 'mine');
            Route::middleware('role:penyelaras,superadmin')->group(function () {
                Route::get('semua', 'all');
                Route::get('petunjuk', 'indicators');
                Route::post('petunjuk', 'storeIndicator');
                Route::put('petunjuk/{id}', 'updateIndicator')->whereNumber('id');
                Route::get('sasaran', 'targets');
                Route::put('sasaran', 'saveTargets');
            });
        });
        Route::middleware('role:penyelaras,superadmin')->group(function () {
            Route::get('sku/eksport', [StatistikController::class, 'exportSku'])->middleware('throttle:berat');
            Route::get('statistik', [StatistikController::class, 'index']);
            Route::get('statistik/eksport', [StatistikController::class, 'export'])->middleware('throttle:berat');
            Route::get('storan', [StatistikController::class, 'storan']);
        });

        // ── Jana slide (Fasa 3) ─────────────────────────────────────────────────
        Route::prefix('slide')->controller(SlideController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store')->middleware('throttle:10,1');
            Route::get('event', 'events');
            Route::post('calon', 'candidates');
            Route::get('tema', 'theme');
            Route::middleware('role:superadmin')->group(function () {
                Route::put('tema', 'updateTheme');
                Route::post('tema/logo', 'uploadLogo');
                Route::delete('tema/logo', 'deleteLogo');
            });
            Route::get('{id}', 'show');
            Route::get('{id}/muat-turun', 'download');
            Route::delete('{id}', 'destroy');
        });

        // ── Pinjaman (Fasa 2) ──────────────────────────────────────────────────
        Route::prefix('pinjaman')->controller(PinjamanController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('ketersediaan', 'availability');
            Route::get('bergerak', 'moving');
            Route::get('unit/{unitId}', 'forUnit');
            Route::get('{id}', 'show');
            Route::put('{id}', 'update');
            Route::post('{id}/lulus', 'approve');
            Route::post('{id}/tolak', 'reject');
            Route::post('{id}/batal', 'cancel');
            Route::post('{id}/keluar', 'issue');
            Route::post('{id}/pulang', 'return');
        });

        // ── Inventori (Fasa 2) ─────────────────────────────────────────────────
        Route::prefix('inventori')->controller(InventoriController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('kod/{kod}', 'resolve');
            Route::get('{id}', 'show');
            Route::get('{id}/sejarah', 'history');
            Route::middleware('role:pengurus_stor,superadmin')->group(function () {
                Route::post('/', 'store');
                Route::post('import', 'import');
                Route::post('label', 'labels');
                Route::patch('unit/{unitId}', 'updateUnit');
                Route::put('{id}', 'update');
                Route::delete('{id}', 'destroy');
                Route::post('{id}/unit', 'addUnits');
                Route::post('{id}/stok', 'adjustStock');
                Route::post('{id}/gambar', 'uploadImage');
                Route::delete('{id}/gambar', 'deleteImage');
            });
        });

        // ── Bahan ──────────────────────────────────────────────────────────────
        Route::prefix('bahan')->controller(BahanController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store')->middleware('throttle:upload');
            Route::get('tetapan', 'settings');
            Route::get('{id}', 'show');
            Route::put('{id}', 'update');
            Route::delete('{id}', 'destroy');
            Route::post('{id}/lulus', 'approve');
            Route::post('{id}/tolak', 'reject');
            Route::get('{id}/muat-turun', 'download');
            Route::get('{id}/upload', 'uploadStatus');
            Route::post('{id}/upload/url', 'uploadUrls');
            Route::post('{id}/upload/selesai', 'uploadComplete');
            Route::delete('{id}/upload', 'uploadAbort');
        });

        Route::prefix('admin')->middleware('role:superadmin')->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::patch('users/{id}', [UserController::class, 'update']);
            Route::get('audit-logs', [AuditLogController::class, 'index']);
        });
    });
});
