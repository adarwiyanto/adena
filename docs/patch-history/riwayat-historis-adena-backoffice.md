# Riwayat patch

## Cara memakai riwayat

Path arsip pada daftar di bawah relatif terhadap D:/Github. Dokumen sumber masih berada di folder arsip workspace.

Bandingkan baseline SHA setiap laporan dengan [snapshot workspace](snapshot-workspace.md). Gunakan arsip untuk menelusuri keputusan, hasil uji, dan artefak. Simpan checkpoint patch baru di direktori ini dan tambahkan tautan di bagian bawah.

## Checkpoint yang relevan untuk planning

| Lingkup | Kondisi menurut dokumen historis | Implikasi |
| --- | --- | --- |
| Patch 01 dan 02 | Ada laporan implementasi, benchmark, migrasi dan deployment. Checklist 02 mencatat HOLD production saat ditulis. | Cek status rilis dan baseline efektif untuk patch baru. |
| Patch 03A audit finansial | BLOCKED pada checkpoint terakhir di progress. Simulasi lokal mencatat isu revisi, nominal retur, restock dan kelengkapan tender. | Baca laporan simulasi dan decision register sebelum merancang perbaikan. Konfirmasi ulang temuan pada baseline target. |
| Patch 03A-HOTFIX-01 | PASS pada jalur payroll aktif dalam fixture historis. Tes workbook legacy diterima sebagai non-blocking untuk checkpoint itu. | Periksa keberadaan perubahan pada HEAD/diff terbaru dan ulangi skenario yang relevan. |
| Patch 03B–FINAL | PENDING dalam laporan progress historis; keputusan R01–R12 juga masih PENDING pada checkpoint itu. | Gunakan instruksi tahap dan keputusan terbaru saat diminta mengerjakan Patch 03. |

Laporan 03 mencatat baseline Backoffice f730065. Checkout utama pada snapshot akhir berada di 2b2e823 dengan working tree bersih. Perubahan pembacaan transaksi AdenaPGK yang terlihat pada diff awal sudah tercatat di commit itu. Status hotfix atau rilis pada checkout sekarang perlu verifikasi tersendiri.

## progress patch

