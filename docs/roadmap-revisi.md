# Roadmap Revisi ERP (dari "Edit ERP.docx")

Prinsip: satu tahap = satu deploy kecil, dites penuh sebelum lanjut. Tahap lebih awal tidak bergantung pada tahap setelahnya.

## Tahap 1 — Form Order baru lebih cepat (frontend + sedikit backend)
- Tambah customer baru langsung dari form order (dialog), otomatis terpilih.
- Tambah kitab baru langsung dari form order (dialog), otomatis masuk baris.
- Harga kitab bisa diedit Owner/Admin di baris order; harga terbaru disimpan ke master produk (konfirmasi: hanya jika diubah).
- Risiko: harga master berubah mempengaruhi order lain -> hanya simpan ke master saat order disimpan, order lama tidak berubah (harga order sudah snapshot).
- Tes: fitur order, validasi role, harga snapshot.

## Tahap 2 — Alur pembayaran disederhanakan
- Hapus pilihan pembayaran di form order; order baru selalu "belum bayar".
- Konfirmasi/verifikasi pembayaran dilakukan setelah invoice terkirim (tombol "Tandai lunas" yang sudah ada).
- Masuk daftar belanja (jika stok gudang kosong) hanya setelah lunas -> ubah titik pemicu.
- Risiko terbesar: logika status/stok/belanja saat ini bergantung `payment_status` saat order dibuat. Tes ulang seluruh alur status.

## Tahap 3 — Kurs
- Hapus kolom/input kurs di form Belanja Mesir (per transaksi).
- Pengaturan kurs baku oleh Owner (sudah ada kurs default; jadikan satu-satunya sumber).
- Risiko: data belanja lama menyimpan kurs per baris -> biarkan, hanya input baru yang memakai kurs baku. Kalkulator untung ikut kurs baku.

## Tahap 4 — Stok ready dari halaman Belanja/Produk
- Tombol tambah stok ready langsung di Belanja Mesir dan di daftar Produk (kitab), dicatat sebagai mutasi stok + audit.
- Tes: mutasi stok, tidak menyentuh stok reservasi order.

## Tahap 5 — Invoice & resi sebagai gambar, kirim WA
- Invoice dan resi dirender jadi gambar (PNG), tombol bagikan ke WhatsApp (wa.me + unduh gambar).
- Resi dibuat/diatur kirim saat Operasional Mesir konfirmasi barang ada (booking tetap menunggu lunas + siap packing; bisa ditambah pemicu konfirmasi Mesir).
- Risiko: rendering gambar di hosting (tanpa Node) -> render di browser (html-to-image), bukan di server.

## Tahap 6 — Ongkir (Biteship/Everpro)
- Sudah terhubung. Menunggu hasil uji coba booking Everpro dan keputusan Owner; hanya penyesuaian kecil setelahnya.

Urutan disarankan: 1 -> 3 -> 4 -> 2 -> 5 (tahap 2 ditaruh setelah yang ringan karena paling berisiko).

## Pertanyaan yang perlu dijawab Owner
1. Order baru "belum bayar": apakah tetap bisa dikemas/dibelanjakan sebelum lunas? (draf: tidak, belanja Mesir menunggu lunas.)
2. Harga yang diedit di order: ikut mengubah harga master untuk semua pembeli, atau hanya sesuai tipe (reguler/reseller)?
3. Kurs baku: satu angka global, atau bisa diubah dan riwayatnya dicatat?
