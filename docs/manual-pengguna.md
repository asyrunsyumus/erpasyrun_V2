# Panduan Pengguna ERP Asyrun Syumus

Panduan singkat untuk setiap peran. Kamu hanya melihat menu yang menjadi tugasmu. Kalau ada menu yang tidak terlihat, berarti itu bukan bagianmu.

Alamat sistem: **https://asyrunsyumus.com**

Terakhir diperbarui: 26 Desember 2026.

---

## 1. Masuk ke sistem

1. Buka alamat sistem, lalu isi **email** dan **password**.
2. Kalau ini pertama kali masuk, sistem meminta kamu **mengganti password sementara**. Buat password baru minimal 10 karakter, berisi huruf dan angka.
3. Kalau akunmu memakai **verifikasi dua langkah**, kamu juga memasukkan **kode 6 digit** dari aplikasi Google Authenticator atau Microsoft Authenticator di HP. Cara menyalakannya ada di bagian "Akun saya" di bawah.
4. Lupa password? Hubungi Owner. Owner bisa membuatkan password sementara baru.

**Jangan** bagikan password atau kode ke siapa pun.

### Akun saya
Tekan **ikon roda gigi** di samping namamu, di bagian bawah menu samping (di HP, buka menu dulu). Di sebelahnya ada ikon **Keluar**. Isinya:
- **Profil:** nama dan ringkasan akunmu. Email dan peran hanya bisa diubah Owner.
- **Ganti password:** isi password sekarang, lalu password baru.
- **Verifikasi dua langkah:** menambah satu lapis pengaman. Setelah dinyalakan, setiap masuk diminta kode 6 digit dari HP. **Simpan kode pemulihan** yang tampil sekali itu di tempat aman. Kode itu dipakai kalau HP hilang atau diganti. Owner **sangat disarankan** menyalakannya.
- **Tampilan:** tema terang, gelap, atau mengikuti perangkat.

---

## 2. Hal umum di semua peran

- **Lonceng 🔔** di kanan atas (di HP ada di bilah atas) menunjukkan notifikasi yang belum dibaca. Notifikasi hanya untukmu.
- **Beranda** berisi kartu **Tugas Anda hari ini**. Angka di kartu adalah pekerjaan yang menunggumu. Klik kartunya untuk langsung ke halamannya. Kartu yang kosong dikecilkan.
- **Warna status pesanan:**
  - Kuning: sedang menunggu sesuatu.
  - Biru: sedang diproses.
  - Hijau: selesai.
  - Abu-abu: dibatalkan.
- **Tahap pesanan** yang tampil di daftar order:

| Tahap | Artinya | Siapa yang bergerak |
|---|---|---|
| Menunggu bayar | Order baru, uang belum masuk | Admin menandai lunas |
| Belanja di Mesir | Kitab dibelikan di Mesir | Tim Mesir |
| Belanja di Indo | Kitab dari supplier Indonesia perlu dipesan | Admin atau Owner |
| Dalam perjalanan (Indo) | Sudah dipesan ke supplier, menunggu sampai | Tim Gudang |
| Menunggu bagasi | Kitab sudah terbeli, belum ada jadwal bagasi | Owner |
| Dalam perjalanan | Kitab dalam bagasi dari Mesir | Tim Gudang menerima |
| Siap packing | Semua kitab sudah di gudang | Tim Gudang |
| Selesai | Dipacking dan diserahkan ke ekspedisi | - |
| Menunggu persetujuan batal | Ada pengajuan pembatalan | Owner atau Admin memutuskan |
| Dibatalkan | Dibatalkan | - |

Halaman setiap order juga menampilkan garis tahap dan kalimat **apa yang sedang ditunggu**.

---

## 3. Admin / Sales

