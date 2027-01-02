#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "${EUID}" -ne 0 ]]; then
  echo "Run this script as root: sudo bash vps-bootstrap-ubuntu24.sh" >&2
  exit 1
fi

export DEBIAN_FRONTEND=noninteractive
echo "[1/8] Installing system prerequisites..."
apt-get update
apt-get install -y ca-certificates curl gnupg git nginx certbot python3-certbot-nginx openssl

echo "[2/8] Installing Docker Engine and Compose plugin..."
install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --dearmor --yes -o /etc/apt/keyrings/docker.gpg
chmod a+r /etc/apt/keyrings/docker.gpg
. /etc/os-release
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${UBUNTU_CODENAME:-$VERSION_CODENAME} stable" > /etc/apt/sources.list.d/docker.list
apt-get update
apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
systemctl enable --now docker nginx

echo "[3/8] Creating deployment user and persistent configuration directories..."
if ! id chacha-deploy >/dev/null 2>&1; then
  useradd --create-home --shell /bin/bash chacha-deploy
fi
usermod -aG docker chacha-deploy
install -d -o chacha-deploy -g chacha-deploy -m 0755 /opt/chacha
install -d -o root -g docker -m 0750 /etc/chacha
install -d -o root -g docker -m 0750 /etc/chacha/secrets

echo "[4/8] Cloning the public CHACHA repository..."
if [[ ! -d /opt/chacha/repo/.git ]]; then
  git clone --branch main https://github.com/chachaprime/chacha.git /opt/chacha/repo
else
  git -C /opt/chacha/repo fetch origin main
  git -C /opt/chacha/repo reset --hard origin/main
fi
chown -R chacha-deploy:chacha-deploy /opt/chacha/repo

echo "[5/8] Creating private runtime environment (only if it does not already exist)..."
if [[ ! -f /etc/chacha/chacha.env ]]; then
  DB_PASSWORD="$(openssl rand -hex 32)"
  ROOT_PASSWORD="$(openssl rand -hex 32)"
  JWT_SECRET_VALUE="$(openssl rand -hex 48)"
  umask 027
  cat > /etc/chacha/chacha.env <<EOF
NODE_ENV=production
PORT=3000
APP_URL=https://chachaprime.com
JWT_SECRET=${JWT_SECRET_VALUE}
MYSQL_HOST=mysql
MYSQL_PORT=3306
MYSQL_DATABASE=chacha
MYSQL_USER=chacha_app
MYSQL_PASSWORD=${DB_PASSWORD}
MYSQL_ROOT_PASSWORD=${ROOT_PASSWORD}
REDIS_URL=redis://redis:6379
STORE_CURRENCY=USD
MAIL_FROM=no-reply@chachaprime.com
OTP_TTL_MINUTES=10
SMTP_HOST=
SMTP_PORT=587
SMTP_SECURE=false
SMTP_USER=
SMTP_PASSWORD=
LIANLIAN_MODE=sandbox
LIANLIAN_MERCHANT_STATUS=pending
LIANLIAN_MERCHANT_ID=
LIANLIAN_MERCHANT_COUNTRY=
LIANLIAN_TIMEZONE=Asia/Shanghai
LIANLIAN_ACCEPT_VERSION=3.5
LIANLIAN_PRIVATE_KEY_FILE=/run/secrets/lianlian-private-pkcs8.pem
LIANLIAN_PUBLIC_KEY_FILE=/run/secrets/lianlian-global-public.pem
EOF
  chown root:docker /etc/chacha/chacha.env
  chmod 0640 /etc/chacha/chacha.env
else
  echo "Existing /etc/chacha/chacha.env preserved."
fi

echo "[6/8] Configuring Nginx reverse proxy for chachaprime.com..."
cat > /etc/nginx/sites-available/chacha <<'NGINX'
server {
    listen 80;
    listen [::]:80;
    server_name chachaprime.com www.chachaprime.com;

    client_max_body_size 12m;

    location / {
        proxy_pass http://127.0.0.1:3000;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
NGINX
ln -sfn /etc/nginx/sites-available/chacha /etc/nginx/sites-enabled/chacha
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

echo "[7/8] Creating a dedicated GitHub Actions SSH key..."
install -d -o chacha-deploy -g chacha-deploy -m 0700 /home/chacha-deploy/.ssh
TEMP_KEY=/root/chacha-github-actions-ed25519
if [[ ! -f "$TEMP_KEY" ]]; then
  ssh-keygen -q -t ed25519 -N "" -C "github-actions-chacha" -f "$TEMP_KEY"
fi
touch /home/chacha-deploy/.ssh/authorized_keys
chmod 0600 /home/chacha-deploy/.ssh/authorized_keys
chown chacha-deploy:chacha-deploy /home/chacha-deploy/.ssh/authorized_keys
PUB="$(cat "${TEMP_KEY}.pub")"
grep -qxF "$PUB" /home/chacha-deploy/.ssh/authorized_keys || echo "$PUB" >> /home/chacha-deploy/.ssh/authorized_keys

echo "[8/8] Starting CHACHA containers for the first time..."
runuser -u chacha-deploy -- bash -lc 'cd /opt/chacha/repo/chacha-ecommerce && docker compose --env-file /etc/chacha/chacha.env config -q && docker compose --env-file /etc/chacha/chacha.env up -d --build'

echo
echo "Bootstrap finished. Current container status:"
docker compose --env-file /etc/chacha/chacha.env -f /opt/chacha/repo/chacha-ecommerce/docker-compose.yml ps || true

echo
echo "=== COPY THIS PRIVATE KEY INTO THE GITHUB SECRET VPS_PRIVATE_KEY ==="
cat "$TEMP_KEY"
echo "=== END VPS_PRIVATE_KEY ==="
echo
echo "The private key was printed for one-time copying; it will now be deleted from the VPS."
shred -u "$TEMP_KEY"
rm -f "${TEMP_KEY}.pub"
echo "SSH public key remains installed for chacha-deploy."
echo
echo "Next: create GitHub Actions secrets VPS_HOST (this VPS IP), VPS_USER=chacha-deploy, VPS_PRIVATE_KEY (the key above)."
echo "After DNS points to this VPS, run: certbot --nginx -d chachaprime.com -d www.chachaprime.com --redirect"
