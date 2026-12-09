# Whoofstudio AI Job Hunting Agent

Hybrid CLI/Cron PHP agent untuk menemukan permintaan proyek publik, menyaring kecocokan dengan Gemini atau OpenAI, lalu mengirim ringkasan dan draf pitching ke Telegram. Sumbernya mencakup Google Alerts RSS, Google Search melalui Edge, Brave Search API opsional, serta Threads Keyword Search API opsional. Pencarian web mencakup Instagram, Threads, LinkedIn, X, Projects.co.id, Sribu, Upwork, dan Freelancer. Agent hanya membuat laporan; DM, komentar, dan lamaran tidak pernah dikirim otomatis.

## Persyaratan

- PHP CLI 8.2 atau lebih baru dengan ekstensi `curl`, `pdo_sqlite`, dan `SimpleXML`
- Node.js 18 atau lebih baru dan Microsoft Edge
- API key Gemini (default) atau OpenAI
- Telegram Bot Token dan Chat ID tujuan
- URL RSS Google Alerts (opsional, tetapi disarankan)

Periksa PHP dan modul:

```powershell
& 'C:\xampp\php\php.exe' -v
& 'C:\xampp\php\php.exe' -m
node --version
```

Pastikan modul PHP menampilkan `curl`, `PDO`, `pdo_sqlite`, `SimpleXML`, dan `libxml`.

## 1. Siapkan Google Alerts RSS

