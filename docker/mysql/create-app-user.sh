#!/bin/sh
set -eu

case "$POS_DB_PASSWORD" in
    ''|*[!A-Fa-f0-9]*)
        echo "POS_DB_PASSWORD must be a non-empty hexadecimal secret." >&2
        exit 1
        ;;
esac

case "$MYSQL_ADMIN_PASSWORD" in
    ''|*[!A-Za-z0-9]*)
        echo "MYSQL_ADMIN_PASSWORD must contain only letters and numbers." >&2
        exit 1
        ;;
esac

mysql --protocol=socket --user=root --password="$MYSQL_ROOT_PASSWORD" wonder_db <<SQL
CREATE USER IF NOT EXISTS 'wonder_pos_app'@'%' IDENTIFIED BY '$POS_DB_PASSWORD';
ALTER USER 'wonder_pos_app'@'%' IDENTIFIED BY '$POS_DB_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON wonder_db.* TO 'wonder_pos_app'@'%';
DROP USER IF EXISTS 'wonder_db_admin'@'%';
CREATE USER IF NOT EXISTS 'wonder'@'%' IDENTIFIED BY '$MYSQL_ADMIN_PASSWORD';
ALTER USER 'wonder'@'%' IDENTIFIED BY '$MYSQL_ADMIN_PASSWORD';
GRANT ALL PRIVILEGES ON wonder_db.* TO 'wonder'@'%';
DROP USER IF EXISTS 'wonderdb_admin'@'%';
SQL
