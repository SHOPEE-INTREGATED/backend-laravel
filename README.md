<div align="center">
  <br />
  <h1>🛒 Gesi Fresh Shopee — Backend API</h1>
  <p><strong>RESTful API Manajemen Toko Shopee, Kalkulator HPP Adaptif, Sinkronisasi Pesanan & Analitik Penjualan</strong></p>
  <p><em>Dibangun dengan Laravel 13, PHP 8.4, Laravel Sanctum, PostgreSQL 16, Queue Worker, Scheduler, dan Integrasi Shopee Open Platform v2.</em></p>

  <p>
    <a href="https://laravel.com"><img src="https://img.shields.io/badge/Framework-Laravel%2013-FF2D20?style=flat-square&logo=laravel" alt="Laravel 13" /></a>
    <a href="https://www.php.net"><img src="https://img.shields.io/badge/Language-PHP%208.4-777BB4?style=flat-square&logo=php" alt="PHP 8.4" /></a>
    <a href="https://laravel.com/docs/sanctum"><img src="https://img.shields.io/badge/Auth-Laravel%20Sanctum-F58220?style=flat-square&logo=laravel" alt="Sanctum" /></a>
    <a href="https://www.postgresql.org"><img src="https://img.shields.io/badge/Database-PostgreSQL%2016-336791?style=flat-square&logo=postgresql" alt="PostgreSQL 16" /></a>
    <a href="https://github.com/SHOPEE-INTREGATED/backend-laravel/actions"><img src="https://img.shields.io/github/actions/workflow/status/SHOPEE-INTREGATED/backend-laravel/ci.yml?branch=main&style=flat-square&logo=github-actions&label=CI" alt="CI Status" /></a>
    <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square" alt="MIT License" /></a>
  </p>
  <br />
</div>