### a. Membuat pesanan baru
1. Buka **Order & Invoice**, lalu tekan **Order baru**.
2. **1. Pembeli.** Ketik nama atau nomor HP. Kalau belum terdaftar, tekan **+ Tambah pembeli baru** (tanpa keluar dari halaman ini). Tipe pembeli (Reguler atau Reseller) menentukan harga. Kalau harga reseller sebuah kitab belum diisi Owner, reseller memakai harga reguler.
3. **2. Kitab yang dipesan.** Ketik judul Latin atau Arab, lalu tekan kitab yang muncul. Daftar diurutkan abjad dan bisa digulir. Kitab belum ada? Tekan **+ Tambah kitab baru**.
   - Atur jumlah dengan tombol + dan -.
   - Setiap baris menunjukkan berapa kitab **dari gudang** dan berapa **dibeli di Mesir**.
   - Kalau kitab kuning **"Berat belum ada"**, isi beratnya dalam gram. Cukup sekali, setelah itu tersimpan di data kitab.
   - Kalau tertulis **"isi harga"**, harga kitab itu belum ada. Isi di baris kitab atau hapus dari order.
   - **Harga di baris bisa diubah.** Perubahan itu ikut mengubah harga di data Produk, jadi berlaku untuk pembeli berikutnya juga. Hati-hati salah ketik: sistem **menolak** harga yang lebih dari 2 kali lipat atau kurang dari separuh harga di Produk. Kalau memang benar, minta Owner mengubah harganya di Produk dulu.
4. **3. Pembayaran.** Semua order baru berstatus **belum bayar**. Kitab yang ada di gudang langsung ditahan untukmu. Belanja di Mesir baru dimulai **setelah kamu menandai lunas** (lihat b).
5. **4. Ongkir** (tampil kalau Owner sudah mengaktifkan penyedia pengiriman). Pilih pembeli dan kitab dulu, tekan **Cek ongkir**, lalu pilih layanan kurirnya. Layanan yang dipilih mengisi kolom Ongkir dan menjadi **ekspedisi pesanan**. Tim Gudang yang nanti membooking kurirnya.
6. Di kanan, isi **Diskon**, **Ongkir**, dan **Catatan** bila perlu. Cek **Total tagihan**, lalu tekan **Simpan order**.

### b. Menandai lunas
1. Kirim invoice ke pembeli (lihat c). Setelah uang masuk, buka pesanan lalu tekan **Tandai lunas**.
2. Isi tanggal uang masuk.
3. **Hanya tandai kalau uangnya benar-benar sudah masuk.** Langkah ini tidak bisa dibatalkan.
4. Setelah itu kitab yang perlu dibeli langsung masuk daftar belanja Tim Mesir, dan kuota bagasi dipesan otomatis. Kalau semua kitab dari gudang, Tim Gudang langsung diberi tahu.

### c. Invoice
1. Buka pesanan, lalu tekan **Cetak invoice**.
2. Di halaman invoice pilih salah satu:
   - **Simpan gambar:** invoice jadi gambar untuk dikirim ke pembeli.
   - **Kirim via WhatsApp:** di HP gambar langsung terlampir. Di komputer, gambar diunduh lalu kamu lampirkan ke chat.
   - **Cetak / simpan PDF.**

### d. Resi pengiriman
Resi dibuat **Tim Gudang** lewat tombol Booking kurir (lihat bagian 5). Kamu hanya menerima dan meneruskannya.
1. Buka pesanan, lihat kartu **Resi pengiriman**. Isinya kurir, status, nomor resi, dan gambar resi.
2. Tekan **Kirim via WhatsApp** (gambar resi terlampir) atau **Unduh JPG**.
3. Menu **Cetak Resi** punya dua tab:
   - **Cetak resi:** pilih banyak resi (Siap packing, Hari ini, atau 7 hari terakhir), lalu **Unduh PDF** berukuran 10 x 15 cm, satu resi per halaman. Resi yang sudah pernah diunduh diberi tanda **Sudah diunduh** dan tidak ikut terpilih otomatis, supaya tidak tercetak dobel.
   - **Kirim ke customer:** daftar resi yang belum dikirim ke pembeli. Tekan **Kirim ke customer** untuk membuka WhatsApp dengan pesan berisi nomor resi. Setelah terkirim, muncul tanda **Terkirim**. Kartu tugas di Beranda mengingatkan kalau ada yang belum dikirim.
