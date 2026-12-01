FROM php:8.5.2-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libicu-dev \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install pcntl intl \
    && pecl install igbinary \
    && docker-php-ext-enable igbinary

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

RUN { \
    echo "memory_limit = 1536M"; \
    echo "opcache.jit = off"; \
    echo "opcache.jit_buffer_size = 0"; \
} > "$PHP_INI_DIR/conf.d/challenge.ini"

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

CMD ["bash"]
