<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

class PlatformSettingsController extends Controller
{
    public function __invoke(): Response
    {
        $taxBasisPoints = config('pos.tax_basis_points');
        $mailDriver = (string) config('mail.default');
        $mailCredentialsConfigured = match ($mailDriver) {
            'smtp' => filled(config('mail.mailers.smtp.username')) && filled(config('mail.mailers.smtp.password')),
            'postmark' => filled(config('services.postmark.key')),
            'resend' => filled(config('services.resend.key')),
            'ses', 'ses-v2' => filled(config('services.ses.key')) && filled(config('services.ses.secret')),
            default => false,
        };

        return Inertia::render('Admin/Settings/Index', [
            'groups' => [
                [
                    'title' => 'Platform',
                    'settings' => [
                        ['label' => 'Nama aplikasi', 'value' => (string) config('app.name'), 'description' => 'Nama yang digunakan oleh aplikasi.'],
                        ['label' => 'Locale', 'value' => (string) config('app.locale'), 'description' => 'Locale default aplikasi.'],
                        ['label' => 'Timezone penyimpanan', 'value' => (string) config('app.timezone'), 'description' => 'Timestamp disimpan mengikuti konfigurasi aplikasi; laporan admin memakai Asia/Jakarta.'],
                        ['label' => 'Mata uang laporan', 'value' => 'IDR', 'description' => 'Format nominal yang digunakan oleh kontrak laporan POS.'],
                    ],
                ],
                [
                    'title' => 'Operasional POS',
                    'settings' => [
                        ['label' => 'Pajak POS', 'value' => $taxBasisPoints === null ? 'Belum dikonfigurasi' : sprintf('%d,%02d%%', intdiv((int) $taxBasisPoints, 100), (int) $taxBasisPoints % 100),
                            'description' => 'Hanya untuk informasi. Konfigurasi ini tidak dapat diubah dari dashboard.'],
                    ],
                ],
                [
                    'title' => 'Keamanan sesi',
                    'settings' => [
                        ['label' => 'Masa idle sesi', 'value' => (int) config('session.lifetime').' menit', 'description' => 'Nilai konfigurasi; bukan kontrol sesi dinamis.'],
                        ['label' => 'Driver sesi', 'value' => (string) config('session.driver'), 'description' => 'Backend penyimpanan sesi aplikasi.'],
                        ['label' => 'HTTPS-only cookie', 'value' => config('session.secure') === true ? 'Aktif' : 'Tidak dipastikan aktif', 'description' => 'Status efektif konfigurasi cookie sesi.'],
                        ['label' => 'SameSite cookie', 'value' => (string) config('session.same_site'), 'description' => 'Kebijakan SameSite cookie sesi.'],
                        ['label' => 'Email verification', 'value' => 'Wajib untuk admin, owner, dan visitor', 'description' => 'Ditegakkan oleh middleware dan jalur autentikasi.'],
                        ['label' => 'Two-factor authentication', 'value' => 'Belum tersedia', 'description' => 'Backlog sebelum production; bukan kontrol yang aktif.'],
                        ['label' => 'Rate limit API publik', 'value' => 'Katalog 60/menit · geocoding 20/menit · routing 20/menit per IP', 'description' => 'Batas yang didefinisikan pada limiter aplikasi; routing juga memiliki batas agregat aplikasi.'],
                    ],
                ],
                [
                    'title' => 'Layanan terhubung',
                    'settings' => [
                        ['label' => 'Mailer', 'value' => $mailDriver.' · '.($mailCredentialsConfigured ? 'credential tersedia' : 'credential tidak dikonfirmasi'),
                            'description' => 'Hanya status konfigurasi; credential tidak pernah dikirim ke browser.'],
                        ['label' => 'Payment gateway', 'value' => 'Belum tersedia untuk pembayaran visitor atau subscription',
                            'description' => 'POS dan order visitor tidak ditafsirkan sebagai pendapatan platform.'],
                        ['label' => 'Subscription', 'value' => 'Direncanakan pada Phase 3B', 'description' => 'Paket Starter, Growth, dan Pro tetap tersedia di halaman pricing; billing belum diaktifkan.'],
                    ],
                ],
            ],
            'readOnly' => true,
        ]);
    }
}