4. Kalau memakai **Everpro**, order di Everpro harus **dibayar manual di web Everpro** (tombol Bayar, cari nomor order). Setelah itu resi masuk sendiri, dicek tiap sekitar 45 detik selama halamannya terbuka. Kalau nomor resi tetap tidak masuk, buka **Pengaturan resi** lalu tempel nomornya. Nomor yang salah ditolak.
5. Cadangan: di **Pengaturan resi** ada **Unggah manual (PDF/JPG)** kalau resi dibuat di luar sistem.

### e. Membatalkan pesanan
1. Buka pesanan, lalu tekan **Ajukan pembatalan pesanan**. Tulis alasannya.
2. Owner atau kamu sendiri bisa memutuskan di menu **Pembatalan**.
3. Kalau disetujui:
   - Kitab yang diambil dari **gudang** kembali ke stok seketika.
   - Kitab yang sudah dibeli di Mesir dan **sudah sampai Indonesia** juga kembali ke stok seketika.
   - Kitab yang **belum sampai** (masih di Mesir atau di pesawat) masuk ke daftar Gudang sebagai **kelebihan belanja**. Stok baru bertambah setelah Tim Gudang mencentangnya saat barangnya tiba.
4. Kalau ditolak, pesanan kembali berjalan dan boleh diajukan lagi.
5. **Awas resi kurir.**
   - **Biteship:** buka **Pengaturan resi** di order, tekan **Batalkan pengiriman** (hanya bisa sebelum paket dijemput).
   - **Everpro:** pengiriman **tidak bisa dibatalkan dari sistem**. Batalkan di web Everpro (cari nomor order), lalu di Pengaturan resi tekan **Pengiriman dibatalkan?** dan **Sudah dibatalkan di Everpro**.
   - Selama masih aktif, muncul **peringatan merah** di order, di tab Dibatalkan milik Gudang, dan di Beranda. Jangan tempel resi itu di paket.

### f. Mengubah order
1. Buka pesanan, lalu tekan **Ubah order**. Kamu bisa mengganti pembeli, menambah atau menghapus kitab, serta mengubah jumlah, harga, diskon, ongkir, dan catatan.
2. Tekan **Simpan perubahan**. Stok, daftar belanja Mesir, kuota bagasi, dan tahap pesanan menyesuaikan sendiri. Harga yang diubah di sini hanya berlaku untuk order itu.
3. Kalau order sudah **lunas** dan totalnya berubah, sistem menampilkan selisih yang perlu **ditagih** atau **dikembalikan** ke pembeli. Uangnya tetap kamu urus sendiri.
4. Yang tidak bisa diubah: order yang sudah **Selesai** atau **Dibatalkan**, dan kitab Indo yang sudah dipesan ke supplier tetapi belum sampai. Kalau kurir sudah dibooking, batalkan bookingnya dulu sebelum mengganti kitab atau pembeli.
5. **Kitab kosong di Mesir.** Kamu dapat notifikasi, dan order ditandai merah (**ada kitab kosong**). Order tertahan sampai kamu mengurusnya: hubungi pembeli, lalu ganti atau kurangi kitabnya lewat **Ubah order**, atau ajukan pembatalan. Semua order seperti ini ada di saringan **Kitab kosong**.

### g. Belanja Indo (supplier Indonesia)
Kitab dari toko yang namanya diawali **(Indo)** tidak dibeli Tim Mesir, tapi dipesan ke supplier di Indonesia.
1. Buka **Belanja Indo**. Bagian **Perlu dipesan ke supplier** menampilkan pesanan lunas beserta **rekap per supplier**.
2. Pesan ke supplier lewat WhatsApp atau telepon.
3. Tekan **Sudah dipesan** (atau **Tandai semua sudah dipesan**). Pesanan pindah ke **Dalam perjalanan**.
4. Tim Gudang yang menekan **Barang sudah sampai**. Setelah itu pesanan lanjut ke **Siap packing**.
5. Order campuran (ada kitab Mesir dan kitab Indo) baru siap packing kalau dua-duanya sudah datang.

