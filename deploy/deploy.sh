#!/usr/bin/env bash
set -euo pipefail

# LipaPole ERP - Zero-Wipe Subsequent Update Script for cPanel Terminal / SSH

REPO_URL="${REPO_URL:-https://github.com/Rb-tech-byte/lipapole.git}"
REPO_BRANCH="${REPO_BRANCH:-main}"
REPO_CACHE_DIR="${REPO_CACHE_DIR:-$HOME/repositories/lipapole}"
TARGET_DIR="${TARGET_DIR:-$HOME/public_html}"

TARGET_DIR="${TARGET_DIR%/}"

if [ ! -f "$TARGET_DIR/core/config/database.php" ]; then
  echo "ERROR: $TARGET_DIR/core/config/database.php not found. Run cpanel-bootstrap.sh first." >&2
  exit 1
fi

echo "Fetching latest code from $REPO_URL ($REPO_BRANCH)..."
mkdir -p "$(dirname "$REPO_CACHE_DIR")"
if [ -d "$REPO_CACHE_DIR/.git" ]; then
  git -C "$REPO_CACHE_DIR" remote set-url origin "$REPO_URL"
  git -C "$REPO_CACHE_DIR" fetch --depth 1 origin "$REPO_BRANCH"
  git -C "$REPO_CACHE_DIR" checkout -f "$REPO_BRANCH"
  git -C "$REPO_CACHE_DIR" reset --hard "origin/$REPO_BRANCH"
else
  git clone --depth 1 --branch "$REPO_BRANCH" "$REPO_URL" "$REPO_CACHE_DIR"
fi

echo "Syncing files to $TARGET_DIR (preserving config, uploads, backups, logs, .well-known)..."
rsync -az --delete \
  --exclude='.git/' \
  --exclude='.github/' \
  --exclude='docs/node_modules/' \
  --exclude='core/config/database.php' \
  --exclude='core/error_log.txt' \
  --exclude='core/storage/cache/*.cache' \
  --filter='P core/config/database.php' \
  --filter='P uploads/' \
  --filter='P backups/' \
  --filter='P logs/' \
  --filter='P .well-known/' \
  --filter='P cgi-bin/' \
  --filter='P core/error_log.txt' \
  --filter='P core/storage/cache/' \
  "$REPO_CACHE_DIR/" "$TARGET_DIR/"

mkdir -p \
  "$TARGET_DIR/uploads/branding" \
  "$TARGET_DIR/uploads/products" \
  "$TARGET_DIR/uploads/profiles" \
  "$TARGET_DIR/backups" \
  "$TARGET_DIR/logs" \
  "$TARGET_DIR/core/storage/cache"

rm -f "$TARGET_DIR/core/storage/cache/"*.cache
chmod 755 "$TARGET_DIR/uploads" "$TARGET_DIR/uploads/branding" "$TARGET_DIR/uploads/products" "$TARGET_DIR/uploads/profiles" "$TARGET_DIR/backups" "$TARGET_DIR/logs" "$TARGET_DIR/core/storage/cache"
chmod 600 "$TARGET_DIR/core/config/database.php"
chmod 750 "$TARGET_DIR/deploy/"*.sh

php -l "$TARGET_DIR/index.php"
php -l "$TARGET_DIR/core/config.php"

HTTP_CODE="$(curl -s -o /dev/null -w "%{http_code}" https://lipapole.ak23studiokits.com/modules/auth/login.php || true)"
echo "Live HTTP status: $HTTP_CODE"
echo "Deploy complete."

