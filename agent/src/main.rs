//! rdb-agent: runs next to a database, dumps it and pushes the file to
//! Remote Database Backup. The database credentials never leave this server.

mod api;
mod config;
mod dump;

use anyhow::{Context, Result, bail};
use clap::{Parser, Subcommand};
use config::Config;
use std::path::PathBuf;
use std::thread::sleep;
use std::time::Duration;

#[derive(Parser)]
#[command(
    name = "rdb-agent",
    version,
    about = "Agent backup untuk Remote Database Backup"
)]
struct Cli {
    /// Path file config
    #[arg(short, long, global = true, default_value = config::DEFAULT_PATH)]
    config: PathBuf,

    #[command(subcommand)]
    command: Cmd,
}

#[derive(Subcommand)]
enum Cmd {
    /// Buat file config (0600) berisi server dan token
    Init {
        #[arg(long)]
        server: String,
        #[arg(long)]
        token: String,
        /// Timpa config yang sudah ada
        #[arg(long)]
        force: bool,
    },
    /// Cek koneksi ke server dan ke database
    Check,
    /// Backup sekarang dan kirim ke server
    Backup,
    /// Jalan terus: cek jadwal dari server tiap menit, backup saat waktunya
    Run,
    /// Pasang dan jalankan service systemd untuk `run`
    InstallService,
}

fn main() {
    let cli = Cli::parse();

    if let Err(err) = execute(cli) {
        eprintln!("error: {err:#}");
        std::process::exit(1);
    }
}

fn execute(cli: Cli) -> Result<()> {
    match cli.command {
        Cmd::Init {
            server,
            token,
            force,
        } => {
            config::write_template(&cli.config, &server, &token, force)?;
            println!("Config dibuat: {}", cli.config.display());
            println!("Isi bagian [database], lalu jalankan: rdb-agent check");
            Ok(())
        }
        Cmd::Check => check(&Config::load(&cli.config)?),
        Cmd::Backup => backup(&Config::load(&cli.config)?).map(|_| ()),
        Cmd::Run => run(&Config::load(&cli.config)?),
        Cmd::InstallService => install_service(&cli.config),
    }
}

fn check(config: &Config) -> Result<()> {
    let remote = api::Client::new(config).remote_config()?;
    println!(
        "Server OK  : \"{}\" ({}), jadwal {}",
        remote.name,
        remote.engine,
        remote.cron.as_deref().unwrap_or("manual")
    );

    dump::check(&remote.engine, &config.database)?;
    println!(
        "Database OK: {} di {}",
        config.database.database, config.database.host
    );

    if config.encryption.is_some() {
        println!("Enkripsi   : age aktif");
    }

    Ok(())
}

fn backup(config: &Config) -> Result<api::UploadResult> {
    let client = api::Client::new(config);
    let remote = client.remote_config()?;

    log(&format!("mulai backup \"{}\"", remote.name));
    let file = dump::create(config, &remote.engine, &remote.structure_only_tables)?;
    log(&format!(
        "dump selesai: {} byte, sha256 {}",
        file.size,
        &file.sha256[..12]
    ));

    // The dump stays on disk until the upload works or we give up
    let mut attempt = 0;
    let result = loop {
        attempt += 1;
        match client.upload(&file.path, file.extension, &file.sha256) {
            Ok(result) => break result,
            Err(err) if attempt < 3 => {
                log(&format!("upload gagal (percobaan {attempt}/3): {err:#}"));
                sleep(Duration::from_secs(30 * attempt));
            }
            Err(err) => return Err(err),
        }
    };

    log(&format!(
        "terkirim: {} ({} byte, id {})",
        result.filename, result.filesize, result.id
    ));

    Ok(result)
}

fn run(config: &Config) -> Result<()> {
    log(&format!(
        "rdb-agent {} berjalan, server {}",
        env!("CARGO_PKG_VERSION"),
        config.server
    ));
    let client = api::Client::new(config);

    loop {
        let interval = match client.remote_config() {
            Ok(remote) => {
                if remote.backup_due
                    && let Err(err) = backup(config)
                {
                    log(&format!("backup gagal: {err:#}"));
                }
                remote.poll_interval.max(15)
            }
            Err(err) => {
                log(&format!("gagal cek server: {err:#}"));
                60
            }
        };

        sleep(Duration::from_secs(interval));
    }
}

fn install_service(config_path: &PathBuf) -> Result<()> {
    let config = Config::load(config_path)?;
    let exe = std::env::current_exe().context("lokasi binary tidak diketahui")?;
    let config_path = std::fs::canonicalize(config_path)?;

    if !PathBuf::from("/run/systemd/system").exists() {
        bail!(
            "systemd tidak ditemukan. Jalankan `{} run --config {}` dengan supervisor lain.",
            exe.display(),
            config_path.display()
        );
    }

    let unit = format!(
        "[Unit]
Description=rdb-agent (Remote Database Backup)
After=network-online.target
Wants=network-online.target

[Service]
ExecStart={exe} run --config {config}
Restart=always
RestartSec=30
Environment=TMPDIR={tmp}

[Install]
WantedBy=multi-user.target
",
        exe = exe.display(),
        config = config_path.display(),
        tmp = config.work_dir().display(),
    );

    std::fs::write("/etc/systemd/system/rdb-agent.service", unit)?;

    for args in [
        vec!["daemon-reload"],
        vec!["enable", "--now", "rdb-agent"],
        vec!["restart", "rdb-agent"],
    ] {
        let status = std::process::Command::new("systemctl")
            .args(&args)
            .status()?;
        if !status.success() {
            bail!("systemctl {} gagal", args.join(" "));
        }
    }

    println!("Service rdb-agent aktif. Log: journalctl -u rdb-agent -f");

    Ok(())
}

fn log(msg: &str) {
    println!("{msg}");
}