### h. Customer, Produk, dan Stok
- **Customer:** tambah, ubah, atau cari pembeli. Pembeli yang sudah punya pesanan tidak bisa dihapus.
- **Produk (Kitab):** tambah kitab baru, isi judul, penulis, kategori, berat, dan foto. **Harga hanya bisa diubah Owner** (selain lewat order, dengan batas yang dijelaskan di 3a).
- **Tambah stok ready** (ikon di baris kitab): untuk kitab yang sudah ada fisiknya di Indonesia. Isi jumlahnya. Stok langsung bertambah dan tercatat di riwayat stok.
- **Import:** bisa mengunggah daftar dari Excel atau CSV. Unduh template dulu di halaman Import, lalu isi. Sistem menampilkan pratinjau sebelum menyimpan.
- **Stok Ready:** kamu bisa melihat stok di gudang, tanpa data modal.

---

## 4. Tim Operasional Mesir

Tugasmu: belanja kitab sesuai daftar, lalu catat yang benar-benar kamu beli.

### a. Sebelum berangkat
1. Buka **Belanja Mesir**. Daftar sudah dikelompokkan **per maktabah**, jadi satu maktabah bisa dikerjakan sekali jalan.
2. Cocokkan kitab dengan **foto**, bukan hanya judul.
3. Kalau ada tulisan **"Toko cadangan"**, itu toko lain yang menjual kitab yang sama. Dipakai kalau toko utama kehabisan.
4. Tulisan **"Menunggu N hari"** (kuning) berarti kitab itu sudah lama diminta. Dahulukan.
5. Tekan **Export PDF** untuk mencetak daftar, supaya bisa dibawa tanpa HP.

### b. Mencatat belanja
1. Di kitab yang sudah dibeli, tekan **Beli**.
2. Isi:
   - **Maktabah:** tempat kamu benar-benar membeli. Kalau beda dari yang tertulis, ganti di sini.
   - **Jumlah dibeli:** yang benar-benar kamu dapat.
   - **Harga satuan (EGP):** harga hari itu. Kalau beda dari yang tersimpan, harga di data kitab ikut diperbarui.
   - **Tanggal beli.**
   - **Kurs tidak perlu diisi.** Sistem memakai **kurs baku** yang diatur Owner.
3. Di bawah form ada perkiraan total. Perhatikan catatannya:
   - Beli **lebih** dari kebutuhan: kelebihannya masuk stok Indonesia setelah dicentang Tim Gudang.
   - Beli **kurang**: kitab tetap di daftar dan Owner diberi tahu otomatis.
4. Tekan **Simpan**. **Catat satu kitab satu per satu.**
5. **Catatan yang sudah disimpan tidak bisa diubah.** Kalau salah ketik, hubungi Owner.

### c. Restok gudang
- Di bagian **Restok gudang** ada kitab yang Owner minta untuk diisi stoknya, tanpa pesanan pembeli. Beli seperti biasa lewat tombol **Beli**.

### d. Tambah stok ready
- Tombol **+ Tambah stok ready** dipakai kalau ada kitab yang **sudah ada fisiknya di Indonesia** dan perlu dimasukkan ke stok. Pilih kitab, isi jumlah, tambahkan catatan bila perlu.

### e. Kitab kosong atau batal dibeli
1. Di kartu kitab, tekan **Tandai kosong** (tidak ada di toko) atau **Batal beli** (wajib isi alasan).
2. Centang pesanan yang kena. Biasanya semuanya.
3. Kitab keluar dari daftar belanja, **kuota bagasinya lepas otomatis**, dan Admin serta Owner diberi tahu.
4. Kitabnya ada di bagian **Kosong atau batal dibeli** di bawah daftar. Kalau ternyata ada lagi, tekan **Kembalikan ke daftar**.

