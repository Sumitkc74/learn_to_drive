# Learn to Drive backend — Docker image for Render's free web service.
# Build context is backend/ (see render.yaml at the repo root).
# Stage 1 builds the Vite frontend assets with Node 22 (Vite 8 requires it).
FROM node:22 AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# Stage 2 runs Laravel on Apache + PHP 8.3.
FROM php:8.3-apache
WORKDIR /var/www/html

# System libraries for the PHP extensions Laravel and its packages need,
# plus the PDF/OCR toolchain scripts/pdf_tools.py needs: Python 3, the
# Tesseract C library (tesserocr builds against it) and the Nepali and
# English language data. Without these, PDF preview and OCR fail on
# Render because config/pdf-tools.php defaults to a `python` binary
# that does not exist in this image.
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip curl gnupg postgresql-client libcurl4-openssl-dev libpng-dev libjpeg-dev libfreetype6-dev libzip-dev \
    libonig-dev libxml2-dev libwebp-dev libicu-dev libexif-dev libpq-dev \
    python3 python3-venv python3-dev build-essential pkg-config \
    libtesseract-dev libleptonica-dev tesseract-ocr tesseract-ocr-eng tesseract-ocr-nep \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql pdo_pgsql mbstring zip gd exif bcmath intl xml curl fileinfo opcache \
    && a2enmod rewrite headers expires \
    && rm -rf /var/lib/apt/lists/*

# Debian's Apache ships a built-in `Alias /icons/ "/usr/share/apache2/icons/"`
# (mods-available/alias.conf), which shadows this app's public/icons/
# PWA icons: /icons/icon-192.png 404s from Apache itself even though
# the file is in the image, while /css/... (no alias) serves fine.
# Drop that one alias so the app's icons are served.
RUN sed -i '\|Alias /icons/|d' /etc/apache2/mods-available/alias.conf \
    && ! grep -q 'Alias /icons/' /etc/apache2/mods-available/alias.conf

# Postgres backup needs pg_dump at least as new as the database server.
# The image is Debian trixie (13), which ships the PostgreSQL 17 client,
# while Aiven runs PostgreSQL 18 — and pg_dump refuses servers newer than
# itself, which is why the backup failed after the Postgres cutover.
# Install the PostgreSQL 18 client from PostgreSQL's own apt repository
# (PGDG), using the TRIXIE suite to match this image. If Aiven moves to
# a newer major, bump the client version here to match. The version check
# fails the build if the installed pg_dump is not 18.x.
# History: v1 (f3c893e) used the bookworm-pgdg suite — wrong release,
# so libpq5's libldap-2.5-0 dependency could not be satisfied on trixie.
# v2 (ec43e86) tried pre-installing libldap-2.5-0 — that package does
# not exist on trixie at all (trixie's LDAP library is libldap2).
# Both packages are pinned to their 18.7 trixie-pgdg revisions: unpinned,
# apt picks libpq5 19.0 (newest) from the same repo, and the client must
# stay on the 18 generation to match the server. If PGDG supersedes
# these revisions, bump the pins to the current 18.7 (or newer 18.x)
# revisions.
RUN curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc | gpg --dearmor -o /usr/share/keyrings/postgresql.gpg \
    && chmod 644 /usr/share/keyrings/postgresql.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/postgresql.gpg] https://apt.postgresql.org/pub/repos/apt trixie-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update && apt-get install -y --no-install-recommends postgresql-client-18=18.7-1.pgdg13+5 libpq5=18.7-1.pgdg13+2 \
    && pg_dump --version | grep -q ' 18\.' \
    && rm -rf /var/lib/apt/lists/*

# Backup encryption uses age (https://github.com/FiloSottile/age).
# The verified backup zip is encrypted with the BACKUP_AGE_PUBLIC_KEY
# recipient before it is stored or uploaded, so the file itself is
# locked even if it is downloaded or shared. Only the matching
# private key (held by the owner, never on the server) can decrypt
# it. Pinned to v1.3.2 with a checksum check; the release tarball
# also ships age-keygen, which is not needed in the image.
RUN curl -fsSL -o /tmp/age.tar.gz https://github.com/FiloSottile/age/releases/download/v1.3.2/age-v1.3.2-linux-amd64.tar.gz \
    && echo "cbe24006683f8eb669266162894b9a522a1af52f2665fbc63a4bb032ed26ac10  /tmp/age.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/age.tar.gz -C /tmp \
    && install -m 0755 /tmp/age/age /usr/local/bin/age \
    && age --version | grep -q 'v1.3.2' \
    && rm -rf /tmp/age.tar.gz /tmp/age

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Application source. .dockerignore keeps vendor, node_modules, .env and
# local build output out of the image; built assets come from stage 1.
COPY . /var/www/html
COPY --from=frontend /app/public/build /var/www/html/public/build

# Deployed-commit stamp, without guessing: hosts name the built
# commit differently (Render passes SOURCE_COMMIT as a build arg;
# Northflank passes only build arguments the service defines, so
# defining APP_DEPLOYED_COMMIT there — or any name below — is a
# one-time service setting, after which every build stamps itself
# with no manual env edit per deploy). The first candidate that is
# a real git SHA (7-40 hex) is written to .build-commit, which
# config/quality.php and the entrypoint read. No candidate, no
# stamp: the demo page then says the deployed commit is not
# recorded. It is never derived from the tested-commit metrics,
# the branch name, or a committed file (.dockerignore excludes
# .git, and .build-commit is gitignored).
ARG APP_DEPLOYED_COMMIT=
ARG SOURCE_COMMIT=
ARG GIT_COMMIT_SHA=
ARG COMMIT_SHA=
ARG NORTHFLANK_GIT_SHA=
RUN rm -f .build-commit; \
    for candidate in "$APP_DEPLOYED_COMMIT" "$SOURCE_COMMIT" "$GIT_COMMIT_SHA" "$COMMIT_SHA" "$NORTHFLANK_GIT_SHA"; do \
        case "$candidate" in \
            ''|*[!0-9a-fA-F]*) continue ;; \
        esac; \
        if [ "${#candidate}" -ge 7 ] && [ "${#candidate}" -le 40 ]; then \
            printf '%s' "$candidate" | tr 'A-F' 'a-f' > .build-commit; \
            break; \
        fi; \
    done; \
    if [ -f .build-commit ]; then echo "Deployed commit stamped: $(cat .build-commit)"; \
    else echo "No build-arg commit provided; deployed commit will be reported as not recorded."; fi

# Provision the PDF/OCR runtime the same way scripts/setup-ocr.ps1 does
# on Windows: Python modules in one fixed directory, Nepali + English
# language data in another, then a `check` run that fails the build if
# any piece is missing. The venv interpreter is used so pip never hits
# Debian's externally-managed-environment block, and --target keeps the
# module directory independent of the Python minor version. The language
# data is copied out of the Debian tessdata directory (whose versioned
# path varies) so the config value below never has to guess it.
RUN python3 -m venv /opt/ocr-venv \
    && /opt/ocr-venv/bin/pip install --no-cache-dir --disable-pip-version-check \
        --target /opt/ocr-python -r scripts/requirements-pdf-tools.txt tesserocr==2.10.0 \
    && mkdir -p /opt/ocr-tessdata \
    && cp /usr/share/tesseract-ocr/*/tessdata/nep.traineddata /usr/share/tesseract-ocr/*/tessdata/eng.traineddata /opt/ocr-tessdata/ \
    && /opt/ocr-venv/bin/python scripts/pdf_tools.py check --modules /opt/ocr-python --tessdata /opt/ocr-tessdata

# Point config/pdf-tools.php at the provisioned runtime above. These are
# image defaults; Render dashboard env vars still override them, and
# local development keeps using storage/app/private/ocr-* instead.
ENV PDF_OCR_PYTHON=/opt/ocr-venv/bin/python
ENV PDF_OCR_MODULES=/opt/ocr-python
ENV PDF_OCR_TESSDATA=/opt/ocr-tessdata

# Composer's post-autoload script runs artisan, which needs a .env file to
# exist at build time. This is the example file only — no secrets — and
# Render's runtime env vars override it when the container boots.
RUN cp .env.example .env

# .dockerignore excludes storage/framework/views (and cache/sessions/logs),
# and git does not track empty directories, so the image would otherwise
# have no storage/framework/views at all. config/view.php computes the
# compiled-view path with realpath(), which returns false for a missing
# directory — and Blade then throws "Please provide a valid cache path"
# on every page render. Create the directories explicitly.
# storage/app/* is gitignored too: without the app/private subdirectories
# the first root-run seeder creates them root-owned and www-data can no
# longer write inside them (see entrypoint.sh). Create them here as well;
# the chown below makes them www-data-owned.
RUN mkdir -p storage/framework/views storage/framework/cache storage/framework/sessions storage/logs storage/app/public storage/app/private/media storage/app/private/learning-content storage/app/private/backups

RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Apache must serve Laravel's public/ directory, not the repo root.
RUN sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' \
        /etc/apache2/sites-available/000-default.conf \
    && sed -i 's|<Directory /var/www/html>|<Directory /var/www/html/public>|' \
        /etc/apache2/apache2.conf

COPY docker/php-opcache.ini /usr/local/etc/php/conf.d/php-opcache.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80
ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
