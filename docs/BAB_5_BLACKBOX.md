# 5.1 Pengujian Fungsional (Black Box Testing)

Pengujian fungsional dilakukan untuk memverifikasi perilaku antarmuka pengguna (React.js) dan validasi endpoint API (CakePHP 5) pada modul Autentikasi & Otorisasi, Profil Pengguna, Dashboard Penghuni, Riwayat Presensi, serta Pengajuan & Status Izin.

---

### A. Autentikasi & Otorisasi (Login, Lupa Kata Sandi, Logout, dan RBAC)

| No | Skenario Testing | Input yang Dimasukkan | Hasil yang Diharapkan | Status |
|---|---|---|---|---|
| 1 | Login valid dengan akun Penghuni menggunakan Email | Email: `ahmad.fauzan@student.unand.ac.id`, Password: `password123` | Autentikasi berhasil (`POST /api/auth/login` HTTP 200), token disimpan ke `localStorage` (`asrama_token`), dan halaman dialihkan ke `/penghuni/dashboard`. | [ ] |
| 2 | Login valid dengan akun Penghuni menggunakan NIM | Email/NIM: `2311521001`, Password: `password123` | Autentikasi berhasil, data sesi tersimpan, dan halaman dialihkan ke `/penghuni/dashboard`. | [ ] |
| 3 | Login valid dengan akun Fasilitator (Fasil) | Email: `fasil.rizky@unand.ac.id`, Password: `password123` | Autentikasi berhasil dan halaman dialihkan ke `/fasil/dashboard`. | [ ] |
| 4 | Login valid dengan akun Administrator | Email: `admin@unand.ac.id` (atau `admin`), Password: `password123` | Autentikasi berhasil dan halaman dialihkan ke `/admin/dashboard`. | [ ] |
| 5 | Login dengan input Email/NIM atau Password kosong | Email/NIM: `""` atau Password: `""` | Proses submit tertahan di frontend, muncul kotak error `"Email/NIM dan kata sandi wajib diisi."` serta error field `"Wajib diisi."`. | [ ] |
| 6 | Login dengan Password salah atau Email/NIM tidak terdaftar | Email: `ahmad.fauzan@student.unand.ac.id`, Password: `salahpassword` | Server mengembalikan HTTP 401, muncul kotak error `"Email/NIM atau password salah."` serta keterangan field `"Email/NIM atau password tidak sesuai."`. | [ ] |
| 7 | Reset kata sandi (Lupa Kata Sandi) dengan data valid | Klik `Lupa Kata Sandi?`, isi Email/NIM: `2311521001`, Kata Sandi Baru: `baru1234`, Konfirmasi: `baru1234` | Modal menutup dan tampil notifikasi hijau `"Kata sandi baru berhasil disimpan! Silakan masuk dengan kata sandi baru Anda."`. Akun bisa login memakai kata sandi baru. | [ ] |
| 8 | Reset kata sandi dengan panjang karakter kurang dari 6 atau konfirmasi tidak cocok | Email/NIM: `2311521001`, Kata Sandi Baru: `12345`, Konfirmasi: `12345` (atau Kata Sandi Baru: `baru1234`, Konfirmasi: `beda1234`) | Proses tertahan dan tampil pesan error `"Kata sandi baru minimal 6 karakter."` atau `"Konfirmasi kata sandi baru belum sama."`. | [ ] |
| 9 | Reset kata sandi dengan Email/NIM yang tidak ada di database | Email/NIM: `tidakada@unand.ac.id`, Kata Sandi Baru: `baru1234`, Konfirmasi: `baru1234` | Server mengembalikan HTTP 404 dengan pesan error `"Akun dengan Email atau NIM tersebut tidak ditemukan."`. | [ ] |
| 10 | Logout dari aplikasi | Klik menu profil di Topbar kanan atas, lalu pilih `Keluar` | Frontend memanggil `POST /api/auth/logout`, token dihapus dari tabel `auth_token` dan `localStorage`, lalu halaman dialihkan ke `/login`. | [ ] |
| 11 | Akses halaman terproteksi tanpa login | Buka langsung URL `/penghuni/dashboard`, `/fasil/dashboard`, `/admin/dashboard`, atau `/profil` dalam kondisi belum login | `ProtectedRoute` memblokir halaman dan mengalihkan browser ke `/login`. | [ ] |
| 12 | Pembatasan akses lintas role di frontend (RBAC UI) | Login sebagai `penghuni`, lalu akses URL `/admin/users` atau `/fasil/izin` secara langsung di address bar | `ProtectedRoute` menolak akses dan langsung mengalihkan browser kembali ke `/penghuni/dashboard`. | [ ] |
| 13 | Pengalihan halaman `/login` saat sesi sudah aktif | Login sebagai `fasil`, lalu akses URL `/login` secara manual | `PublicRoute` mendeteksi sesi aktif dan langsung mengalihkan browser ke `/fasil/dashboard`. | [ ] |
| 14 | Akses endpoint API tanpa token Bearer atau token kedaluwarsa (RBAC API) | Panggil `GET /api/auth/profile` atau `GET /api/presensis/my-history` tanpa header `Authorization: Bearer <token>` | Backend `ApiController` menolak permintaan dengan HTTP 401 dan pesan `"Sesi tidak valid atau sudah kedaluwarsa. Silakan login kembali."`. | [ ] |
| 15 | Akses endpoint API khusus Admin/Fasil menggunakan token Penghuni (RBAC API) | Panggil `GET /api/users` atau `GET /api/izins/pending` memakai token milik akun `penghuni` | Backend `ApiController::requireAuth` mengembalikan HTTP 403 dengan pesan `"Akses ditolak. Anda tidak memiliki izin untuk tindakan ini."`. | [ ] |

