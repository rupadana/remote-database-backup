use anyhow::{Context, Result, bail};
use serde::Deserialize;
use std::fs;
use std::io::Write;
use std::os::unix::fs::{OpenOptionsExt, PermissionsExt};
use std::path::{Path, PathBuf};

pub const DEFAULT_PATH: &str = "/etc/rdb-agent/config.toml";

#[derive(Debug, Deserialize)]
pub struct Config {
    /// Base URL of the Remote Database Backup app, e.g. https://rdb.example.com
    pub server: String,
    /// Agent token from the database page ("Agent" > "Buat token agent")
    pub token: String,
    /// Where dumps are written before upload (default: system temp dir)
    pub work_dir: Option<PathBuf>,
    pub database: DatabaseConfig,
    #[serde(default)]
    pub encryption: Option<EncryptionConfig>,
}

#[derive(Debug, Deserialize)]
pub struct DatabaseConfig {
    #[serde(default = "default_host")]
    pub host: String,
    pub port: Option<u16>,
    /// Unix socket (MySQL); used instead of host/port when set
    pub socket: Option<String>,
    pub username: String,
    #[serde(default)]
    pub password: String,
    pub database: String,
    /// Override the dump binary (default: mariadb-dump/mysqldump or pg_dump from PATH)
    pub dump_command: Option<String>,
    /// Extra arguments appended to the dump command
    #[serde(default)]
    pub extra_args: Vec<String>,
}

#[derive(Debug, Deserialize)]
pub struct EncryptionConfig {
    /// age public keys (age1...). The server only ever sees the encrypted file.
    pub recipients: Vec<String>,
}

fn default_host() -> String {
    "127.0.0.1".into()
}

impl Config {
    pub fn load(path: &Path) -> Result<Self> {
        let meta = fs::metadata(path)
            .with_context(|| format!("config tidak ditemukan: {}", path.display()))?;

        if meta.permissions().mode() & 0o077 != 0 {
            eprintln!(
                "peringatan: {} bisa dibaca user lain; jalankan: chmod 600 {}",
                path.display(),
                path.display()
            );
        }

        let text = fs::read_to_string(path)?;
        let config: Config = toml::from_str(&text)
            .with_context(|| format!("config tidak valid: {}", path.display()))?;

        if config.token.trim().is_empty() || config.server.trim().is_empty() {
            bail!("server dan token wajib diisi di {}", path.display());
        }

        Ok(config)
    }

    pub fn server_url(&self, path: &str) -> String {
        format!(
            "{}/{}",
            self.server.trim_end_matches('/'),
            path.trim_start_matches('/')
        )
    }

    pub fn work_dir(&self) -> PathBuf {
        self.work_dir.clone().unwrap_or_else(std::env::temp_dir)
    }
}

/// Write a config template (0600) with server and token filled in.
pub fn write_template(path: &Path, server: &str, token: &str, force: bool) -> Result<()> {
    if path.exists() && !force {
        bail!("{} sudah ada (pakai --force untuk menimpa)", path.display());
    }

    if let Some(dir) = path.parent() {
        fs::create_dir_all(dir)?;
        fs::set_permissions(dir, fs::Permissions::from_mode(0o700))?;
    }

    let body = format!(
        r#"# rdb-agent: dump database lokal dan kirim ke Remote Database Backup.
# Kredensial di file ini tidak pernah dikirim ke server.

server = "{server}"
token = "{token}"
# work_dir = "/var/lib/rdb-agent"   # tempat file dump sementara (default: /tmp)

[database]
host = "127.0.0.1"
# port = 3306                      # default 3306 (MySQL) / 5432 (PostgreSQL)
# socket = "/run/mysqld/mysqld.sock"
username = "backup"
password = ""
database = "nama_database"
# dump_command = "/usr/bin/mariadb-dump"
# extra_args = ["--routines"]

# Opsional: enkripsi dump dengan age sebelum dikirim. Server hanya menyimpan
# file terenkripsi; restore butuh private key milik Anda (age -d -i key.txt).
# [encryption]
# recipients = ["age1..."]
"#
    );

    let mut file = fs::OpenOptions::new()
        .write(true)
        .create(true)
        .truncate(true)
        .mode(0o600)
        .open(path)?;
    file.write_all(body.as_bytes())?;
    fs::set_permissions(path, fs::Permissions::from_mode(0o600))?;

    Ok(())
}
