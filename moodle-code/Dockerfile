FROM moodlehq/moodle-php-apache:8.6@sha256:47a1d34a5f742ff91a8fd61f5f32d4de65e5c19e9565470c4989bc75116461ca
RUN apt-get update && apt-get install -y --no-install-recommends poppler-utils && rm -rf /var/lib/apt/lists/*

# Composer and moodle-cs are pinned: the composer phar is verified by its sha256 checksum.
ARG COMPOSER_VERSION=2.11.4
ARG COMPOSER_SHA256=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
ARG MOODLE_CS_VERSION=3.10.0

RUN set -eux; \
    php -r "copy('https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar', '/usr/local/bin/composer');"; \
    echo "${COMPOSER_SHA256}  /usr/local/bin/composer" | sha256sum -c -; \
    chmod +x /usr/local/bin/composer; \
    composer --version; \
    composer global config allow-plugins.dealerdirect/phpcodesniffer-composer-installer true; \
    composer create-project --no-interaction --ignore-platform-reqs \
        "moodlehq/moodle-cs:${MOODLE_CS_VERSION}" /opt/moodle-cs; \
    ln -sf /opt/moodle-cs/vendor/bin/phpcs /usr/local/bin/phpcs; \
    ln -sf /opt/moodle-cs/vendor/bin/phpcbf /usr/local/bin/phpcbf
