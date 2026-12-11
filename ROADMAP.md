# Roadmap pengembangan CafeFinder

| Fase | Lingkup | Urutan |
|---|---|---|
| 1 | Security Hardening | S1–S4 selesai. |
| 2 | Integrasi backend POS | P1, P2, dan P2.1 selesai untuk kelanjutan pengembangan; bukan persetujuan deployment production. |
| 3 | Integrasi Visitor | Phase 3 selesai untuk kelanjutan pengembangan; order, reservasi, privasi, dan histori terintegrasi. |
| 3A | Super Admin & Platform Management | 3A.1–3A.6.2 selesai untuk kelanjutan pengembangan. Pemeriksaan deployment, enrollment, dan recovery tetap menjadi production gate. |
| 3B | Subscription, Billing & Platform Monetization | Audit pricing saat ini menemukan presentasi paket statis tanpa subscription, billing, invoice, atau gateway backend. Rancangan monetisasi menunggu persetujuan bisnis dan schema. |
| 4 | Code Cleanup | Tindak lanjuti temuan yang sudah diverifikasi melalui tracing penggunaan dan uji regresi. |
| 5 | Testing and Production Readiness | Uji lintas role, integrasi, regresi, produksi, keamanan deployment, pemulihan, dan observability. |

## Status dan backlog release

- 2FA TOTP wajib untuk administrator telah diimplementasikan dengan migration aditif dan dependency Pragmarx; migration hanya diuji pada database disposable. Enrollment seluruh admin existing harus diselesaikan sebelum operasi production.
- Dependency security remediation 3A.6.2 selesai untuk lockfile PHP dan frontend: Composer dan npm audit bersih. Upgrade dilakukan tanpa major upgrade aplikasi; seluruh regression gate tetap diperlukan untuk release.
- Validasi ulang akses database langsung terhadap `platform_audit_logs`, kebijakan backup immutable, konfigurasi production, rate limits, session policy, dan pemulihan administrator sebelum production.
- Phase 3B belum dimulai. Pricing Starter, Growth, dan Pro tetap presentasi paket; belum ada subscription, billing, invoice, gateway, entitlement, atau pendapatan platform yang tervalidasi.
- Phase 4 backlog: evaluasi Pint global, ukuran chunk halaman Welcome, dan pembersihan kode/dependency hanya setelah tracing pemakaian.
- Phase 5 backlog: migration rollback review terkait `reviews_order_id_unique` dan foreign key; kebijakan rollback production yang mempertahankan histori; verifikasi kebijakan retensi serta konfigurasi production; full staging dan release checks.

## Phase 3A — Super Admin & Platform Management

### Status implementasi

- 3A.1–3A.5 telah diimplementasikan: dedicated admin login, provisioning CLI, Gate dan route admin, overview aktual, read-only user/cafe/transaction/reservation/POS-session management, administrative actions dengan audit log, reports/CSV, settings read-only, dan review moderation dengan visibility reconciliation.
- 3A.6 security audit, regression dan integration testing selesai. 3A.6.1 mandatory TOTP serta 3A.6.2 dependency remediation telah dijalankan dan diuji pada SQLite serta MariaDB disposable; verification gate sebelum production tetap wajib.
- Data admin memakai `UserRole::ADMIN`; admin tidak otomatis mendapat akses POS.

### Audit dan rancangan awal (historis)

