# LipaPole ERP — cPanel & GitHub Actions Deployment Guide

Production domain: **https://lipapole.ak23studiokits.com/**  
GitHub repository: **https://github.com/Rb-tech-byte/lipapole**

---

## 1. Before You Run Anything in cPanel

1. Log in to **cPanel -> Domains** and note the **Document Root** of `lipapole.ak23studiokits.com`:
   - If it is the primary domain or mapped there: `$HOME/public_html`
   - If it is an addon/subdomain folder: e.g. `$HOME/lipapole.ak23studiokits.com`
2. Ensure the MySQL database and database user exist in **cPanel -> MySQL Databases**, and that the user has **ALL PRIVILEGES** on that database.
3. Ensure PHP **8.2 or 8.3** is active for `lipapole.ak23studiokits.com` in **cPanel -> MultiPHP Manager**.

---

## 2. Clean Wipe + Fetch From GitHub + Fresh DB Setup (cPanel Terminal)

Open **cPanel -> Terminal** and run this command:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/Rb-tech-byte/lipapole/main/deploy/cpanel-bootstrap.sh)
```

If `lipapole.ak23studiokits.com` uses a custom folder instead of `$HOME/public_html`, set `TARGET_DIR` first:

```bash
TARGET_DIR="$HOME/lipapole.ak23studiokits.com" bash <(curl -fsSL https://raw.githubusercontent.com/Rb-tech-byte/lipapole/main/deploy/cpanel-bootstrap.sh)
```

### What `cpanel-bootstrap.sh` does:
1. Prompts for `TARGET_DIR`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` (hidden), and optionally a private `.sql` dump path or new Admin login.
2. Takes an automatic backup of your existing files and database into `~/lipapole_backups/<timestamp>/` **before** deleting anything.
3. Requires you to type exact `YES` before wiping.
4. Cleans `$TARGET_DIR` (preserving `.well-known/` AutoSSL and `cgi-bin/`).
5. Clones `main` cleanly from GitHub, generates `core/config/database.php` (`chmod 600`), drops old DB tables/views, and imports `database/schema.sql` + `database/seed_defaults.sql` (or your private `.sql` dump if provided).
6. Creates writable `uploads/`, `backups/`, `logs/`, and `core/storage/cache/` directories and verifies PHP + HTTP `200`.

### Migrating Private Production Data (Optional)
Because `Rb-tech-byte/lipapole` is a **public** repository, `database/seed_defaults.sql` only contains roles, permissions, currencies, tax rates, payment methods, and non-secret defaults—no `users`, payment rows, or API keys are committed to GitHub.  
If you want to restore existing private data during bootstrap:
1. Upload your private `.sql` or `.sql.gz` dump to `~/private_backup.sql.gz` (outside `public_html`).
2. Pass `~/private_backup.sql.gz` when prompted by `cpanel-bootstrap.sh`.

---

## 3. Ongoing Subsequent Updates from cPanel Terminal

After initial setup, pull and sync future GitHub updates without touching `core/config/database.php`, `uploads/`, or the database:

```bash
~/public_html/deploy/deploy.sh
```

*(Pass `TARGET_DIR="$HOME/lipapole.ak23studiokits.com"` if not using `public_html`.)*

---

## 4. Enable Automatic GitHub Actions CI/CD (`push` to `main`)

Workflow file: `.github/workflows/ci-cd.yml`  
Every push/PR runs PHP 8.3 lint, secret/hygiene checks, bash syntax validation, and OpenAPI YAML validation (`ci` job). Pushes to `main` then deploy cleanly via SSH `rsync` (`deploy` job).

### A. Generate a Dedicated SSH Deploy Key in cPanel Terminal

```bash
mkdir -p ~/.ssh && chmod 700 ~/.ssh
ssh-keygen -t ed25519 -N "" -C "github-actions-lipapole" -f ~/.ssh/lipapole_actions_deploy
cat ~/.ssh/lipapole_actions_deploy.pub >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
cat ~/.ssh/lipapole_actions_deploy
```

### B. Add GitHub Repository Secrets
In GitHub -> **Settings -> Secrets and variables -> Actions -> New repository secret**, add:

| Secret Name | Value |
|---|---|
| `CPANEL_HOST` | Server hostname or IP (e.g. `lipapole.ak23studiokits.com` or shared server hostname) |
| `CPANEL_PORT` | SSH port (usually `22`, or your host's custom SSH port) |
| `CPANEL_USER` | Your cPanel username (e.g. `ak23stud`) |
| `CPANEL_TARGET_DIR` | Exact webroot path on server (e.g. `/home/ak23stud/public_html`) |
| `CPANEL_SSH_KEY` | Entire private key output from `cat ~/.ssh/lipapole_actions_deploy` |

---

## 5. cPanel Cron Jobs

Configure under **cPanel -> Cron Jobs**:

- **Poll pending Selcom transactions (every 5 minutes):**
  ```bash
  */5 * * * * /usr/local/bin/php -q $HOME/public_html/cron/poll_pending_transactions.php >> $HOME/public_html/logs/cron_selcom.log 2>&1
  ```
- **Automated expiry & payment reminder emails (daily at 08:00 AM):**
  ```bash
  0 8 * * * /usr/local/bin/php -q $HOME/public_html/modules/system/cron.php >> $HOME/public_html/logs/cron_email.log 2>&1
  ```

*(Verify `/usr/local/bin/php` vs `$(which php)` in cPanel Terminal.)*

---

## 6. Post-Deploy Production Checklist

1. Log in at `https://lipapole.ak23studiokits.com/modules/auth/login.php`.
2. Open **Admin -> Settings** and configure:
   - Selcom API Key, Secret, Vendor ID, and set webhook URL in Selcom Portal to:  
     `https://lipapole.ak23studiokits.com/webhook/selcom.php`
   - Google OAuth Client ID/Secret and set Authorized Redirect URI to:  
     `https://lipapole.ak23studiokits.com/modules/auth/callback.php`
   - SMTP host/credentials, SMS provider (Africa's Talking / Twilio), Gemini AI key, and `cron_token` (if calling `modules/system/cron.php` via browser).
3. Verify API documentation loads at `https://lipapole.ak23studiokits.com/docs/index.html`.