---

### B. Profil Pengguna (`Profile.jsx` & `AuthController.php`)

| No | Skenario Testing | Input yang Dimasukkan | Hasil yang Diharapkan | Status |
|---|---|---|---|---|
| 16 | Melihat kartu identitas profil penghuni | Buka `/profil` menggunakan akun Penghuni (`Ahmad Fauzan`) | Halaman menampilkan nama, email, badge role `penghuni`, NIM (`2311521001`), nama gedung asrama, dan nomor kamar (`Kamar ...`). | [ ] |
| 17 | Memperbarui informasi kontak (No. HP dan Asal Daerah) | Buka bagian `Informasi kontak`, isi Nomor WhatsApp/HP: `081234567890`, Asal daerah: `Bukittinggi`, klik `Simpan kontak` | Permintaan `PUT /api/auth/profile` berhasil (HTTP 200), data tersimpan di database, dan tampil pesan `"Informasi kontak berhasil diperbarui."`. | [ ] |
| 18 | Mengubah kata sandi dengan input valid | Buka bagian `Ubah kata sandi`, isi Kata sandi saat ini: `password123`, Kata sandi baru: `sandibaru123`, Konfirmasi: `sandibaru123`, klik `Simpan kata sandi baru` | Permintaan `POST /api/auth/change-password` berhasil (HTTP 200), input form dikosongkan, dan tampil pesan `"Kata sandi berhasil diperbarui."`. | [ ] |
| 19 | Mengubah kata sandi dengan kata sandi baru kurang dari 8 karakter | Kata sandi saat ini: `password123`, Kata sandi baru: `1234567`, Konfirmasi: `1234567` | Validasi frontend menahan submit dan menampilkan pesan merah `"Kata sandi baru minimal 8 karakter."`. | [ ] |
| 20 | Mengubah kata sandi dengan konfirmasi tidak sama atau sama dengan sandi lama | Konfirmasi berbeda dari Kata sandi baru, atau Kata sandi baru sama persis dengan Kata sandi saat ini | Tampil pesan error `"Konfirmasi kata sandi baru belum sama."` atau `"Kata sandi baru tidak boleh sama dengan kata sandi saat ini."`. | [ ] |
| 21 | Mengubah kata sandi dengan kata sandi saat ini salah | Kata sandi saat ini: `bukanpassword`, Kata sandi baru: `sandibaru123`, Konfirmasi: `sandibaru123` | Backend mengembalikan HTTP 422 dan frontend menampilkan pesan error `"Kata sandi saat ini tidak sesuai. Pastikan Anda memasukkan kata sandi saat ini dengan benar."`. | [ ] |
| 22 | Mengubah tema tampilan aplikasi (Terang / Gelap) | Buka bagian `Tampilan aplikasi`, pilih opsi `Terang` atau `Gelap` | Tampilan warna latar dan komponen aplikasi berubah mengikuti tema yang dipilih dan tombol tersebut mendapat status `aria-pressed="true"`. | [ ] |

