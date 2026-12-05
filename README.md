# Warung Kopi Luhur — POS, KDS, Inventory & Owner Hub

Sistem Kasir (POS), Kitchen Display System (KDS), Manajemen HPP/Resep, dan Laporan Keuangan Laba Rugi (*Owner Hub*) berbasis web untuk **Warung Kopi Luhur**, dengan sinkronisasi multi-perangkat melalui `api.php` (`wkl_data/*.json`) dan cache lokal (`localStorage`).

---

## 🏗️ Arsitektur & Sinkronisasi
- **Frontend Single-File App**: `index.html` (dicerminkan ke `warung-kopi-luhur-pos.html`), responsif untuk **Desktop**, **Tablet**, dan **HP Portrait (Android & iPhone)**.
- **Backend Flat-File JSON API**: `api.php` menyimpan koleksi data ke folder `wkl_data/` (`orders`, `openTabs`, `pendingQris`, `products`, `materials`, `packaging`, `hppTemplates`, `categories`, `expenses`, `customers`, `promos`, `users`, `tables`, `attendance`, `ingredients`).
- **Keandalan Sync Multi-Perangkat**:
  - `api.php` menggabungkan (*merge*) data `orders` berdasarkan `order.id` agar status KDS dari Stasiun Barista/Kitchen tidak menimpa transaksi baru dari Kasir.
  - `syncToServer()` otomatis menyesuaikan `keepalive` untuk payload besar (`> 50 KB`) agar sinkronisasi transaksi dan katalog tetap terkirim penuh.
  - `.htaccess` di server menerapkan `Cache-Control: no-cache, no-store, must-revalidate` untuk file `.html`.

---

## ✨ Fitur Utama per Modul

### 1. Kasir POS (`#view-cashier`)
- **Channel Penjualan**: `Dine In`, `Takeaway`, `GoFood (+20%)`, `Grab (+20%)`, `Shopee (+20%)`.
- **Panel Keranjang & Billing**: pilih meja cepat, kolapsibel **Member / WA** (Loyalty 10 Stamp), pemilihan promo/diskon, kalkulasi otomatis Biaya Layanan (`Rp 1.000/trx`), PPN, **Open Bill / Open Tab**, dan **Split Bill (Tunai + QRIS)**.
- **Pengeluaran Kasir**: input pengeluaran langsung dari menu Kasir (`Jumlah`, `Item`, `Harga`) yang otomatis tercatat sebagai beban harian di Owner Hub.
- **Riwayat Transaksi**: filter periode (`Hari ini`, `14 hari terakhir`, `30 hari`, `Bulan ini`, `Bulan lalu`, `Custom`), filter metode bayar (`Semua`, `Tunai`, `QRIS`, `EDC`, `Split Bill`), pencarian struk/pelanggan, cetak ulang struk, dan ekspor CSV.
- **Printer Termal & Cash Drawer**: dukungan Web Bluetooth printer termal dan sinyal pembuka laci kasir.

### 2. Stasiun Barista & Stasiun Kitchen KDS (`#view-kds-barista`, `#view-kds-kitchen`)
- Tampilan antrean pesanan real-time terpisah untuk **Stasiun Barista** (minuman kopi, manual brew, non-kopi) dan **Stasiun Kitchen** (Cuanki & makanan).
- Status item (`QUEUED` → `COOKING` → `DONE`) tersimpan ke `localStorage` dan disinkronkan ke `api.php`.

### 3. Manajemen Katalog, Resep & HPP (`#view-menu-mgmt` — Supervisor & Superadmin)
- **Kelola Menu & Varian**: tambah menu baru (`#addMenuModal`), edit menu & BOM (`#editMenuModal`), lihat resep (`#recipeDetailModal`), serta toggle status ketersediaan stok (`● Tersedia` / `⛔ Habis`).
- **Master Data Bahan Baku & Harga Modal (HPP)**: daftar bahan baku beserta pop-up edit (`#editMasterMatModal`) yang otomatis memperbarui kalkulasi HPP resep.
- **Master Kemasan (`#masterPackagingModal`)**: CRUD biaya kemasan takeaway dan checklist kemasan pada form Tambah/Edit Menu.
- **Kelola & Edit Kategori** serta **Template HPP** yang dapat diedit dan disimpan.

### 4. Owner Hub & Laporan Keuangan (`#view-owner`)
- **Filter Periode Global**: `Harian`, `Mingguan`, `Bulanan`, dan `Custom (Rentang Tanggal)` di bagian atas Owner Hub yang mengontrol seluruh KPI, grafik, ringkasan, dan tabel Laba Rugi.
- **KPI & Grafik Reporting**:
  - KPI: Total Omzet Penjualan, Total HPP (COGS), Laba Kotor, Pengeluaran Harian (OPEX), Biaya Layanan, **Total Diskon / Promo**, dan Laba Bersih.
  - **Produk Terlaris (Top 6)**, **Grafik Batang Keuntungan & Arus Kas** + **Donut Chart Net Margin**, **Ringkasan Laba Rugi**, **Arus Kas (Cash Flow)**, dan **Tren Laba Bersih 7 Hari Terakhir**.
- **Rekap Penjualan per Kategori & Menu**: filter rentang tanggal, kategori, urutan (terlaris/omzet/HPP/laba), serta keterangan **Tagihan Bersih** & **Total Diskon**.
- **Pengeluaran & Rekonsiliasi Kas**:
  - Input pengeluaran dengan dukungan **tanggal mundur (*back-date*)**.
  - Filter tanggal **Daftar Pengeluaran** (`Hari Ini`, `7 Hari`, `Semua`, atau rentang `Dari – Sampai`).
  - Aksi khusus **Superadmin**: **Edit** (`#editExpenseModal`), **Cancel / Aktifkan kembali** (pengeluaran dibatalkan dikecualikan dari Laba Rugi & kas), dan **Hapus** permanen.

### 5. Modul Pendukung & Otorisasi (RBAC)
- **Role-Based Access Control (`#view-users`)**: dukungan multi-role (`SUPERADMIN`, `OWNER`, `MANAGER`/Supervisor, `CASHIER`, `BARISTA`, `KITCHEN`) dengan login Username/Email + Password serta otorisasi PIN.
- **Pelanggan & Loyalty (`#view-customer`)**, **Stok Bahan (`#view-inventory`)**, **Master Promo (`#view-promo-mgmt`)**, **WhatsApp CRM (`#view-whatsapp`)**, dan tombol **Panduan Cara Pakai (FAQ)** di topbar.

---

## 📁 Daftar File Utama & Dokumentasi
| File | Keterangan |
| :--- | :--- |
| `index.html` | Aplikasi utama POS, KDS, Inventory, Menu Management, & Owner Hub |
| `warung-kopi-luhur-pos.html` | Salinan identik `index.html` |
| `api.php` | Backend API JSON flat-file (`load_all`, `save`, `ping`) dengan merge `orders` |
| `FAQ_Cara_Pakai_POS_CRM.md` / `.pdf` | Panduan operasional & FAQ cara pakai sistem |
| `Daftar_User_Akses_Role_POS_CRM.md` / `.pdf` | Daftar hak akses per role |
| `Rumus_Laporan_Laba_Rugi_Warung_Kopi_Luhur.pdf` | Dokumentasi rumus perhitungan Laba Rugi, OPEX, dan Arus Kas |

---

## 🌐 Deployment
- Repository: `origin/main` (`github.com:chandramawadana/Coffe-Shop-POS-and-CRM.git`)
- Produksi: `https://warungkopiluhur.xyz/` (`public_html/` via FTP/cPanel)