### f. Pindah jadwal bagasi
- Tab **Bagasi** menampilkan isi tiap jadwal. Centang kitab yang tidak jadi ikut, tekan **Pindahkan**, lalu pilih jadwal lain. Bisa sebelum atau sesudah kitab dibeli, selama belum diterima gudang.
- Untuk kitab yang belum dibeli, bisa juga lewat **Pindah bagasi** di kartu kitabnya.
- Kalau belum ada jadwal lain atau kuotanya tidak cukup, minta Owner membuat atau menambah jadwal.

### g. Riwayat
- Tab **Riwayat** menampilkan catatan belanjamu sendiri.

---

## 5. Tim Gudang Indonesia

Tugasmu: menerima barang dari Mesir dan supplier Indonesia, membooking kurir, packing, lalu menyerahkan ke ekspedisi. Tombol **centang barang diterima**, **Booking kurir**, dan **Selesai** packing hanya kamu yang memegang.

Halaman **Gudang & Packing** punya empat tab: **1. Dari Mesir**, **Supplier Indo**, **2. Siap packing**, dan **Dibatalkan**. Angka di tab adalah jumlah pekerjaan yang menunggu.

### a. Menerima barang dari Mesir
1. Buka tab **1. Dari Mesir**.
2. Barang dikelompokkan per **jadwal bagasi**, bernomor urut, **tanpa nama pembeli dan maktabah**. Tekan **Unduh PDF daftar** kalau mau dibawa saat menghitung.
3. Cocokkan fisik kitab dengan **foto**. Lalu:
   - Centang satu per satu, atau
   - Tekan **Centang semua** di jadwal itu.
4. **Hanya centang yang benar-benar sudah ada di tanganmu.**
5. Bagian **Restok & kelebihan belanja** berisi kitab yang belum masuk stok. Asalnya bisa dari restok, kelebihan belanja, atau pesanan yang dibatalkan sebelum kitabnya tiba. **Stok di data produk bertambah setelah kamu mencentangnya di sini.**

### b. Supplier Indo
1. Tab **Supplier Indo** berisi pesanan yang sudah dipesan Admin ke supplier Indonesia.
2. Kalau paketnya sudah sampai, tekan **Barang sudah sampai** di pesanan itu. Pesanan lanjut ke Siap packing.

### c. Booking kurir
Ekspedisi sudah dipilih Admin saat membuat order. Kamu hanya menentukan cara serahnya. **Order harus sudah lunas.**
1. **Booking sekaligus:** di bagian atas halaman ada kartu **Booking kurir semua pesanan siap**. Pilih sekali saja:
   - **Drop:** paket diantar ke agen kurir, atau
   - **Pickup:** dijemput kurir (tidak semua kurir). Isi hari dan jam jemput (WIB), maksimal 7 hari ke depan.
   Lalu tekan **Booking N resi sekaligus**. Hasil tiap pesanan tampil satu per satu.
2. **Booking satu per satu:** di tab Siap packing, tekan **Booking kurir** di pesanan itu. Kalau pesanan belum punya ekspedisi, tekan **Cek ongkir** dan pilih layanannya.
3. Resi otomatis masuk ke order. Kalau nomornya **belum keluar**, tekan **Cek resi sekarang**. Pada Everpro, order di web Everpro harus dibayar dulu (lihat 3d). Nomor resi juga bisa ditempel manual.

### d. Packing pesanan
1. Buka tab **2. Siap packing**. Pesanan dikelompokkan per pembeli.
2. Packing sambil mencentang setiap kitab di daftar.
3. Periksa kotak kurir: nama kurir, Drop atau Pickup, dan **nomor resi**.
4. Tekan **Lihat / cetak resi**. Kalau resi sudah pernah diunduh, muncul tanda **Sudah diunduh**. **Jangan dicetak dua kali.**
5. Setelah semua kitab tercentang dan paket tersegel, tekan **Selesai**.
   - Tombol Selesai baru aktif kalau semua kitab sudah tercentang **dan resi sudah ada**.
   - Artinya: paket sudah siap **diserahkan ke ekspedisi**.