---

### C. Dashboard Penghuni (`DashboardPenghuni.jsx`, `AttendanceCapture.jsx`, & `PresensisController.php`)

| No | Skenario Testing | Input yang Dimasukkan | Hasil yang Diharapkan | Status |
|---|---|---|---|---|
| 23 | Menampilkan informasi utama Dashboard Penghuni | Login sebagai `penghuni` dan buka `/penghuni/dashboard` | Tampil kartu sapaan (`Halo, <Nama>` + kamar dan gedung), jam live WIB, kotak `LOKASI ANDA SEKARANG` beserta koordinat GPS, kartu aksi presensi sesi aktif/berikutnya, kartu pintasan `Ajukan Izin`, dan kartu `Riwayat terbaru` (maksimal 3 entri). | [ ] |
| 24 | Status presensi hari ini ketika sesi masih terbuka dan belum absen | Buka `/penghuni/dashboard` saat jam berada dalam rentang jadwal Subuh atau Malam dan belum ada presensi/izin disetujui | Judul menampilkan `"Presensi Subuh saat ini"` atau `"Presensi Malam saat ini"` beserta jam buka sesi, dan tombol `"Ambil foto presensi ..."` aktif dapat diklik. | [ ] |
| 25 | Status presensi ketika berada di luar jam jadwal sesi | Buka `/penghuni/dashboard` di luar rentang jam sesi Subuh dan Malam | Judul menampilkan `"Presensi Subuh/Malam berikutnya"` beserta keterangan waktu buka, dan tombol `"Ambil presensi ..."` dalam kondisi nonaktif (`disabled`). | [ ] |
| 26 | Mengirim presensi dengan koordinat GPS di luar poligon gedung | Aktifkan lokasi palsu / posisi di luar poligon gedung asrama, ambil foto selfie, lalu klik kirim presensi | Pengiriman ditolak dengan pesan `"Lokasi Anda berada di luar area gedung yang ditetapkan."` (atau dari backend: `"Lokasi berada di luar area gedung."`). | [ ] |
| 27 | Tampilan dashboard saat izin hari ini masih menunggu verifikasi (`pending`) | Ajukan izin untuk sesi hari ini yang belum diverifikasi Fasil, lalu buka `/penghuni/dashboard` | Tampil teks peringatan berwarna kuning `"Status Sesi ...: Pengajuan izin sedang menunggu verifikasi."` dan tombol presensi tetap tersedia; jika diklik muncul dialog konfirmasi pembatalan izin pending sebelum kamera dibuka. | [ ] |
| 28 | Tampilan dashboard saat izin hari ini sudah disetujui (`disetujui`) | Fasil menyetujui izin penghuni untuk sesi hari ini, lalu penghuni membuka `/penghuni/dashboard` | Tampil teks `"✓ Status Sesi ...: Tercatat Izin (Disetujui). Anda tidak perlu mengambil presensi."` dan tombol presensi dinonaktifkan dengan label `"Tercatat Izin Sesi ... (Tidak Perlu Absen)"`. | [ ] |
| 29 | Pintasan cepat dari Dashboard ke Pengajuan Izin dan Riwayat | Klik tombol `Ajukan Izin`, `Lihat status izin`, atau `Lihat riwayat absensi lebih detail` | Browser berpindah ke `/penghuni/izin/tambah`, `/penghuni/izin` (redirect ke `#riwayat-izin`), atau `/penghuni/riwayat`. | [ ] |

---

### D. Riwayat Presensi (`RiwayatPresensi.jsx` & `PresensisController.php`)