> Repositori Frontend: [**`SHOPEE-INTREGATED/frontend-reactts-user`**](https://github.com/SHOPEE-INTREGATED/frontend-reactts-user) | Profil Organisasi: [**`SHOPEE-INTREGATED`**](https://github.com/SHOPEE-INTREGATED)

---

## ⚡ Ringkasan Proyek

**Gesi Fresh Shopee Backend API** adalah engine backend single-tenant untuk operasional toko Shopee yang mengintegrasikan **Shopee Open Platform API v2**, perhitungan **HPP & harga jual adaptif**, serta pelacakan profitabilitas aktual per pesanan:

* 🔐 **Single-Tenant Owner Security & Sanctum Auth**: Aktivasi pemilik toko satu kali (`POST /api/setup/owner`) yang otomatis terkunci di produksi, rate-limiting login, reset kata sandi berbasis notifikasi email, serta CLI recovery `php artisan app:reset-admin`.
* 🛍️ **Integrasi Shopee Open Platform v2**: Otorisasi OAuth 2.0 (`state` tervalidasi sesi), penandatanganan request HMAC-SHA256 (`ShopeeSignature`), dan pembaruan token otomatis terjadwal (`RefreshShopeeTokenJob`).
* 🔔 **Webhook Real-Time Terverifikasi**: Endpoint `POST /api/webhooks/shopee` memvalidasi HMAC-SHA256 raw payload (`Authorization` header), mencatat `WebhookEvent`, dan memproses pembaruan status/tracking secara asinkron via `ProcessShopeeWebhookJob`.
* 🧮 **Kalkulator HPP & Harga Jual Adaptif**: Menghitung *Break-Even Price*, rekomendasi harga jual (pembulatan Rp 100), simulasi escrow bersih, margin, dan markup HPP terhadap persentase komisi, biaya layanan, transaksi, ads buffer, serta biaya tetap per pesanan (`PricingRecommenderService`).
* 📉 **Detektor Pergeseran Biaya (*Fee Drift Detector*)**: Membandingkan potongan aktual dari `OrderFinancial` dengan konfigurasi skema biaya aktif (`ShopFeeConfig`) untuk mendeteksi selisih tarif Shopee secara otomatis (`FeeDriftDetectorService`).
* 📦 **Sinkronisasi Produk, Pesanan & Resi PDF**: Sinkronisasi berkala produk & pesanan (`SyncShopeeProductsJob`, `SyncShopeeOrdersJob`), pembaruan stok/harga dua arah ke Shopee, pengajuan pengiriman (`ship_order`), serta cetak label/resi PDF (`shipping-label`).
* 📊 **Analitik Penjualan Berbasis WIB (`Asia/Jakarta`)**: Ringkasan KPI harian/mingguan/bulanan, tren penjualan, strategi SKU, dan pencatatan biaya operasional (`OperationalExpense`).

---

## 🏗️ Arsitektur Sistem & Alur Integrasi

```mermaid
flowchart LR
    subgraph Client [Frontend SPA]
        React[frontend-reactts-user<br/>Vite + React 19]
    end

    subgraph Backend [backend-laravel]
        API[REST API Controllers<br/>Sanctum Auth + Rate Limit]
        Services[Domain Services<br/>ShopeeClient • ShopeeSyncService<br/>PricingRecommender • FeeDriftDetector]
        Queue[Queue Worker & Scheduler<br/>RefreshToken • SyncOrders • SyncProducts]
    end

    subgraph DataAndExternal [Storage & Shopee API]
        PG[(PostgreSQL 16)]
        Shopee[Shopee Open Platform v2<br/>OAuth • Product • Order • Logistics • Webhook]
    end

    React -->|HTTPS JSON / Bearer & Cookie| API
    API --> Services
    Services --> PG
    Services <-->|HMAC-SHA256 Signed HTTP| Shopee
    Shopee -->|POST /api/webhooks/shopee| API
    API -->|Dispatch Jobs| Queue
    Queue --> Services
```

---

## 🔌 Daftar Endpoint API Utama

| Kategori | Method & Endpoint | Keterangan |
| :--- | :--- | :--- |
| **Auth & Setup** | `GET /api/setup/status`, `POST /api/setup/owner` | Cek status instalasi & aktivasi pemilik awal |
| | `POST /api/login`, `POST /api/logout`, `GET /api/user` | Autentikasi Laravel Sanctum & profil pemilik |
| | `PATCH /api/user/credentials`, `POST /api/forgot-password`, `POST /api/reset-password` | Pembaruan kredensial & reset kata sandi |
| **Shopee OAuth & Logo** | `GET /api/shopee/auth-url`, `GET /api/shopee/callback` | Alur otorisasi OAuth 2.0 Shopee Partner |
| | `GET /api/shopee/status`, `POST /api/shopee/refresh-token` | Status koneksi, riwayat sync/webhook, & refresh token |
| | `GET /api/brand-preview`, `GET/POST/DELETE /api/shopee/logo` | Sinkronisasi logo toko Shopee & override logo kustom |
| **Webhook** | `POST /api/webhooks/shopee` | Penerima push event Shopee (verifikasi HMAC-SHA256) |
| **Dashboard & Analitik** | `GET /api/dashboard` | KPI hari/minggu/bulan, tren penjualan, & alert |
| | `GET /api/analytics/strategy` | Analitik strategi & profitabilitas per SKU |
| | `GET/POST /api/expenses`, `DELETE /api/expenses/{expense}` | Pencatatan beban operasional toko |
| **Produk & HPP** | `GET /api/products`, `POST /api/products/sync` | Daftar produk/varian & sinkronisasi katalog Shopee |
| | `PATCH /api/variants/{variant}/hpp\|stock\|price\|fee-schema\|pricing` | Pembaruan HPP, stok, harga, dan skema biaya varian |
| **Kalkulator & Biaya** | `GET /api/pricing-calculator`, `POST /api/pricing-calculator/calculate` | Simulasi & rekomendasi harga jual adaptif |
| | `GET/POST /api/fee-configs`, `PUT /api/fee-configs/{feeConfig}` | Pengaturan tarif komisi, layanan, transaksi, & program |
| | `POST /api/fee-configs/detect-drift`, `POST /api/fee-drift-alerts/{alert}/apply\|dismiss` | Deteksi & penerapan penyesuaian selisih biaya Shopee |
| **Pesanan & Logistik** | `GET /api/orders`, `POST /api/orders/sync`, `GET /api/orders/{order}` | Daftar, sinkronisasi, & detail pesanan + escrow |
| | `PATCH /api/orders/{order}/internal-status`, `POST /api/orders/{order}/ship`, `GET /api/orders/{order}/shipping-label` | Status internal, atur pengiriman Shopee, & unduh resi PDF |

---

## 🚀 Panduan Instalasi Lokal (Quick Start)

### 1. Kebutuhan Sistem
* **PHP 8.3 / 8.4+** dengan ekstensi `pdo_pgsql`, `pdo_sqlite`, `mbstring`, `openssl`, `curl`, `xml`, `zip`
* **Composer 2.x**
* **Docker Desktop** (untuk container PostgreSQL 16) atau PostgreSQL 16 lokal

### 2. Langkah Menjalankan
```powershell
# 1. Clone repositori & masuk ke direktori backend
git clone https://github.com/SHOPEE-INTREGATED/backend-laravel.git
cd backend-laravel

# 2. Pasang dependensi PHP
composer install

# 3. Salin konfigurasi environment & buat APP_KEY
copy .env.example .env
php artisan key:generate

# 4. Isi DB_PASSWORD (serta SHOPEE_PARTNER_ID & SHOPEE_PARTNER_KEY bila ada) di file .env
#    Lalu nyalakan PostgreSQL 16 pada port host 5433:
docker compose up -d

# 5. Jalankan migrasi & seeder database
php artisan migrate --seed

# 6. Jalankan server API lokal
php artisan serve --port=8000
```

### 3. Queue Worker & Scheduler (Terminal Terpisah)
Untuk memproses antrean webhook, pembaruan token setiap 3 jam, serta sinkronisasi produk/pesanan setiap jam:
```powershell
php artisan queue:work
php artisan schedule:work
```

### 4. Pengujian Webhook Lokal (Opsional dengan ngrok)
```powershell
ngrok http 8000
```
Atur `SHOPEE_WEBHOOK_URL=https://<domain-ngrok>/api/webhooks/shopee` pada `.env` agar verifikasi signature webhook menggunakan URL publik yang sama dengan yang terdaftar di Shopee Open Platform Console.

---

## 🧪 Pengujian Otomatis

Suite pengujian PHPUnit mencakup pengujian unit tanda tangan HMAC-SHA256 & kalkulator harga (`Unit`) serta pengujian keamanan otorisasi pemilik, webhook, sinkronisasi, analitik WIB, dan skema biaya (`Feature`) menggunakan SQLite `:memory:` sesuai konfigurasi `phpunit.xml`:

```bash
php artisan test
```

---

## 📁 Struktur Direktori

```text
backend-laravel/
├── .github/workflows/
│   └── ci.yml                 # GitHub Actions CI (Composer + PHPUnit)
├── app/
│   ├── Console/Commands/      # Perintah Artisan (app:reset-admin)
│   ├── Http/Controllers/Api/  # Controller REST API & Webhook Shopee
│   ├── Jobs/                  # Queue jobs (RefreshToken, SyncOrders, SyncProducts, Webhook)
│   ├── Models/                # Model Eloquent (ShopeeShop, Product, Order, OrderFinancial, dll.)
│   ├── Notifications/         # Notifikasi reset kata sandi pemilik
│   ├── Services/
│   │   ├── Analytics/         # PricingRecommender, FeeDriftDetector, SalesAnalytics
│   │   └── Shopee/            # ShopeeClient, ShopeeSignature, ShopeeSyncService, ActiveShopResolver
│   └── Support/               # Paginator & generator PDF label pengiriman lokal
├── config/                    # Konfigurasi Laravel, Sanctum, CORS, & Shopee Open Platform
├── database/
│   ├── migrations/            # Skema relasional PostgreSQL / SQLite
│   └── seeders/               # DatabaseSeeder
├── routes/
│   ├── api.php                # Endpoint REST API v1 (/api/*)
│   ├── console.php            # Jadwal refresh token & sinkronisasi berkala
│   └── web.php                # Rute OAuth Shopee (/api/shopee/auth-url & callback)
├── tests/
│   ├── Feature/               # OwnerAuthSecurityTest & ShopeeDashboardApiTest
│   ├── Fixtures/              # ShopeeTestDataSeeder untuk pengujian
│   └── Unit/                  # PricingAndSignatureTest
├── .env.example               # Template variabel environment
└── docker-compose.yml         # PostgreSQL 16 (port 5433) untuk development lokal
```

---

## 📄 Lisensi

Didistribusikan di bawah lisensi MIT. Lihat file [LICENSE](LICENSE) untuk informasi selengkapnya.