### e. Tab Dibatalkan
- Berisi pesanan dan resi yang **tidak boleh dipacking atau ditempel**, dalam 30 hari terakhir.
- Kotak **merah** berarti pesanannya batal tapi resi kurirnya masih aktif. Jangan tempel resi itu dan minta Admin atau Owner membatalkannya di web Everpro.
- Tanda **Perlu booking ulang** berarti resi lama sudah tidak berlaku. Booking lagi di tab Siap packing.

### f. Stok Ready
- Menampilkan semua kitab yang ada di gudang. Bisa dicari, dan bisa diunduh sebagai PDF. Pilih kolom yang mau dicetak, termasuk **kolom hitung fisik** untuk menulis hasil hitungan.
- **Angka stok tidak bisa diubah di sini.**
- Kalau hitungan fisikmu beda dengan sistem:
  1. Tekan **Hitungan beda** di kitab itu. Satu kitab hanya boleh dilaporkan sekali dalam satu laporan.
  2. Isi jumlah fisiknya, lalu tekan **Kirim ke Owner**.
  3. Stok baru berubah setelah Owner menyetujui. Yang dibukukan adalah **selisih** antara hitunganmu dan angka sistem saat kamu melapor.

---

## 6. Owner

Kamu bisa melakukan semua yang dilakukan peran lain, ditambah hal-hal berikut.

### a. Beranda
- Kartu **Tugas Anda hari ini** menunjukkan pekerjaan yang menunggu, misalnya pesanan menunggu jadwal bagasi, pengajuan pembatalan, resi yang perlu dibatalkan di Everpro, dan stok yang tidak cocok.
- **Keuangan bulan ini:** penjualan, uang masuk, untung bersih, dan piutang. Angkanya sama di Beranda dan Laporan.
- **Posisi pesanan:** jumlah pesanan di setiap tahap. Kotak kuning berarti tertahan terlalu lama.

### b. Jadwal Bagasi
1. Tekan **Jadwal baru**. Isi tanggal berangkat, kontak jasa bagasi, kuota kg (kosongkan kalau tanpa batas), dan ongkos bagasi. Ongkos dibagi ke kitab sesuai berat.
2. **Kuota dipesan otomatis.** Begitu pesanan ditandai lunas, kuota di jadwal terdekat langsung dipesan sesuai **berat kitab yang dibeli di Mesir**. Kalau penuh, pesanan masuk ke jadwal berikutnya. Pesanan terakhir yang melebihi kuota **dipecah** ke dua jadwal. Restok gudang juga memesan kuota.
3. Setelah Tim Mesir selesai berbelanja, pesanan otomatis menjadi **Dalam perjalanan** di jadwal yang sudah dipesan.
4. Pesanan yang belum kebagian jadwal tampil di **Menunggu jadwal bagasi**. Jadwal baru memasangnya dari yang paling lama. Atau tekan **Cocokkan ke jadwal terdekat**.
5. Kuota tidak bisa diturunkan di bawah yang sudah dipesan. Jadwal yang berisi pesanan tidak bisa dihapus.
6. Untuk memindahkan semua pesanan dari satu jadwal ke jadwal lain, tekan **Pindah**. Pesanan yang masih menunggu ikut terbawa. Jadwal yang sudah kosong bisa dihapus.
7. Pembatalan pesanan melepas kuota yang dipesannya.