| No | Skenario Testing | Input yang Dimasukkan | Hasil yang Diharapkan | Status |
|---|---|---|---|---|
| 30 | Menampilkan daftar riwayat presensi pribadi dan kartu statistik | Login sebagai `penghuni` dan buka `/penghuni/riwayat` | Halaman memanggil `GET /api/presensis/my-history`, menampilkan 3 kotak statistik (`Hadir`, `Izin`, `Alfa`) serta daftar riwayat presensi (Tanggal, Sesi, Waktu, Status, Lokasi, Keterangan, Foto Bukti). | [ ] |
| 31 | Memfilter riwayat berdasarkan Sesi Absensi | Pilih `Sesi Subuh` atau `Sesi Malam` pada dropdown `Sesi Absensi` | Tabel hanya menampilkan baris dengan sesi yang dipilih dan angka ringkasan `Hadir`, `Izin`, `Alfa` ikut berubah menyesuaikan hasil filter. | [ ] |
| 32 | Memfilter riwayat berdasarkan Bulan atau Rentang Tanggal valid | Pilih Periode `Berdasarkan bulan` lalu pilih bulan tertentu, atau pilih `Rentang tanggal` dengan `Dari tanggal` $\le$ `Sampai tanggal` | Tabel hanya menampilkan log presensi pada bulan/rentang tanggal tersebut; tombol `Reset Filter` muncul untuk mengembalikan filter ke semua data. | [ ] |
| 33 | Memfilter dengan rentang tanggal tidak valid (Negatif) | Pilih Periode `Rentang tanggal`, isi `Dari tanggal`: `2026-12-10` dan `Sampai tanggal`: `2026-12-01` | Muncul pesan error `"Tanggal awal tidak boleh melewati tanggal akhir."` di atas daftar riwayat. | [ ] |
| 34 | Membuka pratinjau foto selfie bukti presensi | Klik tombol `Lihat Foto` (desktop) atau `Lihat Foto Bukti` (mobile) pada baris presensi yang memiliki `foto_wajah` | Terbuka modal `Foto Bukti Presensi` yang menampilkan foto selfie dari endpoint `/api/presensis/{id}/photo`; klik `Tutup` menutup modal. | [ ] |

---

### E. Pengajuan Izin & Status Izin (`PengajuanIzin/`, `RiwayatStatusIzin.jsx`, & `IzinsController.php`)

