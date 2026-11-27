# Runbook rilis observability Wave 1

Tanggal: 24 November 2026. [Hasil verifikasi](observability-release-verification-2026-11-24.md). Runbook ini disiapkan untuk operator; deployment production belum dijalankan oleh agent.

## Jalur deployment yang didukung

Gunakan stack yang sudah diprovisikan dengan container `partner_php` dan `partner_nginx`, project di `/var/www/html` dalam container. Nama service pada Compose lokal adalah php/nginx; nama container berbeda dari nama service.

`docker-compose.prod.yml` pada baseline repository tidak valid: partner_nginx tidak mempunyai image/build, dan file tidak melengkapi stack production. Menggabungkannya dengan Compose utama juga belum menjadi konfigurasi deployment yang valid. Jangan memakai file tersebut untuk recreate stack pada rilis ini. Runbook menggunakan container yang sudah berjalan; bootstrap infrastruktur baru memerlukan pembenahan Compose tersendiri.

Konfigurasi Nginx lokal aktif memakai `docker/nginx/default.conf`, sedangkan template yang tracked adalah `docker/nginx/default.conf.template`. File default.conf dan Dockerfile kanonik lokal diabaikan oleh .gitignore. Pastikan provisioning/image yang dipakai server tersedia; pull repository saja tidak menjamin kedua file lokal tersebut muncul pada server baru. Tidak ada rebuild image yang diperlukan oleh perubahan Composer/dependency pada pekerjaan observability ini.

## Gate sebelum deployment

1. Commit/review seluruh perubahan yang akan dirilis, termasuk file listener/support/test/script yang baru. Checkout pekerjaan saat ini masih memiliki perubahan belum di-commit; jangan memperlakukan SHA baseline sebagai paket rilis perubahan tersebut.
2. Tetapkan target_release dan previous_release berupa SHA yang dapat dipulihkan. Pastikan deployment tree bersih dan `.env` server tetap dipertahankan.
3. Backup database sesuai mekanisme server yang berlaku dan pastikan koneksi efektif menunjuk database yang dituju. Jangan mencetak password, app key, atau seluruh config.
4. Pastikan window maintenance serta akses operator tersedia. Simpan hasil pemeriksaan dan SHA rilis di catatan deployment.

Contoh preflight read-only pada server, dari direktori project:

```sh
git status --short
git rev-parse HEAD
docker inspect partner_php --format '{{.Config.Image}} | {{.Config.WorkingDir}}'
docker exec --user www-data partner_php sh -c 'id; test -w storage; test -w bootstrap/cache'
docker exec partner_nginx nginx -t
docker exec --user www-data partner_php php artisan migrate:status
docker exec --user www-data partner_php php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $name=config("database.default"); $db=config("database.connections.".$name); echo json_encode(["connection"=>$name,"host"=>$db["host"]??null,"database"=>$db["database"]??null]),PHP_EOL;'
```

Hentikan proses jika container/path, izin folder, atau koneksi database berbeda dari target yang disetujui. Prasyarat migration legacy harus sudah ada; runbook ini bukan pengganti instalasi seluruh schema aplikasi pada database kosong.

## Terapkan kode dan expansion

Contoh berikut dijalankan operator setelah target release ditetapkan dan working tree deployment bersih. Sesuaikan direktori host dengan checkout server. Jangan menggunakan perintah switch ini pada workspace development yang masih berisi pekerjaan belum disimpan.

```sh
set -euo pipefail
cd /var/www/html/partner-management
: "${target_release:?Isi SHA rilis yang sudah direview}"
test -z "$(git status --porcelain)"
previous_release="$(git rev-parse HEAD)"
printf 'previous_release=%s\n' "$previous_release"
git rev-parse --verify "${target_release}^{commit}"

docker exec --user www-data partner_php php artisan down --retry=60
docker exec --user www-data partner_php php artisan event:clear
docker exec --user www-data partner_php php artisan config:clear
docker exec --user www-data partner_php php artisan route:clear
docker exec --user www-data partner_php php artisan view:clear

git switch --detach "$target_release"

docker exec --user www-data partner_php php artisan config:clear
docker exec --user www-data partner_php php artisan event:clear
docker exec --user www-data partner_php php artisan route:clear
docker exec --user www-data partner_php php artisan view:clear
docker exec --user www-data partner_php php artisan migrate --path=database/migrations/2026_11_05_000002_expand_observability_foundation.php --force
docker exec --user www-data partner_php php artisan config:cache
docker exec --user www-data partner_php php artisan event:cache
docker exec --user www-data partner_php php artisan view:cache
docker exec --user www-data partner_php php artisan event:list --event=RequestHandled
docker restart partner_php
docker exec --user www-data partner_php php artisan up
```

Ambil kode/release artifact yang disetujui melalui mekanisme deployment server sebelum switch. Jangan melanjutkan command berikutnya jika command sebelumnya gagal; tetap dalam maintenance sampai masalah diselesaikan atau kode dipulihkan. previous_release harus disimpan dalam catatan deployment sebelum terminal ditutup.

Cache dibangun dalam container sebagai user PHP, sehingga path cache sesuai runtime container. Event cache harus memuat RecordRequestTelemetry untuk RequestHandled. Route cache lama dibersihkan; runbook ini tidak mengharuskan membangun route cache baru. Session, rate-limit, dan cache bisnis tidak di-flush secara umum.

Maintenance tanpa opsi render tetap melalui kernel dan dapat menghasilkan telemetry 503. Maintenance yang dipra-render melalui storage/framework/maintenance.php berjalan sebelum kernel dan berada di luar pencatatan aplikasi.

