#!/usr/bin/env bash
set -euo pipefail

# LipaPole ERP - cPanel Initial Clean Wipe, GitHub Fetch & Database Bootstrap
# Target URL: https://lipapole.ak23studiokits.com/

REPO_URL="${REPO_URL:-https://github.com/Rb-tech-byte/lipapole.git}"
REPO_BRANCH="${REPO_BRANCH:-main}"
REPO_CACHE_DIR="${REPO_CACHE_DIR:-$HOME/repositories/lipapole}"
BACKUP_BASE_DIR="${BACKUP_BASE_DIR:-$HOME/lipapole_backups}"
TARGET_DIR="${TARGET_DIR:-$HOME/public_html}"
DB_HOST="${DB_HOST:-localhost}"
DB_NAME="${DB_NAME:-}"
DB_USER="${DB_USER:-}"
DB_PASS="${DB_PASS:-}"
CUSTOM_SQL_FILE="${CUSTOM_SQL_FILE:-}"
ADMIN_USER="${ADMIN_USER:-}"
ADMIN_EMAIL="${ADMIN_EMAIL:-}"
ADMIN_PASS="${ADMIN_PASS:-}"
CONFIRM_WIPE="${CONFIRM_WIPE:-no}"

for arg in "$@"; do
  case "$arg" in
    --confirm-wipe)
      CONFIRM_WIPE="YES"
      ;;
    *)
      echo "Unknown option: $arg" >&2
      exit 1
      ;;
  esac
done

echo "================================================================"
echo " LipaPole ERP - Clean Bootstrap for cPanel"
echo "================================================================"
echo "Reminder: Verify the Document Root of lipapole.ak23studiokits.com"
echo "in cPanel -> Domains (usually \$HOME/public_html or \$HOME/lipapole.ak23studiokits.com)."
echo ""

if [ -t 0 ]; then
  read -r -p "Target webroot directory [$TARGET_DIR]: " input_target
  TARGET_DIR="${input_target:-$TARGET_DIR}"

  read -r -p "Database host [$DB_HOST]: " input_host
  DB_HOST="${input_host:-$DB_HOST}"

  while [ -z "$DB_NAME" ]; do
    read -r -p "Database name (e.g. cpaneluser_lipapole): " DB_NAME
  done
  while [ -z "$DB_USER" ]; do
    read -r -p "Database username (e.g. cpaneluser_pole): " DB_USER
  done
  while [ -z "$DB_PASS" ]; do
    read -r -s -p "Database password: " DB_PASS
    echo ""
  done

  read -r -p "Optional path to private full .sql backup (leave blank for clean schema + default seeds): " input_sql
  CUSTOM_SQL_FILE="${input_sql:-$CUSTOM_SQL_FILE}"
fi

TARGET_DIR="${TARGET_DIR%/}"

if [ -z "$TARGET_DIR" ] || [ "$TARGET_DIR" = "/" ] || [ "$TARGET_DIR" = "$HOME" ]; then
  echo "ERROR: Refusing unsafe TARGET_DIR: '$TARGET_DIR'" >&2
  exit 1
fi

if [ -z "$DB_NAME" ] || [ -z "$DB_USER" ] || [ -z "$DB_PASS" ]; then
  echo "ERROR: DB_NAME, DB_USER, and DB_PASS are required." >&2
  exit 1
fi

if [ -n "$CUSTOM_SQL_FILE" ] && [ ! -f "$CUSTOM_SQL_FILE" ]; then
  echo "ERROR: CUSTOM_SQL_FILE does not exist: $CUSTOM_SQL_FILE" >&2
  exit 1
fi

if [ -z "$CUSTOM_SQL_FILE" ] && [ -t 0 ] && [ -z "$ADMIN_PASS" ]; then
  echo ""
  read -r -p "Create initial Admin account now? [Y/n]: " create_admin
  create_admin="${create_admin:-Y}"
  if [[ "$create_admin" =~ ^[Yy]$ ]]; then
    read -r -p "Admin username [admin]: " input_au
    ADMIN_USER="${input_au:-admin}"
    while [ -z "$ADMIN_EMAIL" ]; do
      read -r -p "Admin email: " ADMIN_EMAIL
    done
    while [ -z "$ADMIN_PASS" ]; do
      read -r -s -p "Admin password (min 8 chars): " ADMIN_PASS
      echo ""
      if [ "${#ADMIN_PASS}" -lt 8 ]; then
        echo "Password must be at least 8 characters."
        ADMIN_PASS=""
      fi
    done
  fi
fi

# Temporary MySQL option file so password is never exposed in process arguments
MYSQL_CNF="$(mktemp)"
chmod 600 "$MYSQL_CNF"
cleanup() {
  rm -f "$MYSQL_CNF"
}
trap cleanup EXIT

