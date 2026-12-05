#!/bin/sh
# Dijalankan sekali saat volume MariaDB masih kosong.
# Membuat database + user untuk masing-masing tenant (password dari .env).
set -e
mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`tenant1_app\`;
CREATE USER IF NOT EXISTS 'tenant1_app'@'%' IDENTIFIED BY '${TENANT1_DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`tenant1_app\`.* TO 'tenant1_app'@'%';

CREATE DATABASE IF NOT EXISTS \`tenant2_app\`;
CREATE USER IF NOT EXISTS 'tenant2_app'@'%' IDENTIFIED BY '${TENANT2_DB_PASSWORD}';
GRANT ALL PRIVILEGES ON \`tenant2_app\`.* TO 'tenant2_app'@'%';

FLUSH PRIVILEGES;
SQL
