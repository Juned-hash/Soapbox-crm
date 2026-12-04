#!/bin/bash
set -eo pipefail

echo "=================================================="
echo " Starting EspoCRM Container Environment"
echo "=================================================="

# Ensure runtime directories exist
mkdir -p /var/www/html/data/logs \
         /var/www/html/data/cache \
         /var/www/html/data/tmp \
         /var/www/html/custom/Espo/Custom \
         /var/www/html/client/custom

# Configure ownership and permissions for runtime writable directories
echo "Configuring file permissions for www-data..."
chown -R www-data:www-data /var/www/html/data /var/www/html/custom /var/www/html/client/custom 2>/dev/null || true
chmod -R 775 /var/www/html/data /var/www/html/custom /var/www/html/client/custom 2>/dev/null || true

# Check if environment variables for database configuration are provided
if [ -n "$ESPOCRM_DATABASE_HOST" ] && [ -f /var/www/html/data/config.php ]; then
    echo "Updating data/config.php from environment variables..."
    php -r "
        \$config = include '/var/www/html/data/config.php';
        if (is_array(\$config)) {
            if (!empty(getenv('ESPOCRM_DATABASE_HOST'))) \$config['database']['host'] = getenv('ESPOCRM_DATABASE_HOST');
            if (!empty(getenv('ESPOCRM_DATABASE_PORT'))) \$config['database']['port'] = (int) getenv('ESPOCRM_DATABASE_PORT');
            if (!empty(getenv('ESPOCRM_DATABASE_NAME'))) \$config['database']['dbname'] = getenv('ESPOCRM_DATABASE_NAME');
            if (!empty(getenv('ESPOCRM_DATABASE_USER'))) \$config['database']['user'] = getenv('ESPOCRM_DATABASE_USER');
            if (getenv('ESPOCRM_DATABASE_PASSWORD') !== false) \$config['database']['password'] = getenv('ESPOCRM_DATABASE_PASSWORD');
            if (!empty(getenv('ESPOCRM_SITE_URL'))) \$config['siteUrl'] = getenv('ESPOCRM_SITE_URL');
            file_put_contents('/var/www/html/data/config.php', '<?php' . PHP_EOL . 'return ' . var_export(\$config, true) . ';' . PHP_EOL);
        }
    " 2>/dev/null || true
fi

# Setup system cron daemon for scheduled jobs (CheckInboundEmails, etc.)
if [ ! -f /etc/cron.d/espocrm ]; then
    echo "Configuring scheduled cron jobs..."
    echo "* * * * * www-data /usr/local/bin/php -f /var/www/html/cron.php > /dev/null 2>&1" > /etc/cron.d/espocrm
    chmod 0644 /etc/cron.d/espocrm
fi

# Start cron daemon in background
echo "Starting background cron service..."
service cron start 2>/dev/null || cron 2>/dev/null || true

# Run EspoCRM metadata and schema rebuild
if [ -f /var/www/html/rebuild.php ]; then
    echo "Running EspoCRM rebuild (cache and schema compilation)..."
    su -s /bin/bash www-data -c "php /var/www/html/rebuild.php" 2>/dev/null || true
fi

echo "Initialization complete. Launching web server..."
echo "=================================================="

# Hand over to foreground process (apache2-foreground or custom command)
exec "$@"