cat > "$MYSQL_CNF" <<EOF
[client]
host=${DB_HOST}
user=${DB_USER}
password=${DB_PASS}
EOF

echo ""
echo "Step 1/7: Verifying MySQL connectivity..."
mysql --defaults-extra-file="$MYSQL_CNF" -e "SELECT 1;" "$DB_NAME" >/dev/null

echo "Step 2/7: Creating safety backup in $BACKUP_BASE_DIR..."
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP_DIR="$BACKUP_BASE_DIR/$TIMESTAMP"
mkdir -p "$BACKUP_DIR"

if [ -d "$TARGET_DIR" ] && [ "$(ls -A "$TARGET_DIR" 2>/dev/null || true)" != "" ]; then
  tar --exclude='.well-known' --exclude='cgi-bin' -czf "$BACKUP_DIR/files_backup.tar.gz" -C "$TARGET_DIR" . || true
  echo "  -> Existing files backed up to: $BACKUP_DIR/files_backup.tar.gz"
fi

if mysqldump --defaults-extra-file="$MYSQL_CNF" --no-tablespaces --single-transaction --routines --triggers "$DB_NAME" 2>/dev/null | gzip > "$BACKUP_DIR/db_backup.sql.gz"; then
  echo "  -> Existing database backed up to: $BACKUP_DIR/db_backup.sql.gz"
else
  echo "  -> Note: Existing database had nothing to dump or mysqldump skipped."
fi

echo ""
echo "WARNING: About to WIPE ALL FILES in '$TARGET_DIR' (keeping .well-known & cgi-bin)"
echo "         and DROP ALL TABLES/VIEWS in database '$DB_NAME'."
if [ "$CONFIRM_WIPE" != "YES" ]; then
  if [ -t 0 ]; then
    read -r -p "Type exact 'YES' to proceed: " reply
    if [ "$reply" != "YES" ]; then
      echo "Aborted by user. Backups preserved at $BACKUP_DIR."
      exit 1
    fi
  else
    echo "ERROR: Non-interactive mode requires --confirm-wipe or CONFIRM_WIPE=YES." >&2
    exit 1
  fi
fi

echo "Step 3/7: Cleaning existing webroot '$TARGET_DIR' (preserving .well-known & cgi-bin)..."
mkdir -p "$TARGET_DIR"
find "$TARGET_DIR" -mindepth 1 -maxdepth 1 \
  ! -name '.well-known' \
  ! -name 'cgi-bin' \
  -exec rm -rf {} +

echo "Step 4/7: Fetching clean codebase from GitHub ($REPO_URL @ $REPO_BRANCH)..."
mkdir -p "$(dirname "$REPO_CACHE_DIR")"
if [ -d "$REPO_CACHE_DIR/.git" ]; then
  git -C "$REPO_CACHE_DIR" remote set-url origin "$REPO_URL"
  git -C "$REPO_CACHE_DIR" fetch --depth 1 origin "$REPO_BRANCH"
  git -C "$REPO_CACHE_DIR" checkout -f "$REPO_BRANCH"
  git -C "$REPO_CACHE_DIR" reset --hard "origin/$REPO_BRANCH"
else
  git clone --depth 1 --branch "$REPO_BRANCH" "$REPO_URL" "$REPO_CACHE_DIR"
fi

if command -v rsync >/dev/null 2>&1; then
  rsync -az \
    --exclude='.git/' \
    --exclude='.github/' \
    --exclude='docs/node_modules/' \
    --exclude='core/config/database.php' \
    --exclude='core/error_log.txt' \
    --exclude='core/storage/cache/*.cache' \
    "$REPO_CACHE_DIR/" "$TARGET_DIR/"
else
  (cd "$REPO_CACHE_DIR" && tar --exclude='./.git' --exclude='./.github' --exclude='./docs/node_modules' --exclude='./core/config/database.php' --exclude='./core/error_log.txt' -cf - .) \
    | (cd "$TARGET_DIR" && tar -xf -)
fi

echo "Step 5/7: Generating core/config/database.php..."
php_escape() {
  local s="$1"
  s="${s//\\/\\\\}"
  s="${s//\'/\\\'}"
  printf '%s' "$s"
}

ESC_HOST="$(php_escape "$DB_HOST")"
ESC_NAME="$(php_escape "$DB_NAME")"
ESC_USER="$(php_escape "$DB_USER")"
ESC_PASS="$(php_escape "$DB_PASS")"

cat > "$TARGET_DIR/core/config/database.php" <<EOF
<?php
/**
 * Database Credentials (Generated by cpanel-bootstrap.sh)
 */

define('DB_HOST', '${ESC_HOST}');
define('DB_NAME', '${ESC_NAME}');
define('DB_USER', '${ESC_USER}');
define('DB_PASS', '${ESC_PASS}');

