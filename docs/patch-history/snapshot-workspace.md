# Snapshot workspace

Diambil 2026-12-29 06.01 +07:00. Upstream mengacu pada ref lokal yang tersedia. Status remote live dan deployment tidak diperiksa.

## Checkout utama saat audit

| Proyek | HEAD | Status Git dan inventaris |
| --- | --- | --- |
| absen | ae54fa0 | main...origin/main [behind 5]; 2 entri perubahan lokal; 7 path tracked |
| adena | 0625059 | main...origin/main; 0 entri perubahan lokal; 354 path tracked |
| adenapgk | ef97ead | main...origin/main; 0 entri perubahan lokal; 329 path tracked |
| AMS | a67d030 | main...origin/main; 0 entri perubahan lokal; 168 path tracked |
| backoffice | 2b2e823 | main...origin/main; 0 entri perubahan lokal; 163 path tracked |
| dapur | 51c1c57 | main...origin/main; 0 entri perubahan lokal; 100 path tracked |
| DicomViewer | cee3135 | main...origin/main; 0 entri perubahan lokal; 44 path tracked |
| easypad | b86567c | main...origin/main; 0 entri perubahan lokal; 20 path tracked |
| HOPe | 58e6a03 | main...origin/main; 0 entri perubahan lokal; 182 path tracked |
| PACS | 506f344 | main...origin/main; 0 entri perubahan lokal; 1 path tracked |

## Salinan tambahan

Gunakan sebagai referensi historis. Pastikan target eksplisit sebelum mempertimbangkan perubahan pada salinan ini.

| Path | HEAD | Status Git dan inventaris |
| --- | --- | --- |
| Github/absen | ae54fa0 | main...origin/main [behind 5]; 2 entri perubahan lokal; 7 path tracked |
| Github/adena | — | Metadata .git ditemukan; Git gagal mengenali checkout |
| Backup folder lama/backoffice_1 | 1ffd7d2 | main...origin/main [behind 20]; 14 entri perubahan lokal; 152 path tracked |
| Backup folder lama/dapur_1 | cdda6d6 | main...origin/main [behind 14]; 30 entri perubahan lokal; 78 path tracked |
| Backup folder lama/HOPe_1 | caa671a | fix/hope-dapur-receipts-layout-20261218; 0 entri perubahan lokal; 130 path tracked |

## Catatan baseline untuk patch berikutnya

- Absen utama dan salinan Github/absen sama-sama punya perubahan lokal di app.js dan index.html. Ref lokal origin/main berada lima commit di depan. Periksa diff terhadap upstream sebelum menyusun patch yang menyentuh sesi atau UI event.
- Backoffice berpindah dari 57e5b50 dengan perubahan lokal pembacaan transaksi PGK ke 2b2e823 dengan working tree bersih selama audit. Inventaris mencatat kondisi pada saat snapshot akhir.
- Salinan Github/adena memiliki direktori .git, tetapi perintah Git tidak dapat mengenalinya. Gunakan checkout utama adena untuk baseline yang terverifikasi.

## Cakupan dan batas

- Inventaris mencatat path tracked dan perubahan lokal melalui Git. Analisis isi berfokus pada dokumentasi, entry point, kontrak integrasi, perubahan lokal yang relevan, suite tes, dan laporan patch. Ini bukan audit isi setiap file.
- Dependensi, build, metadata Git, konfigurasi privat, folder data runtime, arsip dan dump diperhitungkan sebagai artefak atau konteks. Konten sensitif dan biner tidak disalin ke laporan.
- Folder progress patch dan PATCH_03_CODEX_PACKAGE diindeks di riwayat historis. ZIP DicomViewer di root dan salinannya di folder Github diperlakukan sebagai artefak rilis. File SQL dan patch lepas di folder Github diindeks sebagai artefak historis.
- Tes aplikasi tidak dijalankan pada audit dokumentasi ini.

