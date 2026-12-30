# rdb-agent

Agent kecil (binary statis, Linux x86_64/aarch64) untuk database yang pemiliknya
tidak mau memberikan kredensial ke Remote Database Backup (RDB).

Agent dipasang di server pemilik database. Ia menanyakan jadwal ke RDB setiap
menit, menjalankan `mariadb-dump`/`mysqldump` atau `pg_dump` secara lokal,
mengompres (gzip), opsional mengenkripsi dengan [age](https://age-encryption.org),
lalu mengirim file ke RDB. Kredensial database tidak pernah keluar dari server itu.
RDB tetap mengurus retensi, salinan ke S3/Google Drive, riwayat, dan alert bila
backup terjadwal tidak masuk.

## Alur

1. Di RDB: buat database dengan tipe **Agent (push, tanpa kredensial)**, pilih
   jenis database dan jadwal, simpan.
2. Di halaman edit database: **Agent > Buat token agent**. Token tampil sekali
   bersama perintah instalasi.
3. Di server database (sebagai root):

```sh
curl -fsSL -o /usr/local/bin/rdb-agent \
  https://github.com/rupadana/remote-database-backup/releases/latest/download/rdb-agent-x86_64-linux
chmod +x /usr/local/bin/rdb-agent

rdb-agent init --server https://rdb.example.com --token rdb_xxx
# isi [database] di /etc/rdb-agent/config.toml
rdb-agent check            # tes koneksi ke RDB dan ke database
rdb-agent backup           # opsional: backup sekali sekarang
rdb-agent install-service  # systemd: rdb-agent run
```

Untuk ARM pakai `rdb-agent-aarch64-linux`. Checksum ada di `SHA256SUMS` pada release.

## Perintah

- `init --server URL --token TOKEN [--force]` membuat config (mode 0600).
- `check` mengecek token ke server dan kredensial dengan dump struktur saja.
- `backup` dump dan kirim sekarang, terlepas dari jadwal.
- `run` loop: cek `/api/agent/config`, backup saat `backup_due` true. Server
  menentukan kapan waktunya (jadwal cron di RDB atau tombol **Backup Now**),
  jadi jadwal bisa diubah dari RDB tanpa menyentuh server pemilik. Jika server
  pemilik mati melewati jadwal, backup dikejar saat agent hidup lagi.
- `install-service` memasang `/etc/systemd/system/rdb-agent.service`.

Semua perintah menerima `-c/--config PATH` (default `/etc/rdb-agent/config.toml`).

## User database khusus backup

Tidak perlu user admin. Contoh MySQL/MariaDB:

```sql
CREATE USER 'rdb_backup'@'localhost' IDENTIFIED BY '...';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES ON nama_db.* TO 'rdb_backup'@'localhost';
```

PostgreSQL: user dengan `pg_read_all_data` (PG 14+) atau hak `SELECT` pada tabelnya.

## Enkripsi (opsional)

Jika isi data juga tidak boleh terbaca oleh pengelola RDB:

```sh
age-keygen -o rdb-backup-key.txt      # simpan private key ini di tempat aman milik Anda
age-keygen -y rdb-backup-key.txt      # public key, isi ke config:
```

```toml
[encryption]
recipients = ["age1..."]
```

File di RDB menjadi `.sql.gz.age`. Restore: `age -d -i rdb-backup-key.txt file.sql.gz.age | gunzip | mysql nama_db`.
Kunci hilang berarti backup tidak bisa dibuka.

## API (untuk referensi)

- `GET /api/agent/config` (Bearer token) -> `name, engine, structure_only_tables, cron, backup_due, poll_interval`
- `PUT /api/agent/backups` (Bearer token), body = file mentah, header
  `X-Checksum-Sha256` (wajib) dan `X-Backup-Extension: sql.gz | sql.gz.age`. -> 201

## Build & rilis

```sh
cd agent && cargo test && cargo build --release --target x86_64-unknown-linux-musl
```

GitHub Actions (`.github/workflows/agent.yml`) mem-build binary musl statis untuk
x86_64 dan aarch64 di setiap perubahan `agent/`. Rilis: naikkan `version` di
`agent/Cargo.toml`, lalu push tag yang sama, misalnya `git tag agent-v0.1.0 && git push origin agent-v0.1.0`.
