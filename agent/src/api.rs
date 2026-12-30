use crate::config::Config;
use anyhow::{Context, Result, bail};
use serde::Deserialize;
use std::fs::File;
use std::path::Path;
use std::time::Duration;

#[derive(Debug, Deserialize)]
pub struct RemoteConfig {
    pub name: String,
    pub engine: String,
    #[serde(default)]
    pub structure_only_tables: Vec<String>,
    pub cron: Option<String>,
    pub backup_due: bool,
    #[serde(default = "default_poll")]
    pub poll_interval: u64,
}

fn default_poll() -> u64 {
    60
}

#[derive(Debug, Deserialize)]
pub struct UploadResult {
    pub id: u64,
    pub filename: String,
    pub filesize: u64,
}

pub struct Client<'a> {
    config: &'a Config,
    agent: ureq::Agent,
}

impl<'a> Client<'a> {
    pub fn new(config: &'a Config) -> Self {
        let agent = ureq::Agent::config_builder()
            .timeout_connect(Some(Duration::from_secs(15)))
            // We read the status ourselves to show the server's message
            .http_status_as_error(false)
            .user_agent(concat!("rdb-agent/", env!("CARGO_PKG_VERSION")))
            .build()
            .new_agent();

        Self { config, agent }
    }

    fn auth(&self) -> String {
        format!("Bearer {}", self.config.token.trim())
    }

    pub fn remote_config(&self) -> Result<RemoteConfig> {
        let url = self.config.server_url("api/agent/config");
        let mut res = self
            .agent
            .get(&url)
            .header("Authorization", &self.auth())
            .header("Accept", "application/json")
            .call()
            .with_context(|| format!("tidak bisa menghubungi {url}"))?;

        let status = res.status().as_u16();
        let body = res.body_mut().read_to_string()?;

        if status != 200 {
            bail!("server menolak ({status}): {}", message(&body));
        }

        serde_json::from_str(&body).with_context(|| format!("respon server tidak dikenali: {body}"))
    }

    pub fn upload(&self, file: &Path, extension: &str, sha256: &str) -> Result<UploadResult> {
        let url = self.config.server_url("api/agent/backups");
        let size = std::fs::metadata(file)?.len();
        let reader = File::open(file)?;

        let mut res = self
            .agent
            .put(&url)
            .header("Authorization", &self.auth())
            .header("Accept", "application/json")
            .header("Content-Type", "application/octet-stream")
            .header("Content-Length", &size.to_string())
            .header("X-Backup-Extension", extension)
            .header("X-Checksum-Sha256", sha256)
            .send(ureq::SendBody::from_owned_reader(reader))
            .with_context(|| format!("upload ke {url} gagal"))?;

        let status = res.status().as_u16();
        let body = res.body_mut().read_to_string()?;

        if status != 201 {
            bail!("upload ditolak ({status}): {}", message(&body));
        }

        serde_json::from_str(&body).with_context(|| format!("respon server tidak dikenali: {body}"))
    }
}

/// Laravel puts the reason in {"message": "..."}; fall back to the raw body.
fn message(body: &str) -> String {
    serde_json::from_str::<serde_json::Value>(body)
        .ok()
        .and_then(|v| v.get("message").and_then(|m| m.as_str()).map(str::to_owned))
        .unwrap_or_else(|| body.chars().take(300).collect())
}
