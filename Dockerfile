FROM php:8.2-apache

# pdo_sqlite/sqlite3: banco de dados da aplicação (ValidacaoPN.db)
# zip: leitura de Parts Yorozu.xlsx e codigos_yorozu_colombia.xlsx (ZipArchive)
# dom/simplexml/xml: já vêm compilados por padrão na imagem oficial do PHP,
# não precisam de docker-php-ext-install.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        libsqlite3-dev \
    && docker-php-ext-install pdo_sqlite zip \
    && rm -rf /var/lib/apt/lists/*

# Bloqueia acesso HTTP direto a arquivos de banco de dados (defesa em
# profundidade - o banco já fica fora da pasta pública via DB_PATH, mas isso
# cobre qualquer *.db/*.sqlite que acabe na raiz do site).
COPY docker/apache-security.conf /etc/apache2/conf-enabled/zz-expedtron-security.conf

WORKDIR /var/www/html
COPY . /var/www/html/

# O volume de dados (ver docker-compose.yml) é montado em /var/www/data;
# garante que existe e pertence ao usuário do Apache mesmo antes do mount.
RUN mkdir -p /var/www/data \
    && chown -R www-data:www-data /var/www/html /var/www/data