| No | Skenario Testing | Input yang Dimasukkan | Hasil yang Diharapkan | Status |
|---|---|---|---|---|
| 35 | Mengajukan izin valid untuk `Semua Sesi` (rentang tanggal) | Kategori: `Pulang ke Rumah / Kampung`, Sesi: `Semua Sesi`, Tanggal Mulai & Selesai: besok s/d lusa, Alasan: `Acara keluarga`, Lampiran: file `.jpg`/`.pdf` $\le 5$ MB, klik `Kirim Permohonan Izin` | Request `POST /api/izins` mengembalikan HTTP 201, muncul popup hijau `"Pengajuan Izin Berhasil!"` beserta rincian pengajuan, form ter-reset, dan kartu baru tampil di `Riwayat izin & status` dengan badge `Menunggu`. | [ ] |
| 36 | Mengajukan izin valid khusus 1 sesi (`Hanya Sesi Malam` atau `Hanya Sesi Subuh`) | Kategori: `Kegiatan Akademik / Kampus`, Sesi: `Hanya Sesi Malam`, Tanggal: besok, Alasan & Lampiran valid, klik `Kirim Permohonan Izin` | Pengajuan berhasil dikirim hanya untuk tanggal & sesi yang dipilih, dan riwayat menampilkan badge `Menunggu` dengan keterangan `Sesi Malam`. | [ ] |
| 37 | Mengajukan izin dengan field wajib kosong (Negatif) | Klik `Kirim Permohonan Izin` tanpa memilih kategori, atau tanpa mengisi alasan, atau tanpa mengunggah file bukti | Proses tertahan dan muncul popup error `"Formulir Belum Lengkap"` dengan pesan sesuai bagian yang kosong (`"Kategori izin wajib dipilih..."`, `"Alasan detail izin wajib diisi secara jelas."`, atau `"Berkas lampiran bukti izin (JPG, PNG, atau PDF) wajib diunggah."`). | [ ] |
| 38 | Mengajukan izin pada tanggal yang sudah lampau / backdated (Negatif) | Isi Tanggal Mulai (atau Tanggal Izin) dengan tanggal kemarin (< tanggal hari ini) | Muncul popup error `"Tanggal Tidak Valid"` dengan pesan `"Anda tidak dapat memilih tanggal yang sudah lampau..."` (dan di backend `IzinsController` juga ditolak HTTP 422: `"Tidak dapat mengajukan izin pada tanggal yang sudah lampau."`). | [ ] |
| 39 | Mengajukan izin dengan Tanggal Selesai lebih awal dari Tanggal Mulai (Negatif) | Pilih Sesi `Semua Sesi`, isi Tanggal Mulai lebih besar daripada Tanggal Selesai | Muncul popup error `"Tanggal Tidak Valid"` dengan pesan `"Tanggal selesai izin tidak boleh lebih awal dari tanggal mulai izin."`. | [ ] |
| 40 | Mengunggah berkas lampiran melebihi 5 MB atau format tidak didukung (Negatif) | Pilih file `.jpg`/`.pdf` berukuran $> 5$ MB, atau pilih file berekstensi `.docx`/`.txt` | File ditolak dan muncul popup error `"Ukuran File Terlalu Besar"` (`"Ukuran berkas maksimal adalah 5MB..."`) atau `"Format File Tidak Didukung"` (`"Harap unggah berkas bukti dengan format JPG, PNG, atau PDF."`). | [ ] |
| 41 | Mengajukan izin untuk hari ini pada sesi yang jamnya sudah berakhir atau sudah tercatat presensi/alfa (Negatif) | Pilih tanggal hari ini pada sesi yang jadwalnya sudah lewat atau sudah memiliki catatan hadir/alfa | Muncul popup error `"Sesi Subuh/Malam Hari Ini Sudah Berakhir"`, `"Presensi Sudah Tercatat"`, atau `"Sesi Sudah Tercatat Alfa"`. | [ ] |
| 42 | Mengajukan izin dengan jadwal bentrok / overlap (Negatif) | Ajukan izin baru pada tanggal & sesi yang sama (atau `Semua Sesi`) dengan izin yang sudah berstatus `pending` atau `disetujui` | Pengajuan ditolak dan muncul popup error `"Jadwal Izin Bertabrakan"` dengan rincian rentang tanggal, sesi, dan status izin yang bertabrakan. | [ ] |
| 43 | Melihat daftar status izin, catatan fasil, dan pratinjau berkas lampiran | Buka `/penghuni/izin` (diarahkan ke `/penghuni/izin/tambah#riwayat-izin`), lalu klik `Buka berkas` pada salah satu kartu izin | Bagian `Riwayat izin & status` menampilkan ringkasan (`Total pengajuan`, `Menunggu`, `Disetujui`, `Ditolak`), badge status, catatan fasil (bila ada), serta modal `Pratinjau Berkas Lampiran` untuk gambar atau PDF. | [ ] |
| 44 | Membatalkan pengajuan izin yang masih berstatus `Menunggu` (`pending`) | Klik `Batalkan Izin` pada kartu izin berstatus `Menunggu`, lalu klik `OK` pada dialog konfirmasi | Request `DELETE /api/izins/:id` berhasil (HTTP 200), data izin dihapus dari daftar riwayat dan angka ringkasan ikut berkurang. | [ ] |
| 45 | Pembatasan pembatalan izin yang sudah diverifikasi (`Disetujui` / `Ditolak`) | Periksa kartu izin berstatus `Disetujui` atau `Ditolak` (dan uji endpoint `DELETE /api/izins/:id` untuk ID izin tersebut) | Pada UI tombol `Batalkan Izin` tidak ditampilkan, dan jika endpoint dipanggil langsung backend menolak dengan HTTP 422 `"Izin yang sudah diverifikasi tidak dapat dibatalkan."`. | [ ] |
