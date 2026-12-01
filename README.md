# Portal Pengurusan Sumbangan PIBG

Portal boleh guna semula untuk semakan murid dan sumbangan PIBG tahunan mengikut kod keluarga. [Persediaan sekolah pertama](docs/FIRST_SCHOOL_SETUP.md) · [Panduan penerbitan](docs/FIRST_LIVE_PUBLISH.md).

> Inventori ini menerangkan fungsi dalam kod. Konfigurasi, data dan identiti setiap sekolah mesti disediakan sebelum penggunaan. Jangan komit fail .env, data murid/penjaga atau bukti bayaran sebenar.

## Pertanyaan sekolah dari halaman GitHub Pages

Halaman [pengenalan portal](docs/index.html) membawa pertanyaan sekolah ke borang peribadi Avante Intelligence di `https://avanteintel.com/inquiry?type=general&source=pibg`. Pengunjung mengisi nama, organisasi/sekolah, e-mel, tajuk dan mesej di domain Avante; halaman GitHub Pages tidak menerima, menyimpan atau menghantar butiran tersebut. Minta pengunjung menyebut “Portal Sumbangan PIBG” dalam tajuk dan mengelakkan data murid, resit dan transaksi. Borang Avante sedia ada menghasilkan tiket yang dapat dilihat di `/admin/inquiry-tickets`, dengan token CSRF, cabaran sesi, honeypot, had kadar dan penapisan spam. Pengesahan kejayaan serta nombor tiket diberikan oleh Avante selepas penghantaran.

Parameter `source=pibg` dalam URL ialah penanda statik, bukan medan sumber yang disahkan oleh backend. Pada masa ini Avante mengabaikan parameter itu semasa praisi borang; `source_url` tiket mengambil Referer pada POST dan mungkin memaparkan URL bertanda itu jika pelayar menghantarnya. Atribusi yang boleh dipercayai dan borang khusus sekolah memerlukan perubahan di repositori Avante untuk menerima, mengesahkan dan menyimpan penanda sumber serta memaparkan medan/prapilihan berkaitan. Jangan bina borang POST lintas domain dari GitHub Pages tanpa kontrak intake yang menyokong CSRF/CORS dan perlindungan spam.

Semak perubahan halaman dengan `npm run test:site`. Ujian ini menggunakan fail statik dan tidak menghantar pertanyaan atau mencipta tiket.

## Kandungan