- `progress patch/ADENA_02B_MIGRATION.zip`
- `progress patch/ADENA_ENGINE_PORTABILITY.md` — Portabilitas engine laporan Adena
- `progress patch/ADENA_PATCH_01_REVENUE_PERIODS.patch`
- `progress patch/AUDIT_ADENA_BACKOFFICE.md` — Audit Adena dan Backoffice
- `progress patch/AUDIT_ADENA_REVENUE_RECONCILIATION.md` — Adena — Audit rekonsiliasi omset dan pembayaran
- `progress patch/AUDIT_PRODUCT_IMAGE_ENGINE.md` — Audit performa gambar produk Adena
- `progress patch/Backoffice - Penjualan Adena Bangka.md` — Patch Backoffice — Penjualan Adena Bangka
- `progress patch/BACKOFFICE_PATCH_01_REVENUE_PERIODS.patch`
- `progress patch/BACKOFFICE_PATCH_03A_HOTFIX_01.patch`
- `progress patch/PATCH_01_IMPLEMENTATION_REPORT.md` — Patch 01 Pemulihan Engine Omset
- `progress patch/PATCH_02_BENCHMARK_REPORT.md` — Benchmark kumulatif Patch 02
- `progress patch/PATCH_02_DEPLOYMENT_CHECKLIST.md` — Checklist deployment Patch 02
- `progress patch/PATCH_02_IMPLEMENTATION_REPORT.md` — Audit kumulatif Patch 02
- `progress patch/PATCH_02_MIGRATION_GUIDE.md` — Panduan migrasi Patch 02
- `progress patch/PATCH_02_PROGRESS.md` — Progress Patch 02
- `progress patch/PATCH_02A_REPORT.md` — Patch 02A — Database dan SQL
- `progress patch/PATCH_02B_REPORT.md` — Patch 02B — Dashboard, API dan cache
- `progress patch/PATCH_02C_REPORT.md` — Patch 02C — Endpoint dan watermark
- `progress patch/PATCH_02D_REPORT.md` — Patch 02D — Regression & Portability
- `progress patch/PATCH_02E_BACKFILL_DEPLOYMENT.md` — Prosedur deployment dan backfill gambar 02E
- `progress patch/PATCH_02E_REPORT.md` — PATCH 02E — Optimasi gambar dan katalog Adena
- `progress patch/PATCH_03_DECISION_REGISTER.md` — Decision register 03A — usulan untuk persetujuan
- `progress patch/PATCH_03_FINAL.md` — PATCH 03 — FINAL — Audit & Release Readiness
- `progress patch/PATCH_03_MASTER_PLAN.md` — PATCH 03 — MASTER PLAN
- `progress patch/PATCH_03_PROGRESS.md` — Progres Patch 03
- `progress patch/PATCH_03_RECONCILIATION_BASELINE.md` — Rekonsiliasi historis main_total_v1
- `progress patch/PATCH_03A_HOTFIX_01_DEPLOYMENT_CHECKLIST.md` — PATCH 03A-HOTFIX-01 — Checklist deployment
- `progress patch/PATCH_03A_HOTFIX_01_REGRESSION_REPORT.md` — PATCH 03A-HOTFIX-01 — Regresi
- `progress patch/PATCH_03A_HOTFIX_01_REPORT.md` — PATCH 03A-HOTFIX-01 — Pemulihan payroll Belitung
- `progress patch/PATCH_03A_REPORT.md` — PATCH 03A — BLOCKED pada verifikasi prasyarat
- `progress patch/PATCH_03A_SIMULASI_LOKAL.md` — Simulasi lokal audit 03A
- `progress patch/PATCH_03A.md` — PATCH 03A — Financial & Transaction Audit — READ ONLY
- `progress patch/PATCH_03B.md` — PATCH 03B — Canonical Revenue Engine & Discount
- `progress patch/PATCH_03C.md` — PATCH 03C — Return, Void & Revision Integrity
- `progress patch/PATCH_03D.md` — PATCH 03D — Transaction Integrity & POS Sync
- `progress patch/PATCH_03E.md` — PATCH 03E — Backoffice, Finance & Payroll Integration
- `progress patch/PATCH_03F.md` — PATCH 03F — Regression, Performance & Portability

## PATCH_03_CODEX_PACKAGE

Delapan instruksi tahap Patch 03. Bandingkan dengan salinan di progress patch bila memakai instruksi lama.

- `PATCH_03_CODEX_PACKAGE/PATCH_03_FINAL.md` — PATCH 03 — FINAL — Audit & Release Readiness (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03_MASTER_PLAN.md` — PATCH 03 — MASTER PLAN (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03A.md` — PATCH 03A — Financial & Transaction Audit — READ ONLY (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03B.md` — PATCH 03B — Canonical Revenue Engine & Discount (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03C.md` — PATCH 03C — Return, Void & Revision Integrity (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03D.md` — PATCH 03D — Transaction Integrity & POS Sync (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03E.md` — PATCH 03E — Backoffice, Finance & Payroll Integration (identik dengan salinan progress patch)
- `PATCH_03_CODEX_PACKAGE/PATCH_03F.md` — PATCH 03F — Regression, Performance & Portability (identik dengan salinan progress patch)

## Github

- `Github/Adena_DICOM_Viewer_v2.8.0_Windows_x64.zip`
- `Github/ADENA_PATCH_02_PERFORMANCE.patch`
- Artefak dump SQL historis di folder Github. Akses sesuai kebutuhan fixture.
- `Github/BACKOFFICE_PATCH_02_PERFORMANCE.patch`

## Laporan baru

Tambahkan tautan laporan patch baru di sini.