// Disable mysqli exception reporting for legacy compatibility
mysqli_report(MYSQLI_REPORT_OFF);
EOF
chmod 600 "$TARGET_DIR/core/config/database.php"

echo "Step 6/7: Dropping old DB objects and importing clean schema/data..."
DROP_SQL="$(mktemp)"
chmod 600 "$DROP_SQL"
{
  echo "SET FOREIGN_KEY_CHECKS = 0;"
  mysql --defaults-extra-file="$MYSQL_CNF" -N -B -e "
    SELECT CONCAT('DROP VIEW IF EXISTS \`', TABLE_NAME, '\`;')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = '$(printf '%s' "$DB_NAME" | sed "s/'/''/g")'
      AND TABLE_TYPE = 'VIEW';
    SELECT CONCAT('DROP TABLE IF EXISTS \`', TABLE_NAME, '\`;')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = '$(printf '%s' "$DB_NAME" | sed "s/'/''/g")'
      AND TABLE_TYPE = 'BASE TABLE';
  " "$DB_NAME"
  echo "SET FOREIGN_KEY_CHECKS = 1;"
} > "$DROP_SQL"
mysql --defaults-extra-file="$MYSQL_CNF" "$DB_NAME" < "$DROP_SQL"
rm -f "$DROP_SQL"

if [ -n "$CUSTOM_SQL_FILE" ]; then
  echo "  -> Importing custom SQL file: $CUSTOM_SQL_FILE"
  if [[ "$CUSTOM_SQL_FILE" == *.gz ]]; then
    gunzip -c "$CUSTOM_SQL_FILE" | mysql --defaults-extra-file="$MYSQL_CNF" "$DB_NAME"
  else
    mysql --defaults-extra-file="$MYSQL_CNF" "$DB_NAME" < "$CUSTOM_SQL_FILE"
  fi
else
  echo "  -> Importing database/schema.sql..."
  mysql --defaults-extra-file="$MYSQL_CNF" "$DB_NAME" < "$TARGET_DIR/database/schema.sql"
  echo "  -> Importing database/seed_defaults.sql..."
  mysql --defaults-extra-file="$MYSQL_CNF" "$DB_NAME" < "$TARGET_DIR/database/seed_defaults.sql"

  if [ -n "$ADMIN_PASS" ]; then
    ADMIN_USER="${ADMIN_USER:-admin}"
    ADMIN_EMAIL="${ADMIN_EMAIL:-admin@lipapole.ak23studiokits.com}"
    ADMIN_HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$ADMIN_PASS")"
    php -r '
      mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
      $mysqli = new mysqli($argv[1], $argv[2], $argv[3], $argv[4]);
      $stmt = $mysqli->prepare("INSERT INTO users (username, email, password, full_name, role, role_id, is_active, email_verified) VALUES (?, ?, ?, ?, ?, ?, 1, 1)");
      $role = "admin";
      $roleId = 1;
      $fullName = "System Administrator";
      $stmt->bind_param("sssssi", $argv[5], $argv[6], $argv[7], $fullName, $role, $roleId);
      $stmt->execute();
      $stmt->close();
      echo "Created initial admin user: " . $argv[5] . "\n";
    ' "$DB_HOST" "$DB_USER" "$DB_PASS" "$DB_NAME" "$ADMIN_USER" "$ADMIN_EMAIL" "$ADMIN_HASH"
  fi
fi

echo "Step 7/7: Setting runtime directories, permissions & verifying..."
mkdir -p \
  "$TARGET_DIR/uploads/branding" \
  "$TARGET_DIR/uploads/products" \
  "$TARGET_DIR/uploads/profiles" \
  "$TARGET_DIR/backups" \
  "$TARGET_DIR/logs" \
  "$TARGET_DIR/core/storage/cache"

find "$TARGET_DIR" -type d -exec chmod 755 {} +
find "$TARGET_DIR" -type f -exec chmod 644 {} +
chmod 600 "$TARGET_DIR/core/config/database.php"
chmod 750 "$TARGET_DIR/deploy/"*.sh

TABLE_COUNT="$(mysql --defaults-extra-file="$MYSQL_CNF" -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$(printf '%s' "$DB_NAME" | sed "s/'/''/g")' AND TABLE_TYPE = 'BASE TABLE';")"
echo "Verified database base tables: $TABLE_COUNT"

php -l "$TARGET_DIR/index.php"
php -l "$TARGET_DIR/core/config.php"

if command -v curl >/dev/null 2>&1; then
  HTTP_CODE="$(curl -s -o /dev/null -w "%{http_code}" https://lipapole.ak23studiokits.com/modules/auth/login.php || true)"
  echo "Live HTTP check (https://lipapole.ak23studiokits.com/modules/auth/login.php): $HTTP_CODE"
fi

echo ""
echo "================================================================"
echo " Bootstrap complete!"
echo " Backup saved in: $BACKUP_DIR"
echo "================================================================"