- [Asas bil dan status](#asas-bil-dan-status)
- [Inventori mengikut peranan](#inventori-mengikut-peranan)
- [Aliran ibu bapa dan bayaran](#aliran-ibu-bapa-dan-bayaran)
- [Aliran guru dan PIBG](#aliran-guru-dan-pibg)
- [Aliran pentadbir dan bendahari](#aliran-pentadbir-dan-bendahari)
- [Jogathon dan kempen QR](#jogathon-dan-kempen-qr)
- [Integrasi dan syarat pengaktifan](#integrasi-dan-syarat-pengaktifan)
- [Persediaan dan operasi](#persediaan-dan-operasi)
- [Bukti dan had pengesahan](#bukti-dan-had-pengesahan)

## Asas bil dan status

- Pentadbir menjana satu bil bagi setiap kod keluarga aktif dalam tahun bil. Kadar awal penjana bil ditetapkan oleh `PIBG_ANNUAL_RATE` (nilai lalai RM100). Adik-beradik yang berkongsi kod keluarga berkongsi bil, tanpa caj berulang bagi setiap murid. Kadar pada rekod bil boleh berbeza mengikut data tahun tersebut.
- Keluarga yang sama boleh muncul dalam setiap kelas anaknya untuk pemantauan. Kod tidak memilih anak sulung sebagai pemilik bil atau syarat padanan; semak kod keluarga dan senarai anak. Nama wakil dalam paparan kelas ialah murid pertama mengikut susunan nama dalam kelas itu.
- Rekonsiliasi murid lama memadankan nombor murid dahulu, kemudian nama dinormalkan; jika nama bertindih, tahun kelas yang meningkat, tahun kelas sama dan kod keluarga membantu padanan. Pratonton menunjukkan rekod yang tidak sepadan. Ini bukan kaedah padanan anak sulung.
- Pelaporan mengelaskan Belum Mula (tiada pelan/bayaran), Belum Dibayar atau dalam proses (pelan/percubaan tanpa bayaran berjaya), Bayaran Sebahagian (yuran diterima kurang daripada yuran bil) dan Selesai Dibayar (yuran cukup). Kadar penyelesaian mengira keluarga yang selesai sahaja. Status transaksi pending, failed, cancelled atau superseded bukan bukti wang diterima.
- Sumbangan tambahan diperuntukkan berasingan daripada yuran PIBG. Jumlah kutipan merangkumi kedua-duanya, tetapi sumbangan tambahan tidak melangsaikan baki yuran.

## Inventori mengikut peranan

| Peranan | Fungsi dalam kod |
| --- | --- |
| Awam | Halaman utama, carian keluarga, ranking kelas ringkas, pautan TAC, resit melalui UUID, kempen QR dan halaman Jogathon yang diterbitkan. |
| Parent | Dashboard keluarga, kalendar, sejarah/resit, checkout Payment Gateway, pelan bayaran dan ansuran layak, sumbangan tambahan, perkongsian resit berjaya kepada guru. |
| Teacher | Rekod keluarga, kemajuan dan PDF kelas, dashboard PIBG, ranking, kunci API sendiri, kad/kutipan fizikal Jogathon jika dibenarkan. |
| Super teacher | Fungsi guru, pengurusan akaun guru dan perubahan nama murid yang dibenarkan. |
| PTA | Dashboard PIBG, rekod keluarga, kemajuan dan ranking; sesetengah operasi serta muat turun guru tidak terbuka. |
| System admin | Import dan rekonsiliasi, bil, penjaga/guru, penyelesaian manual, kewangan, kempen, tetapan, WhatsApp, API, audit, kalendar dan sandaran. |

Route, gate dan semakan pemilikan rekod pada pelayan menentukan kebenaran sebenar. Akaun berbilang peranan boleh bertukar ruang portal. Fungsi tertentu memerlukan data, konfigurasi atau queue worker yang aktif.

## Aliran ibu bapa dan bayaran

1. Cari murid di [halaman utama](/) atau [carian terperinci](/parent/search) mengikut nama, kelas atau telefon. Hasil dikelompokkan mengikut keluarga. Semak kod keluarga dan semua anak yang berkaitan.
2. Pilih keluarga atau buka [log masuk ibu bapa](/parent/login). Masukkan telefon, terima dan sahkan TAC. Nombor yang belum dipautkan diarahkan ke carian murid. Jemputan melalui pautan token juga tersedia jika dikeluarkan pentadbir.
3. Di dashboard, semak bil tahun semasa, jumlah diterima, baki, anak dan sejarah. Rekod/resit tahun lalu muncul apabila data sejarah tersedia.
4. Pilih bayar penuh atau ansuran 2/3 kali jika kempen aktif membenarkannya bagi keluarga tersebut. Kelayakan ansuran boleh dihadkan oleh tag sosial. Tanpa kempen aktif, kod hanya menawarkan bayar penuh. Pelan boleh ditukar sebelum bayaran berjaya, bukan sesudah ansuran dibayar.
5. Pilih jumlah penuh atau ansuran seterusnya, tambah sumbangan tambahan jika mahu, dan terus ke Payment Gateway. Aplikasi mencipta transaksi dan peruntukan berstatus pending. FPX dan DuitNow QR bergantung pada tetapan gerbang. Halaman kembali pelayar sahaja bukan bukti bayaran berjaya.
6. Callback atau semakan gerbang memadankan rujukan dan merekod bayaran berjaya secara idempotent. Ansuran mengurangkan baki, lalu status yuran menjadi partial atau paid. Percubaan gagal/belum selesai kekal berasingan dalam sejarah.
7. Buka ringkasan atau sejarah untuk resit web dan PDF. Pautan resit UUID boleh dikongsi; paparan awam menyamarkan maklumat peribadi. Notifikasi resit WhatsApp memerlukan nombor dan pembekal berfungsi. Parent boleh memasukkan makluman resit berjaya ke baris gilir guru kelas jika guru sasaran tersedia.

**Bayaran luar talian/manual:** Penjaga menyerahkan bukti mengikut proses sekolah. System admin membuka pengurusan penjaga, memilih bil, mengesahkan bukti, mengisi masa diterima, rujukan dan nota pengesahan. Tindakan ini melangsaikan **seluruh baki**, bukan ansuran tunai bebas. Ia mencipta transaksi manual berjaya, menggantikan percubaan gerbang terbuka, mengemas kini pelan dan menulis audit. Resit WhatsApp cuba dihantar jika nombor tersedia; kegagalan mesej tidak membatalkan bayaran. Penjaga tidak boleh menandakan bayaran manual sendiri.

## Aliran guru dan PIBG

1. Log masuk melalui akses guru/admin. Buka rekod keluarga atau kemajuan kelas untuk melihat murid, kod keluarga, status, bayaran dan baki mengikut skop peranan. Profil keluarga dan eksport bayaran disediakan.
2. Semak keluarga selesai, sebahagian dan belum bayar/dalam proses secara berasingan. PDF kelas memisahkan senarai telah bayar dan belum bayar; system admin boleh memuat turun arkib ZIP semua kelas.
3. Lihat ranking dan dashboard PIBG untuk pemantauan. Keluarga adik-beradik boleh muncul pada beberapa kelas, jadi jangan jumlahkan baris kelas sebagai jumlah keluarga unik sekolah.
4. System admin boleh pratonton mesej susulan kelas, queue mesej satu kelas atau pukal, memantau status serta mencuba semula notifikasi guru gagal. Padanan kelas/telefon dan tetapan guru menentukan penerima perkongsian resit.
5. Guru, super teacher dan admin boleh menjana atau membatalkan kunci API sendiri untuk carian status bayaran. Admin memantau penggunaan dan boleh membatalkan kunci dalam daftar pusat.

## Aliran pentadbir dan bendahari

1. Import murid, semak pendua, kod keluarga, kelas, status dan hubungan penjaga. Untuk peralihan tahun, muat naik CSV lama/semasa ke Reconcile, semak pratonton padanan dan rekod tidak sepadan, kemudian gunakan hasilnya. Sejarah bayaran lama diimport sebagai sejarah, bukan transaksi gerbang baharu.
2. Jana bil tahun berkenaan untuk kod keluarga aktif. Urus akaun penjaga, pautan murid, telefon dan akses; urus guru, kelas, peranan, jemputan onboarding dan pilihan notifikasi. Perubahan sensitif mempunyai audit yang berkaitan.
3. Tetapkan kempen bayaran (tempoh, penuh, 2/3 kali, tag sosial), FPX/QR dan akaun penguji. Semak keluarga yang layak sebelum mengumumkan ansuran.
4. Sahkan bukti dan guna penyelesaian manual di atas bagi bayaran luar portal. Semak transaksi berjaya, rujukan, peruntukan yuran/tambahan serta audit. Jangan selesaikan semula bil yang sudah penuh.
5. Gunakan Finance Accounting untuk lejar/ringkasan dan eksport. Laporan kelas, dashboard PIBG dan monitor corong bayaran membantu menyiasat percubaan tertunda/gagal. Monitor admin juga boleh menyemak status bil gerbang dan menyahaktifkan bil. Bezakan yuran diterima, tambahan dan baki.
6. Urus tetapan portal/SEO, tag sosial, QR, kalendar, log pelawat, akses API dan queue. Laman sandaran membolehkan cipta, muat naik, muat turun, pulih dan padam; semak sasaran pangkalan data sebelum operasi yang mengubah data.

## Jogathon dan kempen QR

- Kod mengandungi kempen Jogathon berasingan: admin mencipta kempen/sebab, import dan terbit peserta; guru yang dibenarkan mengurus kad serta kutipan fizikal; halaman awam kempen/peserta/QR menyokong sumbangan Payment Gateway berkonfigurasi sendiri. Paparan awam bergantung pada status penerbitan. Aktifkan kempen dan semak tetapan pada pemasangan sekolah masing-masing.
- Admin boleh mencipta/mengaktifkan kempen QR berlabel sumber dan medium, memuat turun imej QR atau poster PDF, serta melihat imbasan, bayaran dan penukaran. Semak atribusi kempen pada pemasangan sekolah masing-masing.

## Integrasi dan syarat pengaktifan

| Integrasi | Kegunaan dan syarat |
| --- | --- |
| Payment Gateway | Cipta bil, return/callback dan semakan transaksi; perlukan URL, kategori dan kunci sah. Jogathon menggunakan tetapan berasingan. |
| WhatsApp | TAC, resit, susulan kelas dan makluman guru melalui WaSender; TAC juga menyokong Twilio. Perlukan pembekal, kelayakan, nombor serta worker. Status queued bukan bukti mesej diterima. |
| API guru | GET /api/v1/payment-status/search memerlukan kunci guru; penggunaan dicatat. Endpoint notifikasi TAC/resit juga wujud dalam routes/api.php dan memerlukan konfigurasi integrasi yang selamat. |
| PWA, PDF, QR | Konfigurasi PWA, DomPDF dan penjana QR. Pemasangan PWA bergantung pada pelayar/peranti dan aset yang dibina. |

## Persediaan dan operasi

Laravel 13, Livewire 4, Flux UI, Tailwind 4, Vite 8 dan Pest 4 digunakan. composer.json menyatakan PHP ^8.3, tetapi pergantungan terkunci memerlukan **PHP 8.4 atau lebih baharu**. Sediakan Composer 2, Node.js yang serasi dengan Vite 8, sambungan PHP diperlukan, dan SQLite tempatan atau MySQL untuk operasi setara produksi.

```bash
git clone <repository-url> pibg-portal
cd pibg-portal
composer setup
composer dev
```

composer setup memasang pergantungan, menyalin .env.example jika perlu, menjana APP_KEY, menjalankan migrasi, npm install dan binaan. **Ia tidak mencipta fail SQLite**: buat database/database.sqlite dan tetapkan DB_CONNECTION=sqlite serta DB_DATABASE sebelum migrasi jika menggunakan SQLite. Semak .env sebelum arahan yang mengubah pangkalan data. composer dev menjalankan server, queue listener, pembaca log dan Vite.

Konfigurasikan APP_URL, pangkalan data, session/cache/queue, Payment Gateway, WhatsApp, identiti sekolah dan PWA melalui persekitaran hos. Adapter Payment Gateway semasa menggunakan pemboleh ubah `TOYYIBPAY_*`; Jogathon menggunakan `JOGATHON_TOYYIBPAY_*` secara berasingan. Jangan simpan kunci atau data peribadi dalam repositori. Penghantaran berbaris memerlukan queue worker. Semak pilihan arahan dengan php artisan list dan php artisan help.

```bash
composer lint:check
php artisan test
npm run build
```

composer test menjalankan semakan gaya dan ujian selepas config:clear; binaan frontend perlu dijalankan berasingan. Panduan Nginx, PHP-FPM, MySQL, Supervisor, migrasi, smoke test dan rollback ada dalam [dokumen penerbitan](docs/FIRST_LIVE_PUBLISH.md). Sahkan HTTPS, URL callback, queue worker dan sandaran sebelum operasi produksi. Fortify/2FA, middleware peranan, semakan pemilikan, kunci API dan audit melindungi aliran sensitif. Resit, eksport dan sandaran mungkin mengandungi data peribadi.

## Bukti dan had pengesahan

- Disemak: routes/web.php, routes/api.php, model/migrasi keluarga, pelan, transaksi dan peruntukan; servis bayaran/pelaporan; controller TAC, checkout, resit dan rekonsiliasi; gate peranan, .env.example serta ujian ciri. Ini mengesahkan fungsi source, bukan versi kod yang dipasang di produksi.
