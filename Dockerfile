
FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
    python3 \
    python3-venv \
    python3-pip \
    libgl1 \
    libglib2.0-0 \
    libgomp1 \
    libzip-dev \
    libcurl4-openssl-dev \
    ca-certificates \
    && docker-php-ext-install mysqli zip curl \
    && rm -rf /var/lib/apt/lists/*

# PHP upload configuration
RUN printf '%s\n' \
    'file_uploads=On' \
    'upload_max_filesize=64M' \
    'post_max_size=70M' \
    'max_execution_time=300' \
    'max_input_time=300' \
    'memory_limit=256M' \
    'upload_tmp_dir=/tmp' \
    > /usr/local/etc/php/conf.d/truthlens-upload.ini

WORKDIR /var/www/html

COPY . /var/www/html/

RUN python3 -m venv /opt/truthlens-venv

ENV PATH="/opt/truthlens-venv/bin:$PATH"

RUN pip install --no-cache-dir --upgrade pip && \
    pip install --no-cache-dir -r requirements.txt

RUN mkdir -p /var/www/html/uploads && \
    chown -R www-data:www-data /var/www/html/uploads && \
    chmod -R 755 /var/www/html && \
    chmod 1777 /tmp

RUN a2enmod rewrite

EXPOSE 80

CMD ["apache2-foreground"]
