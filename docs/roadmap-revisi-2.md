# Roadmap Revisi 2 (dari "Edit ERP (2)-1.docx")

Satu tahap = satu deploy kecil, dites penuh sebelum lanjut.

## Tahap A — Form (ringan, tanpa migrasi)
1. Kelurahan bisa dicari (kotak pencarian seperti di Everpro) saat menambah/ubah alamat. Sumber data: pencarian lokasi Everpro (butuh akses API lokasi) atau tabel wilayah lokal. -> lihat Pertanyaan 1.
2. Harga reseller opsional di form kitab (produk baru dan tambah cepat). Bila kosong, pembeli reseller memakai harga reguler.
3. Saluran Shopee dihilangkan dari form Order baru (data lama tetap tampil).

## Tahap B — Bagasi
4. Restok gudang masuk ke jadwal bagasi terdekat, langsung saat dibuat.
5. Order lunas langsung dipasang ke bagasi terdekat (tidak menunggu belanja selesai).
   Saat ini pemasangan baru terjadi setelah semua kitab order sudah dibelanjakan, dan restok bukan order sehingga tidak pernah masuk jadwal. -> lihat Pertanyaan 2.

## Tahap C — Resi oleh Tim Gudang (inti, paling berisiko)
6. Setelah Tim Gudang konfirmasi barang diterima, sistem otomatis booking resi dengan ekspedisi yang dipilih saat order.
7. Mode pengiriman: Drop ke ekspedisi atau Pickup (pilih jadwal). Saldo Everpro terpotong otomatis saat booking.
8. Kolom Pengiriman (cek ongkir/booking manual) dihapus dari halaman order; resi dihasilkan Gudang.
9. Resi muncul otomatis di kolom "Resi Pengiriman" order sebagai JPG, siap dibagikan ke WhatsApp.
10. Menu di dashboard: unduh semua resi dalam satu PDF, ukuran 15 x 10 cm per halaman.
   Risiko: booking otomatis memotong uang. Perlu pengaman: satu kali per order, pesan jelas bila saldo kurang, tombol coba lagi, dan log audit.

## Urutan
A -> B -> C (6-9) -> C (10). C dikerjakan terakhir karena menyentuh uang dan alur Gudang.

## Pertanyaan untuk Owner
1. Kelurahan: boleh memakai pencarian lokasi dari Everpro (butuh akses API lokasi/"Get Location" yang disebut admin Everpro), atau tabel wilayah Indonesia lokal?
2. Bagasi: restok dan order dihitung per berat kitab yang akan dibawa. Setelah lunas (belum dibelanjakan), apakah kuota bagasi langsung dipesan untuk berat kitab yang akan dibeli? Bagaimana bila bagasi terdekat penuh: lompat ke jadwal berikutnya?
3. Resi: kapan tepatnya booking? Setelah gudang mencentang semua kitab order diterima (order Siap Packing)? Untuk order yang semua kitabnya dari stok gudang, booking langsung saat lunas?
4. Pickup: jadwal dipilih saat order dibuat, atau oleh Tim Gudang saat booking? Pickup tidak didukung semua kurir.
5. Ongkir Everpro di form order tetap dipertahankan sebagai estimasi, atau juga dihilangkan?
6. Format JPG resi: dari PDF resi kurir diubah ke gambar (butuh pustaka konversi, +/- 400 KB), apakah boleh?
