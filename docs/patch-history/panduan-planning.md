# Panduan planning patch

1. Tentukan proyek dan gejala yang diminta. Baca instruksi proyek, instruksi repo yang berlaku, serta laporan dan keputusan terkait. Cocokkan target dengan checkout pada snapshot.
2. Catat HEAD, branch, upstream yang relevan, perubahan staged/unstaged/untracked, baseline efektif, dan sumber fixture. Periksa apakah perubahan pengguna beririsan. Gunakan SHA untuk membedakan klaim histori dari bukti sekarang.
3. Telusuri titik masuk sampai penyimpanan dan konsumen. Petakan perubahan kontrak, kompatibilitas versi, data lama, kegagalan parsial dan retry. Untuk patch lintas repo, tetapkan urutan rilis dan skenario versi campuran.
4. Ambil keputusan bisnis dari sumber yang berlaku untuk patch. Tulis ketidakpastian yang memengaruhi hasil, terutama definisi omset, pembayaran, stok, dan finalisasi payroll. Gunakan data sintetis atau fixture terisolasi untuk pengujian.
5. Buat folder `docs/patch-history/<id-patch>/` dan pakai [template](TEMPLATE.md). Catat rencana, hasil aktual per repo, bukti dan keterbatasan. Tambahkan satu tautan ke laporan itu pada [indeks riwayat](README.md). Perbarui instruksi proyek hanya jika ada pengetahuan yang berlaku untuk patch berikutnya.

Laporkan status implementasi, hasil verifikasi, dan status rilis secara terpisah. Simpan nama file atau referensi fixture yang aman tanpa isi konfigurasi privat, token, foto, lokasi individu, catatan pasien, detail penggajian individu, atau dump.
