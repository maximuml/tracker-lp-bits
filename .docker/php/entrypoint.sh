#!/bin/sh

# 定义颜色
COLOR_RED='\033[0;31m'
COLOR_GREEN='\033[0;32m'
COLOR_YELLOW='\033[1;33m'
COLOR_BLUE='\033[0;34m'
COLOR_RESET='\033[0m'

# 封装彩色输出函数
echo_info() {
  echo -e "${COLOR_BLUE}[INFO]${COLOR_RESET} $*"
}

echo_success() {
  echo -e "${COLOR_GREEN}[SUCCESS]${COLOR_RESET} $*"
}

echo_warn() {
  echo -e "${COLOR_YELLOW}[WARN]${COLOR_RESET} $*"
}

echo_error() {
  echo -e "${COLOR_RED}[ERROR]${COLOR_RESET} $*"
}

wait_for_service() {
  name="$1"
  host="$2"
  port="$3"
  maxWaitSeconds="$4"
  waited=0

 echo_info "🔍 Checking $name at $host:$port..."

  until nc -z "$host" "$port" >/dev/null 2>&1; do
    if [ "$waited" -ge "$maxWaitSeconds" ]; then
      echo_error "❌ $name not available after ${maxWaitSeconds}s. Exiting."
      exit 1
    fi
    echo_info "⏳ Waiting for $name... (${waited}s elapsed)"
    sleep 2
    waited=$((waited + 2))
  done

  echo_success "✅ $name is available."
}

wait_for_service "MySQL" mysql 3306 30
wait_for_service "Redis" redis 6379 30

# 正式开始
echo_info "Starting container for SERVICE_NAME=$SERVICE_NAME..."

ROOT_PATH="/var/www/html"

SOURCE_DIR="${ROOT_PATH}/app/Support/Install/scripts"
TARGET_DIR="${ROOT_PATH}/public"
ENV_FILE="${ROOT_PATH}/.env"
VENDOR_AUTOLOAD_FILE="${ROOT_PATH}/vendor/autoload.php"

# Ensure writable directories exist and are writable by PHP-FPM (www-data)
mkdir -p ${ROOT_PATH}/attachments ${ROOT_PATH}/torrents ${ROOT_PATH}/public/bitbucket ${ROOT_PATH}/storage/framework/views ${ROOT_PATH}/storage/logs ${ROOT_PATH}/storage/app ${ROOT_PATH}/bootstrap/cache
# PHP error_log destination (read by the /nexusphp PHP Error Log page)
touch ${ROOT_PATH}/storage/logs/php_errors.log
# Only chown when running as root (queue/scheduler run as www-data)
if [ "$(id -u)" = "0" ]; then
  chown -R www-data:www-data ${ROOT_PATH}/attachments ${ROOT_PATH}/torrents ${ROOT_PATH}/public/bitbucket ${ROOT_PATH}/storage ${ROOT_PATH}/bootstrap/cache
fi
chmod -R 775 ${ROOT_PATH}/storage ${ROOT_PATH}/bootstrap/cache ${ROOT_PATH}/attachments ${ROOT_PATH}/torrents ${ROOT_PATH}/public/bitbucket

if [ "$SERVICE_NAME" = "php" ]; then
    if [ ! -f "$ENV_FILE" ] || [ ! -f "$VENDOR_AUTOLOAD_FILE" ]; then
      echo_info ".env file: $ENV_FILE or vendor autoload file: $VENDOR_AUTOLOAD_FILE not exists, copy $SOURCE_DIR to $TARGET_DIR ..."
      cp -r "$SOURCE_DIR" "$TARGET_DIR"
      sed -i 's|LOG_FILE.*|LOG_FILE=php://stdout|g' "$ROOT_PATH/.env.example"
      if [ -f "$ENV_FILE" ]; then
        echo_info "update LOG_FILE + DB_HOST + REDIS_HOST ..."
        sed -i 's|LOG_FILE.*|LOG_FILE=php://stdout|g' "$ENV_FILE"
        sed -i 's|DB_HOST.*|DB_HOST=mysql|g' "$ENV_FILE"
        sed -i 's|REDIS_HOST.*|REDIS_HOST=redis|g' "$ENV_FILE"
      fi
    else
      echo_success ".env file: $ENV_FILE and vendor autoload file: $VENDOR_AUTOLOAD_FILE already exists, skip copy install file ..."
    fi

    # composer install
    if [ ! -f "$VENDOR_AUTOLOAD_FILE" ]; then
      echo_info "vendor autoload file: $VENDOR_AUTOLOAD_FILE not exists, run composer install ..."
      git config --global --add safe.directory ${ROOT_PATH} 2>/dev/null || true
      composer install --working-dir=${ROOT_PATH}
    else
      echo_success "vendor autoload file: $VENDOR_AUTOLOAD_FILE already exists, skip run composer install ..."
    fi

    # Cache Laravel bootstrap files for production (safe to rerun on each FPM container start)
    echo_info "Caching Laravel bootstrap files ..."
    php artisan storage:link --force
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan icons:cache
    php artisan filament:cache-components
    # The entrypoint runs as root while php-fpm workers serve as www-data.
    # Root-owned compiled views break Laravel 13's freshness touch() —
    # utime() with an explicit timestamp requires ownership — so any blade
    # whose source mtime changes (branch switching in the mounted dev tree)
    # fatal-errors at render time instead of recompiling. Hand the compiled
    # artifacts to the runtime user.
    if [ "$(id -u)" = "0" ]; then
      chown -R www-data:www-data ${ROOT_PATH}/storage/framework/views
    fi
    echo_success "Laravel bootstrap files cached."

    # 最后启动 PHP-FPM
    exec php-fpm
elif [ "$SERVICE_NAME" = "queue" ]; then
    echo_info "Start Queue Worker...";
    while true; do
      if [ -f "$ENV_FILE" ] && [ -f "$VENDOR_AUTOLOAD_FILE" ]; then
        echo_success "[Queue] env: $ENV_FILE and vendor autoload file: $VENDOR_AUTOLOAD_FILE exists, Run horizon at $(date '+%Y-%m-%d %H:%M:%S')";
        # exec makes horizon PID 1 so docker stop signals reach it and
        # Horizon can drain in-flight jobs (a wrapping sh PID 1 would
        # ignore SIGTERM and the container would always end in SIGKILL).
        exec php artisan horizon;
      else
        echo_info "[Queue] .env or vendor not exists，wait 5 seconds ...";
        sleep 5;
      fi
    done
elif [ "$SERVICE_NAME" = "scheduler" ]; then
    echo_info "Start Scheduler ...";
    while true; do
      if [ -f "$ENV_FILE" ] && [ -f "$VENDOR_AUTOLOAD_FILE" ]; then
        echo_success "[Scheduler] env: $ENV_FILE and vendor autoload file: $VENDOR_AUTOLOAD_FILE exists, Run schedule:work at $(date '+%Y-%m-%d %H:%M:%S')";
        # exec + schedule:work = foreground minute-ticker as PID 1, so
        # SIGTERM stops the scheduler between ticks instead of SIGKILLing
        # a mid-flight schedule:run inside a shell wrapper.
        exec php artisan schedule:work --verbose --no-interaction;
      else
        echo_info "[Scheduler] .env or vendor not exists，wait 5 seconds...";
        sleep 5;
      fi
    done
else
    echo_error "Unknown SERVICE_NAME: $SERVICE_NAME, exiting."
    exit 1
fi