### c. Harga, kurs, dan kalkulator untung
- Di **Produk**, buka kitab lalu tekan ubah. Isi harga beli EGP, **harga jual reguler**, dan **harga jual reseller** (boleh kosong, berarti reseller memakai harga reguler).
- Kalkulator di bawahnya menampilkan modal dan untung per kitab. Isi kurs dan ongkos bagasi per kg untuk melihat perkiraannya.
- **Kurs baku** (Rp per 1 EGP) diatur di **Toko & Invoice**. Semua belanja Mesir baru otomatis memakainya, jadi Tim Mesir tidak mengisi kurs. Belanja yang sudah tercatat tidak berubah.

### d. Supplier Indonesia dan Maktabah
- Di menu **Maktabah**, nama toko Mesir diisi apa adanya. Untuk **supplier Indonesia**, awali namanya dengan **(Indo)**, misalnya `(Indo) Al Wadi`. Kitab dari toko itu tidak masuk daftar belanja Mesir, tetapi ke menu **Belanja Indo**.

### e. Restok gudang
- Di **Belanja Mesir**, tekan **Tambah restok**, pilih kitab, dan isi jumlahnya.
- Restok yang sudah dibelanjakan sebagian tidak bisa dibatalkan.

### f. Koreksi catatan belanja Mesir
- Di tab **Riwayat**, tekan ikon pensil. Stok dan status pesanan dihitung ulang otomatis.
- Koreksi ditolak kalau kitabnya sudah ikut jadwal bagasi atau sudah dicentang gudang.

### g. Pembatalan
- Di menu **Pembatalan**, setujui atau tolak pengajuan.
- Saat menyetujui, isi jumlah refund (isi 0 kalau belum ada uang masuk), metode, dan bukti transfer kalau ada.
- Uang belanja Mesir tidak kembali. Aturan stok dijelaskan di bagian 3e.
- Kalau pesanannya sudah punya resi Everpro yang aktif, ikuti peringatan merah untuk membatalkannya di web Everpro.
- **Hapus permanen order** (hanya kamu): di halaman order tekan **Hapus permanen**, isi alasan, lalu ketik password kamu. Untuk order dobel atau salah input. Kitabnya kembali ke stok kecuali ordernya sudah Selesai, dan angkanya hilang dari Laporan. Tidak bisa dikembalikan; ringkasannya tetap ada di Log Aktivitas. Kalau pembeli hanya mundur, pakai pembatalan supaya refund tercatat.

### h. Stok Ready dan stok opname
- Di **Laporan selisih menunggu keputusan Owner**, periksa hitungan yang dikirim Tim Gudang, lalu setujui atau tolak. Kalau disetujui, stok disesuaikan sebesar selisih yang dilaporkan.
- **Tambah stok ready** juga bisa kamu lakukan dari Produk atau Belanja Mesir, dengan **modal per kitab** (opsional) untuk menghitung rata-rata modal.

### i. Progres Gudang
- Menu **Progres Gudang** memantau Tim Gudang: kiriman dari Mesir per bagasi, pesanan yang sedang dipacking, dan aktivitas terbaru. Hanya untukmu.

### j. Laporan
- Pilih periode: Bulan ini, Bulan lalu, 3 bulan, Tahun ini, atau tanggal bebas.
- Lima tab: Penjualan, Margin per kitab, Hutang pembeli, Nilai stok, dan Performa reseller.
- Kalau modal sebuah kitab belum ada, angkanya diberi tanda perkiraan atau "modal kosong". Isi modalnya supaya laporan akurat.
- Tekan **Unduh Excel (CSV)** untuk menyimpan tab yang sedang dibuka.

### k. Biaya
- Catat pengeluaran operasional dan lain-lain per bulan. Angkanya mengurangi untung bersih.
- **Ongkos bagasi tidak dicatat di sini.** Isi di Jadwal Bagasi.

### l. Pengguna
- **Tambah pengguna:** isi nama, email, dan peran. Sistem membuat **password sementara** yang hanya tampil **sekali**. Sampaikan lewat jalur pribadi.
- **Reset password:** buat password sementara baru. Password lama langsung tidak berlaku dan staf keluar dari semua perangkat.
- **Nonaktifkan:** staf langsung keluar dari sistem. Ini cara yang dianjurkan kalau ada yang berhenti.
- **Hapus permanen:** harus mengetik ulang password kamu. Riwayat pekerjaannya tetap tersimpan.

