FROM php:8.2-cli-alpine

# Install curl extension
RUN apk add --no-cache curl-dev \
    && docker-php-ext-install curl

WORKDIR /var/www/html

# Copy crontab and set up cron job
COPY crontab /etc/crontabs/root

# Ensure proper permissions for crontab
RUN chmod 0600 /etc/crontabs/root

# Create log file
RUN touch /var/log/cron.log

# Start busybox crond in foreground (comes with Alpine)
CMD ["crond", "-f", "-d", "8"]
