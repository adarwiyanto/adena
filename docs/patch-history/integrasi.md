# Peta integrasi

| Jalur | Sumber dan konsumen yang perlu diperiksa | Regresi prioritas |
| --- | --- | --- |
| Adena → Backoffice | `adena/api/backoffice/` → `backoffice/core/ApiClient.php`, ringkasan, Finance, payroll | Scope, enam periode WIB untuk jalur Patch 01–03, paginasi, status data, watermark, snapshot |
| POS Electron/Android → server masing-masing | Adena dan AdenaPGK `api/sync/`, Dapur `api/pos/`, HOPe `api/pos_android.php` | Offline/reconnect, retry, versi payload, waktu transaksi, stok, reopen aplikasi |