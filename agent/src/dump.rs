use crate::config::{Config, DatabaseConfig};
use anyhow::{Context, Result, anyhow, bail};
use flate2::Compression;
use flate2::write::GzEncoder;
use sha2::{Digest, Sha256};
use std::fs;
use std::io::{self, BufWriter, Read, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::path::PathBuf;
use std::process::{Command, Stdio};
use std::str::FromStr;
use std::thread;

pub struct DumpFile {
    pub path: PathBuf,
    pub extension: &'static str,
    pub sha256: String,
    pub size: u64,
}

impl Drop for DumpFile {
    fn drop(&mut self) {
        let _ = fs::remove_file(&self.path);
    }
}

/// Build the dump command. The password goes through the environment, never argv.
pub fn command(
    engine: &str,
    db: &DatabaseConfig,
    structure_only: &[String],
    schema_only: bool,
) -> Result<Command> {
    let mut cmd = match engine {
        "mysql" => {
            let bin = db.dump_command.clone().unwrap_or_else(|| {
                if which("mariadb-dump") {
                    "mariadb-dump".into()
                } else {
                    "mysqldump".into()
                }
            });
            let mut cmd = Command::new(bin);
            cmd.arg(format!("--user={}", db.username));

            match &db.socket {
                Some(socket) => {
                    cmd.arg(format!("--socket={socket}"));
                }
                None => {
                    cmd.arg(format!("--host={}", db.host));
                    cmd.arg(format!("--port={}", db.port.unwrap_or(3306)));
                }
            }

            // --hex-blob keeps the dump valid UTF-8; --single-transaction gives
            // a consistent InnoDB snapshot without locking the live database.
            cmd.args(["--hex-blob", "--single-transaction", "--quick"]);

            if schema_only {
                cmd.arg("--no-data");
            }

            for table in structure_only {
                cmd.arg(format!("--ignore-table-data={}.{}", db.database, table));
            }

            cmd.env("MYSQL_PWD", &db.password);
            cmd.args(&db.extra_args);
            cmd.arg(&db.database);
            cmd
        }
        "postgresql" => {
            let bin = db.dump_command.clone().unwrap_or_else(|| "pg_dump".into());
            let mut cmd = Command::new(bin);
            cmd.arg(format!(
                "--host={}",
                db.socket.as_deref().unwrap_or(&db.host)
            ));
            cmd.arg(format!("--port={}", db.port.unwrap_or(5432)));
            cmd.arg(format!("--username={}", db.username));
            cmd.arg("--no-password");

            if schema_only {
                cmd.arg("--schema-only");
            }

            for table in structure_only {
                cmd.arg(format!("--exclude-table-data={table}"));
            }

            cmd.env("PGPASSWORD", &db.password);
            cmd.args(&db.extra_args);
            cmd.arg(format!("--dbname={}", db.database));
            cmd
        }
        other => bail!("jenis database tidak dikenal dari server: {other}"),
    };

    cmd.stdin(Stdio::null())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped());

    Ok(cmd)
}

fn which(bin: &str) -> bool {
    std::env::var_os("PATH")
        .map(|paths| std::env::split_paths(&paths).any(|dir| dir.join(bin).is_file()))
        .unwrap_or(false)
}

/// Run the dump tool and fail with its stderr when it exits non-zero.
fn run_into(mut cmd: Command, sink: &mut dyn Write) -> Result<()> {
    let program = cmd.get_program().to_string_lossy().into_owned();
    let mut child = cmd
        .spawn()
        .with_context(|| format!("tidak bisa menjalankan {program} (sudah terpasang?)"))?;

    let mut stderr = child.stderr.take().expect("stderr piped");
    let err_reader = thread::spawn(move || {
        let mut buf = String::new();
        let _ = stderr.read_to_string(&mut buf);
        buf
    });

    let mut stdout = child.stdout.take().expect("stdout piped");
    let copied = io::copy(&mut stdout, sink);

    let status = child.wait()?;
    let stderr = err_reader.join().unwrap_or_default();

    if !status.success() {
        bail!("{program} gagal ({status}): {}", stderr.trim());
    }

    copied.with_context(|| format!("gagal menulis output {program}"))?;

    Ok(())
}

/// Check the credentials with a schema-only dump that is thrown away.
pub fn check(engine: &str, db: &DatabaseConfig) -> Result<()> {
    run_into(command(engine, db, &[], true)?, &mut io::sink())
}

/// Hashes everything written through it, so the checksum covers the exact uploaded bytes.
struct HashingWriter<W: Write> {
    inner: W,
    hasher: Sha256,
    written: u64,
}

impl<W: Write> Write for HashingWriter<W> {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        let n = self.inner.write(buf)?;
        self.hasher.update(&buf[..n]);
        self.written += n as u64;
        Ok(n)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.inner.flush()
    }
}

