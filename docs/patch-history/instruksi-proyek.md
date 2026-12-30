# adena

POS dan operasi toko PHP dengan POS Electron/SQLite dan Android. Checkout utama `D:\Github\adena`.

## Titik masuk

`pos/`, `admin/`, `core/`, `api/backoffice/`, `api/sync/`, `db/`, `updates/`, `AndroidPOS/`, `pos-desktop/`.

## Instruksi patch dan verifikasi

`php tests/revenue_periods.php`; lint PHP yang berubah. Rekonsiliasi periode WIB, `main_total_v1`, data offline, pembayaran/stok, gambar katalog, status API dan watermark menggunakan fixture. Baca riwayat Patch 01–03 jika relevan. Build desktop di `pos-desktop/` sesuai `package.json`; petunjuk Android di `AndroidPOS/`.

Baca [panduan planning](panduan-planning.md), [inventaris checkout](inventaris.md), dan [indeks riwayat](README.md). Lihat juga [peta integrasi](integrasi.md).
