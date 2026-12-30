# Pembayaran Guide Adena Belitung dan rekap Backoffice

## Baseline

- Adena checkout utama, main 0625059. Direktori riwayat sudah untracked sebelum patch.
- Backoffice checkout utama, main 2b2e823. Direktori docs sudah untracked sebelum patch.
- Riwayat integrasi, laporan historis Patch 03A hotfix dan paket Patch 03E ditelusuri. Rekap tetap menggunakan kontrak finansial yang sudah berjalan. Repo Adena Bangka tidak diubah.

## Alur dan kontrak

- Menu Keuangan → Pembayaran Guide tersedia pada host aplikasi adena.co.id atau www.adena.co.id untuk Manajer Toko (manager_cabang), Admin Toko dan Owner. GET dan POST memakai pemeriksaan akses yang sama, dan POST memeriksa CSRF. Hak akses halaman keuangan lain tetap mengikuti aturan lama.
- Input nama dan dropdown menggunakan 32ch, dengan batas ruang tersedia pada layar sempit. Halaman menggunakan stylesheet dan warna tema Adena. Saran mengambil guide aktif. Penyimpanan mencari nama yang sudah ada dengan mengabaikan kapitalisasi dan spasi berulang, termasuk data lama.
- Pencatatan baru menggunakan satu transaksi DB untuk nama guide dan pengeluaran nonstok berstatus paid, kategori GUIDE_PAYMENT. UUID formulir mencegah pengeluaran ganda saat pengiriman ulang. Timestamp pencatatan menggunakan Asia/Jakarta. Pengeluaran ikut masuk melalui expense_total yang sudah dipakai di Ringkasan, Laba Rugi dan Arus Kas.
- Adena menambah GET api/backoffice/expenses_list.php dengan scope financial.read. Parameter start_date dan end_date adalah tanggal inklusif. Hasil berupa data.system dan data.rows dengan type guide untuk kategori Pembayaran Guide, serta kategori, penerima, nomor transaksi, tanggal, status, nominal, metode, referensi dan catatan. Kontrak financial_summary.php tetap kompatibel.
- Pengeluaran Toko Backoffice menyediakan Semua Toko, cabang berdasarkan koneksi Adena aktif dan filter Pembayaran Guide. Ringkasan memakai pengeluaran approved/paid, sedangkan tabel dapat menampilkan status lain. Koneksi yang tidak mengembalikan daftar pengeluaran ditandai di UI dan data cabang lain tetap tampil. Saat Bangka mendukung kontrak daftar pengeluaran, koneksi aktifnya dapat menggunakan filter yang sama.

## Verifikasi

- Lint PHP seluruh file terdampak, node --check untuk autocomplete, pemeriksaan sintaks JavaScript detail Backoffice, dan git diff --check lulus.
- Regresi php tests/revenue_periods.php di Adena dan php tests/adena_pgk_sales_reader.php di Backoffice lulus.
- Fixture MariaDB terisolasi dengan skema keuangan Adena menguji akses per peran dan host, nama lama dengan perbedaan spasi dan kapitalisasi, nama baru, pengiriman ulang UUID, total pengeluaran, rollback nama baru ketika insert pengeluaran gagal, dan detail endpoint di batas bulan. Pairing endpoint pada fixture menggunakan stub untuk memeriksa scope.
- Fixture koneksi Backoffice mencakup Semua Toko, pilihan cabang, filter Guide, status draft di luar total, dan sumber yang belum tersedia. Fixture JavaScript mencakup saran, pilihan dan pesan untuk nama baru.
- Tampilan di browser target dan pairing antar deployment belum diverifikasi. Belum diterapkan ke produksi.

## Rilis dan rollback

Rilis Adena lebih dulu. Gunakan skema keuangan db/20260711_001_kpi_finance_sync.sql yang sudah menjadi prasyarat modul. Kategori dibuat saat pencatatan pertama. Pastikan konfigurasi base URL Adena menunjuk ke host Belitung dan koneksi Backoffice memiliki scope financial.read. Setelah itu rilis Backoffice. Untuk rollback kode, kembalikan Backoffice lebih dahulu dan Adena setelahnya. Pertahankan transaksi pengeluaran yang sudah tercatat untuk rekonsiliasi.