/// dump | gzip [| age] > work_dir/<file>
pub fn create(config: &Config, engine: &str, structure_only: &[String]) -> Result<DumpFile> {
    let dir = config.work_dir();
    fs::create_dir_all(&dir).with_context(|| format!("tidak bisa membuat {}", dir.display()))?;

    let recipients = recipients(config)?;
    let extension = if recipients.is_empty() {
        "sql.gz"
    } else {
        "sql.gz.age"
    };
    let path = dir.join(format!(
        "rdb-agent-{}-{}.{extension}",
        std::process::id(),
        unix_now()
    ));

    let file = fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .open(&path)?;
    // Removed on every exit path from here on, including errors
    let mut dump = DumpFile {
        path: path.clone(),
        extension,
        sha256: String::new(),
        size: 0,
    };

    let mut hashing = HashingWriter {
        inner: BufWriter::new(file),
        hasher: Sha256::new(),
        written: 0,
    };
    let cmd = command(engine, &config.database, structure_only, false)?;

    if recipients.is_empty() {
        let mut gz = GzEncoder::new(&mut hashing, Compression::default());
        run_into(cmd, &mut gz)?;
        gz.finish()?;
    } else {
        let encryptor = age::Encryptor::with_recipients(recipients.iter().map(|r| r.as_ref()))
            .map_err(|e| anyhow!("enkripsi age gagal: {e}"))?;
        let mut encrypted = encryptor.wrap_output(&mut hashing)?;
        {
            let mut gz = GzEncoder::new(&mut encrypted, Compression::default());
            run_into(cmd, &mut gz)?;
            gz.finish()?;
        }
        encrypted.finish()?;
    }

    hashing.flush()?;
    dump.size = hashing.written;
    dump.sha256 = hex::encode(hashing.hasher.finalize());
    hashing
        .inner
        .into_inner()
        .map_err(|e| e.into_error())?
        .sync_all()?;

    if dump.size == 0 {
        bail!("hasil dump kosong");
    }

    Ok(dump)
}

/// age public keys: post-quantum (age1pq1...) or classic X25519 (age1...),
/// so keys made by any age version work.
fn recipients(config: &Config) -> Result<Vec<Box<dyn age::Recipient>>> {
    let Some(enc) = &config.encryption else {
        return Ok(vec![]);
    };

    enc.recipients
        .iter()
        .map(|r| parse_recipient(r.trim()))
        .collect()
}

#[allow(deprecated)]
fn parse_recipient(key: &str) -> Result<Box<dyn age::Recipient>> {
    if let Ok(r) = age::pq::Recipient::from_str(key) {
        return Ok(Box::new(r));
    }

    age::x25519::Recipient::from_str(key)
        .map(|r| Box::new(r) as Box<dyn age::Recipient>)
        .map_err(|e| anyhow!("recipient age tidak valid ({key}): {e}"))
}

fn unix_now() -> u64 {
    std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn db() -> DatabaseConfig {
        DatabaseConfig {
            host: "10.0.0.5".into(),
            port: Some(3307),
            socket: None,
            username: "backup".into(),
            password: "s3cr3t p@ss".into(),
            database: "app".into(),
            dump_command: Some("mariadb-dump".into()),
            extra_args: vec![],
        }
    }

    fn args(cmd: &Command) -> Vec<String> {
        cmd.get_args()
            .map(|a| a.to_string_lossy().into_owned())
            .collect()
    }

    fn env(cmd: &Command, key: &str) -> Option<String> {
        cmd.get_envs()
            .find(|(k, _)| *k == key)
            .and_then(|(_, v)| v.map(|v| v.to_string_lossy().into_owned()))
    }

    #[test]
    fn mysql_password_goes_through_env_not_argv() {
        let cmd = command("mysql", &db(), &["logs".into()], false).unwrap();
        let args = args(&cmd);

        assert!(args.iter().all(|a| !a.contains("s3cr3t")));
        assert_eq!(env(&cmd, "MYSQL_PWD").as_deref(), Some("s3cr3t p@ss"));
        assert!(args.contains(&"--hex-blob".into()));
        assert!(args.contains(&"--port=3307".into()));
        assert!(args.contains(&"--ignore-table-data=app.logs".into()));
        assert_eq!(args.last().map(String::as_str), Some("app"));
    }

    #[test]
    fn postgres_skips_data_of_structure_only_tables() {
        let mut db = db();
        db.dump_command = None;
        db.port = None;
        let cmd = command("postgresql", &db, &["logs".into()], false).unwrap();
        let args = args(&cmd);

        assert_eq!(cmd.get_program(), "pg_dump");
        assert!(args.contains(&"--port=5432".into()));
        assert!(args.contains(&"--exclude-table-data=logs".into()));
        assert!(args.contains(&"--no-password".into()));
        assert!(args.iter().all(|a| !a.contains("s3cr3t")));
        assert_eq!(env(&cmd, "PGPASSWORD").as_deref(), Some("s3cr3t p@ss"));
    }

    #[test]
    fn check_dumps_schema_only() {
        assert!(args(&command("mysql", &db(), &[], true).unwrap()).contains(&"--no-data".into()));
        assert!(
            args(&command("postgresql", &db(), &[], true).unwrap())
                .contains(&"--schema-only".into())
        );
    }

    #[test]
    fn unknown_engine_is_an_error() {
        assert!(command("oracle", &db(), &[], false).is_err());
    }

    #[test]
    fn accepts_classic_and_post_quantum_age_keys() {
        assert!(
            parse_recipient("age1knhwedn7ujrcx7fc85v6c5cve7vltp5zap5xxmpnjpnkgeewxy3qpa4cr2")
                .is_ok()
        );
        assert!(parse_recipient("not-a-key").is_err());
    }
}