### m. Log Aktivitas
- Mencatat siapa mengubah apa dan kapan, lengkap dengan nilai sebelum dan sesudahnya. Tidak bisa diubah dari aplikasi.

### n. Toko & Invoice
Menu ini punya tiga tab:
- **Toko & Invoice:** nomor WhatsApp toko, rekening pembayaran, dan catatan di bawah invoice. Data ini tampil di setiap invoice. Di tab ini juga ada **Kurs baku**.
- **Pengiriman:** pilih **penyedia pengiriman aktif** (Everpro atau Biteship), isi alamat gudang asal, ukuran paket, dan kurir yang dicek. Tekan **Tes koneksi** setelah mengisi. Kunci rahasia hanya diketik di sini dan tidak pernah ditampilkan lagi. Pengiriman yang sudah dibooking tetap lewat penyedianya semula, jadi aman untuk berganti.
  - **Everpro:** mulai dari mode **Sandbox**, pindah ke **Produksi** hanya setelah uji coba berhasil. Salin URL callback yang tampil ke dashboard Everpro.
  - **Biteship:** mode Uji coba dan Produksi punya kunci masing-masing.
- **Cadangan:** ketik ulang password, lalu unduh file `.sql`. Simpan di luar server, misalnya Google Drive, dan sebaiknya seminggu sekali. File ini rahasia, jangan dikirim ke grup WhatsApp.

---

## 7. Istilah yang sering muncul

| Istilah | Artinya |
|---|---|
| **HPP / modal** | Harga beli di Mesir ditambah ongkos bagasi per kitab. Hanya Owner yang melihat. |
| **Untung bersih** | Penjualan dikurangi modal dan biaya. |
| **Kurs baku** | Kurs EGP ke Rupiah yang diatur Owner dan dipakai otomatis untuk belanja Mesir. |
| **Kedatangan** | Barang yang menunggu dicentang Tim Gudang. |
| **Restok** | Kebutuhan stok gudang yang tidak berasal dari pesanan. |
| **Kelebihan belanja** | Kitab yang dibeli lebih dari kebutuhan, atau kitab pesanan batal yang belum tiba. Masuk stok setelah dicentang Tim Gudang. |
| **Stok Ready** | Stok yang sudah ada di gudang Indonesia dan sudah dicentang. |
| **Kuota dipesan** | Jatah berat di jadwal bagasi yang sudah dipegang sebuah pesanan atau restok, walau belanjanya belum selesai. |
| **Supplier Indo** | Toko di Indonesia (nama diawali "(Indo)"). Kitabnya dipesan lewat menu Belanja Indo. |
| **Drop / Pickup** | Drop: paket diantar ke agen kurir. Pickup: dijemput kurir. |
| **Resi** | Nomor dan label pengiriman dari kurir. Dibuat saat Tim Gudang membooking kurir. |
| **Opname** | Menghitung stok fisik lalu melaporkan selisihnya ke Owner. |
| **Selesai** | Paket sudah dipacking dan diserahkan ke ekspedisi. |

---

## 8. Kalau ada masalah

- **Tidak bisa masuk:** hubungi Owner dan sebutkan gejalanya. Jangan terus mencoba, dan jangan mengganti password sendiri.
- **Halaman error (500):** tulis apa yang kamu lakukan, lalu kirim screenshot ke Owner.
- **Angka tidak sesuai:** laporkan ke Owner, jangan diubah sendiri.
- **Resi belum keluar:** tekan **Cek resi sekarang**. Kalau memakai Everpro, pastikan order di web Everpro sudah dibayar.
- **Resi atau pengiriman salah:** jangan ditempel di paket. Minta Admin atau Owner membatalkannya, lalu booking ulang.