Jika migration sudah applied, perubahan down non-destruktif tidak memerlukan forward DDL tambahan. Periksa status dan jangan menjalankan migration historis lain yang tidak termasuk rilis ini secara tidak sengaja.

## Smoke test melalui URL production

Gunakan URL deployment sebenarnya, termasuk prefix reverse proxy. Contoh hostname mengikuti konteks aplikasi; validasi TLS, routing prefix, dan header outer proxy tetap harus dilakukan operator pada server production.

```sh
base_url='https://ict.pralon.com/partner-management'
verification_id="$(docker exec --user www-data partner_php php -r 'require "vendor/autoload.php"; echo Illuminate\Support\Str::uuid();')"
header_file="$(mktemp)"
curl --silent --show-error --user-agent 'PartnerObservabilityCheck/1.0' \
  --header "X-Request-ID: $verification_id" \
  --dump-header "$header_file" --output /dev/null --write-out 'HTTP %{http_code}\n' \
  "$base_url/login"
awk 'tolower($0) ~ /^(http\/|x-request-id:|retry-after:)/ {print}' "$header_file"
```

User-Agent curl default termasuk daftar blokir aplikasi; gunakan User-Agent probe di atas. Jangan memakai follow-redirect untuk membandingkan satu ID/row dengan respons awal. Header dump juga dapat memuat Set-Cookie: simpan lokal dengan izin mktemp dan hanya tampilkan field yang dipilih.

Cari row dengan UUID yang sama, menggunakan query berparameter dan field terbatas:

```sh
docker exec --user www-data --env OBS_VERIFY_REQUEST_ID="$verification_id" partner_php php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $id=getenv("OBS_VERIFY_REQUEST_ID"); if (!Illuminate\Support\Str::isUuid($id)) exit(1); $rows=Illuminate\Support\Facades\DB::table("request_logs")->where("request_id",$id)->get(["request_id","method","route_name","status_code","actor_type","duration_ms","response_size"]); echo json_encode(["count"=>$rows->count(),"rows"=>$rows]),PHP_EOL;'
```

Untuk login GET, harapkan HTTP 200, satu header X-Request-ID yang cocok, dan satu row telemetry status 200. Pastikan request 404 lain juga memiliki header/status yang cocok. Uji halaman authenticated dengan sesi operator untuk memeriksa actor user; jangan menyalin cookie ke tiket atau log diagnostik.

Lakukan satu probe blokir yang diketahui bila prosedur operasional memperbolehkan security notification sintetis. Pastikan UUID cocok pada blocked_requests.extra, message notifications, dan file security harian. Jangan membanjiri endpoint untuk menguji rate limit production; skenario tersebut sudah tersedia pada runner terisolasi.

## Log dan batas cakupan server

- security-YYYY-MM-DD.log merupakan satu jalur security file; default retensi 30 file harian, bukan pruning DB. [Kontrak retensi](observability-security-events.md).
- Request yang ditolak Nginx sebelum PHP dan maintenance pra-render tidak memiliki telemetry aplikasi. Gunakan diagnostic proxy untuk batas tersebut.
- Redaksi telemetry aplikasi tidak mengubah access/error log Nginx atau outer proxy. Template Nginx belum mendefinisikan redaksi target URL untuk log server. Periksa akses, retensi, dan penanganan URL/token pada kebijakan log server sebelum menyatakan keseluruhan pipeline log aman untuk production.
- Fixture lokal menguji template root-path dan HTTP internal. TLS eksternal, prefix /partner-management, konfigurasi proxy tambahan, volume server, dan kebijakan backup/retensi production belum dibuktikan oleh pengujian lokal.

## Rollback aplikasi

Pulihkan SHA aplikasi yang kompatibel sambil mempertahankan schema expansion. Bersihkan cache event/config saat kode baru masih tersedia agar cache tidak merujuk kelas yang hilang setelah switch.

```sh
set -euo pipefail
: "${previous_release:?Isi SHA aplikasi kompatibel dari catatan deployment}"
test -z "$(git status --porcelain)"
docker exec --user www-data partner_php php artisan down --retry=60
docker exec --user www-data partner_php php artisan event:clear
docker exec --user www-data partner_php php artisan config:clear
docker exec --user www-data partner_php php artisan route:clear
docker exec --user www-data partner_php php artisan view:clear
git switch --detach "$previous_release"
docker exec --user www-data partner_php php artisan config:clear
docker exec --user www-data partner_php php artisan event:clear
docker exec --user www-data partner_php php artisan route:clear
docker exec --user www-data partner_php php artisan view:clear
docker exec --user www-data partner_php php artisan config:cache
docker exec --user www-data partner_php php artisan event:cache
docker exec --user www-data partner_php php artisan view:cache
docker restart partner_php
docker exec --user www-data partner_php php artisan up
```

Jalankan ulang smoke test terhadap kontrak versi yang dipulihkan. Tidak ada migrate:rollback pada jalur ini; data audit dan kolom tambahan tetap ada. Implementasi down pada revisi lama masih bisa destruktif, sehingga jangan menjadikannya cara mengembalikan schema. [Kontrak rollback](observability-schema-rollback.md).

## Jalankan ulang gate lokal

```sh
APP_CONFIG_CACHE=/tmp/partner-no-config-cache.php DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test
bash scripts/test-observability-migrations.sh
bash scripts/test-observability-release.sh
git diff --check
```

Runner release membuat MySQL, PHP-FPM, Nginx, cache, dan storage sementara. Tidak ada port host atau jaringan eksternal; project mounted read-only, default environment source berada di /qa, sehingga .env project tidak dimuat. User PHP-FPM membangun cache dan menulis storage sendiri. Seluruh container/volume test dibersihkan sesudah pengujian. Image yang tersedia secara lokal digunakan dengan pull never; tidak ada install dependency otomatis.
