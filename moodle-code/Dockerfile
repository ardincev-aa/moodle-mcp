FROM moodlehq/moodle-php-apache:8.3
RUN apt-get update && apt-get install -y --no-install-recommends poppler-utils && rm -rf /var/lib/apt/lists/*

RUN php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');" \
    && php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer \
    && rm -f /tmp/composer-setup.php \
    && composer global config allow-plugins.dealerdirect/phpcodesniffer-composer-installer true \
    && composer create-project --no-interaction --ignore-platform-reqs moodlehq/moodle-cs /opt/moodle-cs \
    && ln -sf /opt/moodle-cs/vendor/bin/phpcs /usr/local/bin/phpcs \
    && ln -sf /opt/moodle-cs/vendor/bin/phpcbf /usr/local/bin/phpcbf
