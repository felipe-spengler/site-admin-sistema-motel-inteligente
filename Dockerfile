FROM php:8.2.35-apache

# Mitigação de vulnerabilidade PHP2Shell / Upload progress
RUN echo "session.upload_progress.enabled=0" > /usr/local/etc/php/conf.d/security.ini

# Install system dependencies (git, unzip, tzdata, libs GD para compressão de fotos da vitrine)
RUN apt-get update && apt-get install -y git unzip tzdata libpng-dev libjpeg62-turbo-dev libwebp-dev && rm -rf /var/lib/apt/lists/*

# Install mysqli, pdo_mysql, gd e exif (rotação correta de fotos de celular)
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install mysqli pdo pdo_mysql gd exif \
    && docker-php-ext-enable mysqli pdo_mysql

# Limites de upload adequados para galeria multi-fotos pelo celular
RUN printf "upload_max_filesize=20M\npost_max_size=64M\nmax_file_uploads=20\n" > /usr/local/etc/php/conf.d/uploads.ini

# Define timezone no sistema
ENV TZ=America/Sao_Paulo
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# 🔥 Define timezone no PHP (ESSA LINHA FALTAVA)
RUN echo "date.timezone=America/Sao_Paulo" > /usr/local/etc/php/conf.d/timezone.ini

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Copy application files
COPY . /var/www/html/

# Set working directory
WORKDIR /var/www/html

# Composer install
RUN if [ -f "./api/composer.json" ]; then cd api && composer install --no-dev --optimize-autoloader; fi
RUN if [ -f "composer.json" ]; then composer install --no-dev --optimize-autoloader; fi

# Garante pasta persistente de fotos da vitrine e permissões
RUN mkdir -p /var/www/html/imagens/vitrine /var/www/html/imagens/produtos \
    && chown -R www-data:www-data /var/www/html/

# Enable Apache modules
RUN a2enmod rewrite headers

# Expose port
EXPOSE 80