1. Buka [Google Alerts](https://www.google.com/alerts).
2. Buat alert untuk pencarian platform dan keyword, misalnya:
   - `site:threads.net "butuh video editor" (Malang OR Batu OR Singosari OR remote)`
   - `site:linkedin.com/posts "freelance videographer" (Malang OR Batu OR Singosari OR remote)`
   - `site:instagram.com "jasa foto produk" Indonesia`
   - `site:projects.co.id/public/browse_projects "video editor"`
3. Pilih **Show options** → **Deliver to: RSS feed** → **Create Alert**.
4. Salin alamat feed RSS dari ikon RSS Google Alerts. Masukkan URL itu lewat wizard konfigurasi pada bagian berikutnya; feed URL bersifat privat, jangan bagikan lewat chat.

Buat alert tambahan untuk kata kunci pada `browser_sources.json` yang ingin dipantau. Feed ini tetap dipakai sebagai fallback jika API atau hasil pencarian browser tidak tersedia.

## 2. Siapkan konektor pencarian

Jalankan **Tasks: Run Task** → **Configure Whoofstudio Agent**. Wizard sekarang menerima dua koneksi opsional:

- **Brave Search API key**: pencarian web terstruktur untuk sumber publik yang terdaftar di `browser_sources.json`. Agent membatasi jumlah query per siklus dan merotasi kata kunci.
- **Threads API Access Token**: pencarian posting publik terbaru berdasarkan kata kunci. Token harus memiliki izin `threads_basic` dan `threads_keyword_search`; izin pencarian publik memerlukan persetujuan Meta. Buat/gunakan token lewat Meta Developer Tools, lalu masukkan langsung ke wizard lokal—jangan kirim token lewat chat. Batas default agent adalah 12 query per siklus.

Threads API tidak diperlukan untuk sumber lain. Instagram dan LinkedIn dicari melalui hasil web publik/terindeks serta Google Alerts: API Instagram resmi berfokus pada akun profesional yang dihubungkan pemiliknya, sementara akses API LinkedIn tertentu memerlukan persetujuan. Halaman yang privat, tidak terindeks, atau meminta login tidak menjadi sumber yang dijanjikan.

Untuk mengisi key dari panel profil agent di `DEMO 23.html` dan menguji koneksi, jalankan `start_integration_service.bat` di folder project ini. Biarkan jendela terminalnya terbuka, lalu buka kembali panel profil agent. Service hanya mendengarkan di `127.0.0.1:47832`; panel mengirim key langsung ke service, bukan ke `localStorage`. Key disimpan di `credentials.local.json` agar CLI job hunter dapat memakainya juga. File ini diabaikan Git tetapi berupa teks biasa di komputer lokal—lindungi akun Windows dan jangan bagikan.

Install dependency Browser Agent lokal bila belum tersedia:

```powershell
npm install
```

Browser Agent mencari hasil publik 24 jam terakhir dan merotasi sumber/kata kunci dari `browser_sources.json`. Browser dibuka dalam sesi sementara tanpa profil login tersimpan. Jika Google menampilkan pemeriksaan traffic atau halaman meminta login, agent tidak melewati pemeriksaan tersebut dan menggunakan cuplikan hasil pencarian jika tersedia.

## 3. Kredensial dan pengaturan

Di VS Code tekan `Ctrl+Shift+P` → pilih **Tasks: Run Task** → **Configure Whoofstudio Agent**. Wizard terminal lokal meminta provider AI, API key, Telegram Bot Token/Chat ID, token Threads dan key Brave (opsional), serta URL RSS Google Alerts. Input secret ditampilkan sebagai `*`; URL RSS dapat dipisahkan dengan titik koma. Tekan Enter pada secret yang sudah tersimpan untuk mempertahankannya, atau ketik `-` untuk menghapus.

Wizard menyimpan konfigurasi lokal di `credentials.local.json`, yang diabaikan oleh Git. File itu berisi nilai secret dalam bentuk teks biasa di komputer Anda, jadi lindungi akun Windows dan jangan bagikan file tersebut. Alternatif manual: salin `config.example.php` ke `config.php`, lalu isi `$localCredentials` dan `google_alerts_rss_urls`.

- `GEMINI_API_KEY` (default AI)
- `OPENAI_API_KEY` dan `AI_PROVIDER=openai` (opsional)
- `TELEGRAM_BOT_TOKEN`
- `TELEGRAM_CHAT_ID`
- `THREADS_ACCESS_TOKEN` dan `BRAVE_SEARCH_API_KEY` (opsional; dapat disimpan lewat wizard)
- `GEMINI_MODEL` / `OPENAI_MODEL` (opsional)
- `NODE_COMMAND` (opsional, jika Node.js tidak ada di `PATH`)

Tambahkan bot Telegram ke chat/grup tujuan. Untuk grup, Chat ID biasanya bernilai negatif. Key nyata tidak disertakan dalam source; `config.php` diabaikan oleh Git.

## Menjalankan manual

Dari Terminal VS Code pada folder proyek:

```powershell
& 'C:\xampp\php\php.exe' .\run_agent.php
```

Jika PHP dan Node tersedia di `PATH`, alternatifnya:

```powershell
php run_agent.php
```

Alur sekali jalan: retry notifikasi tertunda → scan sumber web publik → query Threads/Brave jika kredensial opsional tersedia → baca RSS Alerts → deduplikasi → filter AI → simpan SQLite → kirim notifikasi Telegram. Pada run pertama, database dibuat otomatis dari `schema.sql`. Postingan tidak valid juga disimpan agar tidak dianalisis berulang. Bila Telegram gagal, lead disimpan sebagai `pending` dan dicoba lagi pada run berikutnya.

## Task Scheduler setiap 2 jam

1. Jalankan `npm install` dan uji perintah manual di atas terlebih dahulu.
2. Di **Task Scheduler** → **Create Basic Task**, beri nama `Whoofstudio Job Hunting Agent`.
3. Pilih trigger **Daily**, lalu pada **Properties** → **Triggers** → **Edit**, aktifkan **Repeat task every: 2 hours** dan **Indefinitely**.
4. Pada tab **Actions**, pilih **Start a program**:
   - **Program/script:** `C:\xampp\php\php.exe` (sesuaikan lokasi PHP)
   - **Add arguments:** `"G:\AI AGENT\AGENT 6\run_agent.php"` (sesuaikan folder proyek)
   - **Start in:** folder proyek, misalnya `G:\AI AGENT\AGENT 6`
5. Pilih **Run only when user is logged on** agar jendela Edge Browser Agent dapat berjalan.
6. Pilih **Run** untuk menguji task. Script memiliki file lock agar dua run tidak tumpang tindih.
Google Alerts, indeks web, dan hasil Brave tidak real-time, sehingga postingan bisa terlambat atau tidak terindeks. Browser Agent hanya membaca halaman publik yang dapat diakses tanpa login dan tidak melakukan like, komentar, DM, lamaran, login otomatis, atau bypass challenge.