- [UserRole](app/Enums/UserRole.php#L5) sudah mendefinisikan `admin`. [LoginRequest](app/Http/Requests/Auth/LoginRequest.php#L30) mengenali role tersebut, [route dashboard](routes/web.php#L54) memeriksa kesesuaian role, dan [registrasi publik](app/Http/Controllers/Auth/RegisteredUserController.php#L42) hanya menerima `owner` atau `visitor`. Dashboard administratif yang ada memakai angka dan aktivitas tetap di [AdminDashboard.jsx](resources/js/Pages/Dashboard/AdminDashboard.jsx#L3). Pemeriksaan role dashboard belum mencakup otorisasi per operasi administratif atau autentikasi dua faktor.
- Registrasi owner [dapat membuat gerai secara langsung](app/Http/Controllers/Auth/RegisteredUserController.php#L90) atau membuat akun tanpa gerai untuk provisioning. Hubungan `cafes.owner_id` yang unik dan `users.cafe_id` untuk kasir sudah tersedia. `cafes.is_open` digunakan untuk kondisi buka gerai. Status persetujuan, suspend dan aktivasi platform memerlukan model state tersendiri agar jam operasional tetap berfungsi. [Relasi pemilik](database/migrations/2026_12_04_201107_add_owner_and_cashier_cafe_relationships.php#L14) · [Skema kafe](database/migrations/2026_11_03_095458_create_cafes_table.php#L14)
- `orders`, `payments`, `reservations`, `reviews`, balasan, dan voting sudah tersedia untuk pembacaan administratif. Audit kode belum menemukan modul laporan pengguna, audit administratif, akuntansi pendapatan platform, atau pengaturan admin yang tersimpan. Pajak POS masih bersumber dari konfigurasi server yang telah disetujui. [Skema transaksi](database/migrations/2026_11_17_143947_create_cafe_operations_tables.php#L54) · [Skema ulasan](database/migrations/2026_11_17_143948_create_cafe_engagement_tables.php#L23) · [Konfigurasi POS](config/pos.php)

### Arsitektur dan otorisasi yang diusulkan

Pertahankan `UserRole::ADMIN` dan tampilkan nama Super Admin pada antarmuka. Pakai autentikasi Laravel yang sudah terpasang, pemeriksaan admin aktif, verifikasi email, dan Gate atau Policy per tindakan dalam grup web `admin.*`. Gunakan Form Request untuk mutasi, service transaksi untuk provisioning dan perubahan status yang memerlukan audit, serta daftar atribut eksplisit dalam Inertia props. Default seluruh akses administratif adalah ditolak. Login pascaautentikasi dan tautan lama `/dashboard/admin` diarahkan ke `/admin` setelah middleware berlaku. Jalur owner, cashier, visitor, dan policy POS tetap independen.

Halaman Inertia diusulkan di `resources/js/Pages/Admin` dengan sidebar responsif dan komponen tabel, status, pagination, serta form yang konsisten dengan dashboard CafeFinder. Setiap halaman menampilkan loading, empty state dan error yang sesuai. Pengumpulan metrik memakai agregasi database dan filter waktu yang terbatas. Mutasi memakai CSRF, row lock pada operasi yang bersaing, dan event audit di transaksi yang sama.

| Halaman | Endpoint web usulan | Ability usulan | Acceptance criteria |
|---|---|---|---|
| Overview | `GET /admin` | `admin.overview.view` | Angka aktual untuk total pengguna, owner, cashier, visitor, total dan status kafe, transaksi, pemesanan dan reservasi. Pertumbuhan pengguna dikelompokkan per periode. Aktivitas terbaru bersumber dari audit atau peristiwa bisnis yang tercatat. Statistik penggunaan memakai metrik yang datanya tersedia, misalnya jumlah gerai bertransaksi dan reservasi per periode. |
| Kafe | `GET /admin/cafes`, `GET /admin/cafes/{cafe}`, `POST /admin/cafes/provision`, `PATCH /admin/cafes/{cafe}/approval`, `PATCH /admin/cafes/{cafe}/status` | `admin.cafes.view`, `admin.cafes.provision`, `admin.cafes.manage` | Pencarian, filter status dan pagination. Detail owner, persetujuan, provisioning idempotent, aktivasi, deaktivasi dan suspend mengikuti transisi yang disetujui. Data dan transaksi historis tetap tersedia. |
| Pengguna | `GET /admin/users`, `GET /admin/users/{user}`, `PATCH /admin/users/{user}/status`, `PATCH /admin/users/{user}/owner-cafe` | `admin.users.view`, `admin.users.manage` | Filter role, status dan verifikasi email. Relasi owner unik tetap valid. Suspend mencabut akses sesuai kebijakan yang disetujui. Password, PIN, hash dan token tidak muncul. Operasi paralel tidak dapat menonaktifkan atau menurunkan admin aktif terakhir. Jalur perubahan role istimewa menunggu keputusan mekanisme provisioning dan pemulihan. |
| Transaksi | `GET /admin/transactions`, `GET /admin/transactions/{order}` | `admin.transactions.view` | Gunakan akses baca dengan snapshot nominal, filter gerai, rentang tanggal, metode dan status. Status pembayaran bersumber dari catatan server. Admin tidak mendapat kemampuan checkout, shift atau operasi POS melalui role ini. |
| Moderasi | `GET /admin/reviews`, `PATCH /admin/reviews/{review}/moderation`. Endpoint laporan menyusul jika sumber dan alurnya disetujui | `admin.content.view`, `admin.content.moderate` | Tindakan moderasi terotorisasi, tercatat, dan tercermin di tampilan publik. Paket awal memakai ulasan yang tersedia. Kategori atau informasi publik dikelola melalui form terbatas jika use case disetujui. |
| Pengaturan | `GET /admin/settings`, `PATCH /admin/settings` | `admin.settings.view`, `admin.settings.manage` | Hanya pengaturan umum, registrasi, provisioning dan feature flag yang diizinkan. Validasi per key dan perubahan tercatat. Secret dan konfigurasi mentah tidak dikirim ke browser. |
| Audit | `GET /admin/audit-logs`, `GET /admin/audit-logs/{entry}` | `admin.audit.view` | Filter aktor, tindakan, objek dan waktu. Perubahan role, provisioning, persetujuan, suspend, aktivasi dan pengaturan tercatat dengan pelaku, objek dan waktu. Tidak tersedia endpoint pengeditan log. |

Nilai transaksi seluruh gerai dihitung dari catatan pembayaran yang sah menurut definisi laporan yang disetujui. Jumlah pesanan, jumlah pembayaran, dan nilai bruto ditampilkan terpisah agar satu pesanan dengan beberapa pembayaran tidak terhitung ganda dalam jumlah pesanan. Jika Phase 3 mengenalkan refund, tampilkan dan rekonsiliasi sesuai status serta data refund yang tercatat. Pendapatan CafeFinder hanya dapat ditampilkan setelah tersedia aturan biaya platform dan sumber pencatatan yang sah. Sebelum itu, gunakan status “belum tersedia” untuk metrik pendapatan platform.

### Phase 3A.6.1 — Mandatory Super Admin Two-Factor Authentication

- Status: implementasi selesai dan diverifikasi. Menggunakan TOTP standar melalui `pragmarx/google2fa-laravel` dan QR SVG lokal; seluruh Super Admin wajib enrollment dan challenge sebelum mengakses dashboard atau endpoint administratif.
- Skema aditif yang disetujui: `admin_two_factor_credentials` dengan secret terenkripsi, counter anti-replay, hash recovery code, dan foreign key `user_id` RESTRICT. Migration hanya diuji pada database disposable; database aktif tidak disentuh.
- Flow: dedicated maupun login umum melakukan autentikasi password tanpa remember-me; autentikasi admin tetap pending sampai TOTP atau recovery code valid. Session credential fingerprint memaksa session lama kehilangan akses setelah reset/perubahan credential.
- Recovery: `php artisan cafefinder:recover-admin-2fa {email}` meminta konfirmasi operator server, menghapus credential aktif, mencatat OS operator terverifikasi tanpa actor user palsu, mencabut remember token/session database, dan mewajibkan enrollment ulang.
- Deployment blocker: backup `APP_KEY` yang aman dan database; jalankan migration sebelum mengaktifkan aplikasi baru; jangan rollback ke kode pre-2FA atau drop tabel pada production; validasi full suite dan MariaDB concurrency sebelum release. Recovery tidak dapat mendekripsi secret jika `APP_KEY` hilang.

### Phase 3A.6.2 — Dependency Security Remediation & Final Development Gate

- Composer audit bersih setelah pembaruan Laravel Framework 13.46.0, Symfony components 8.2.1, Guzzle 8.7.0, dan dependency rentan terkait. Constraint `brick/math` tetap di major 0.x.
- `npm audit` bersih setelah `ws` transitif dikunci pada 8.23.2 melalui root override. Audit lockfile tidak mengubah dependency pricing atau UI CafeFinder.
- Full SQLite, MariaDB/InnoDB 2FA dan concurrency, PHP lint, Pint terarah, production build, serta `git diff --check` dijalankan; catat hasil final pada review fase.
- Composer/npm advisory tetap perlu diaudit pada setiap release; dependency major yang masih outdated tidak dinaikkan tanpa review kompatibilitas.

### Struktur database yang perlu diputuskan

| Kebutuhan | Skema atau sumber yang diusulkan | Persetujuan yang diperlukan |
|---|---|---|
| Identitas dan role | Gunakan `users.role`, `users.email_verified_at`, dan model `User` dari autentikasi saat ini. | Tentukan bootstrap admin via prosedur terbatas, siapa yang boleh mengubah role administratif, pemulihan, autentikasi dua faktor, dan konfirmasi ulang untuk mutasi sensitif. Evaluasi sarana autentikasi dua faktor sebelum memilih skema atau dependency. |
| Siklus akun dan gerai | Gunakan relasi gerai dan owner yang ada. Migrasi aditif diusulkan untuk status platform pada `users` dan `cafes` jika disetujui, dengan indeks sesuai query daftar. | Tentukan arti pending, aktif, nonaktif dan suspend, kewenangan perubahan, default akun lama, serta efek pada akses owner/kasir, sesi, katalog publik, pesanan berjalan, dan shift terbuka. Pertahankan aturan owner satu gerai sampai ada keputusan lain. |
| Audit administratif | Usulan `platform_audit_logs` append-only dengan identitas administrator, aksi, tipe dan referensi objek, waktu, serta metadata before/after yang diizinkan. Indeks untuk aktor/waktu dan objek/waktu. | Setujui retensi, akses baca, penyimpanan identitas saat akun lama diarsipkan, dan migrasi. Credential, hash, token, request body mentah dan data yang tidak diperlukan dikecualikan. |
| Pengaturan | Mulai dari konfigurasi yang sudah tersedia. Bila admin perlu mengubah pengaturan saat runtime, usulkan penyimpanan settings dengan key unik, tipe nilai tervalidasi dan daftar key yang diizinkan. | Setujui perubahan registrasi dan provisioning, fitur yang boleh diubah, serta kewenangan pajak platform dan override gerai. Nominal struk historis tidak dihitung ulang. |
| Moderasi dan pendapatan | Gunakan `reviews`, `orders`, `payments`, dan `reservations` selama datanya memenuhi kebutuhan. | Kolom moderasi atau tabel laporan hanya setelah workflow pelaporan disetujui. Ledger biaya atau payout hanya setelah syarat komersial dan sumber rekonsiliasi disetujui. |

### Urutan implementasi dan verifikasi

1. **Akses dan audit dasar** · Prioritas tinggi, kompleksitas menengah, risiko tinggi. Setelah kebijakan identitas, akses dan retensi disetujui, buat grup admin, jalur bootstrap/pemulihan, dan log aksi. Uji guest, owner, cashier, visitor, admin tanpa verifikasi, admin aktif, penolakan mass assignment role dan ID, perlindungan admin terakhir dalam operasi paralel, serta akses log dan redaksi data.
2. **Overview dan monitoring transaksi** · Prioritas tinggi, kompleksitas menengah. Gunakan data Phase 2 untuk transaksi POS. Uji jumlah, periode, pagination, filter, redaksi, dan batas akses. Tambahkan hasil Inertia responsif, keyboard navigation, empty state dan loading. Statistik transaksi visitor dan reservasi dihubungkan setelah Phase 3 menulis data yang sah.
3. **Provisioning dan lifecycle** · Prioritas tinggi, kompleksitas menengah–tinggi, risiko tinggi. Setelah kebijakan lifecycle dan migrasi disetujui, gunakan relasi yang ada dan catat mutasi atomik. Uji owner sudah terhubung, konflik provisioning paralel, penyalahgunaan ID, suspend/aktivasi, pencabutan sesi, histori dan onboarding.
4. **Moderasi dan pengaturan** · Prioritas menengah, kompleksitas sesuai workflow. Setelah matriks wewenang disetujui, uji akses per ability, transisi status, dampak ke katalog, validasi dan pencatatan pengaturan, perubahan pajak tanpa mengubah histori, serta larangan membaca secret.
5. **Release gate** · Jalankan uji fitur dan regresi Phase 1–3 di database disposable, verifikasi penguncian pada engine deployment, PHP lint, build produksi, dan pemeriksaan antarmuka browser. Catat prosedur pemulihan admin serta hak akses operasional sebelum peluncuran.

Mutasi administratif dan migration yang disetujui kini tersedia dalam implementasi 3A.3.2 dan 3A.5. Perubahan schema dan kebijakan baru di luar persetujuan tersebut tetap memerlukan review terlebih dahulu.

## Phase 3B — Subscription, Billing & Platform Monetization

### Audit awal yang terverifikasi

- Halaman `/pricing` merender `Pricing.jsx` dan `PricingPlans.jsx`. Komponen tersebut memuat paket Starter, Growth, dan Pro beserta harga, fitur, perbandingan, serta diskon tahunan secara hardcoded di frontend.
- Tombol paket mengarah ke registrasi owner dengan query `plan`; audit source tidak menemukan handler yang menyimpan pilihan paket sebagai subscription.
- Audit model, migration, controller, service, route, middleware, policy, dan konfigurasi gateway tidak menemukan entitas subscription, invoice/billing, lifecycle trial/renewal/cancellation/expiration, atau feature entitlement platform.
- Tabel `payments` terkait `orders` dan digunakan oleh POS/order. Itu adalah pembayaran transaksi gerai, bukan tagihan langganan CafeFinder. Nilainya tidak dapat dipakai sebagai pendapatan platform.
- Belum ada data subscription aktual valid untuk ditampilkan sebagai revenue atau analytics pada Super Admin. Harga dan benefit pricing saat ini merupakan materi presentasi frontend, bukan kontrak billing.

### Rencana integrasi

1. **Business rules dan paket** — setujui pemilik kontrak (owner atau gerai), daftar paket, harga, pajak, siklus tagihan, trial, upgrade/downgrade, grace period, renewal, cancellation, refund, dan definisi pendapatan yang diakui.
2. **Schema dan lifecycle** — usulkan model plan, subscription, invoice, pembayaran subscription, serta entitlement setelah aturan disetujui. Pisahkan relasi, identifiers, status, dan nominal dari `orders`/`payments` POS; pertahankan snapshot harga/invoice historis dan constraint idempotency.
3. **Payment provider** — pilih provider dan mekanisme konfirmasi sah (webhook tervalidasi, idempotent event, signature, replay protection). Jangan menandai lunas dari callback browser atau simulasi.
4. **Owner billing** — hubungkan pilihan paket dengan subscription backend dan halaman status/invoice aktual; hilangkan harga simulasi dari CTA sampai transaksi subscription dapat dilakukan secara sah.
5. **Super Admin** — tambahkan Subscription Plans, Subscription Management, Billing & Invoices, Platform Revenue, Subscription Analytics, dan Feature Entitlements setelah data sumber sah tersedia. Revenue harus direkonsiliasi dari pembayaran subscription yang sukses, terpisah dari pembayaran POS dan order visitor.
6. **QA dan operasi** — uji lifecycle, webhook, retry/race, invoice immutable, privilege, data minimization, laporan, rekonsiliasi, dan rollback. Backfill tidak boleh menganggap paket hardcoded sebagai subscription historis.

### Persetujuan yang dibutuhkan sebelum implementasi

- Kebijakan komersial dan harga final, entitas yang berlangganan, pajak, trial, masa aktif, pembatalan, renewal, tunggakan, refund, dan revenue recognition.
- Pilihan provider, credential/operational ownership, webhook, settlement, biaya provider, dan rekonsiliasi.
- Rancangan migration lengkap dan strategi kompatibilitas/backfill. Tidak ada data paket hardcoded yang otomatis dipromosikan menjadi langganan aktif.
- Aturan entitlement per paket, enforcement backend, masa tenggang, dan perilaku gerai ketika subscription expired.
- Kebijakan invoice, nomor invoice, pajak, retensi, serta akses dan audit administratif.
