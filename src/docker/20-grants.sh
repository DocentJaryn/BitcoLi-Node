#!/bin/bash
# Práva aplikačního účtu nad dočasnými databázemi, které vznikají při obnově
# zálohy, a odstranění vývojářského účtu ze starších verzí.
#
# Nová instalace ho spustí sama. Na existující:
#   docker compose exec mariadb bash /docker-entrypoint-initdb.d/20-grants.sh

mariadb --protocol=socket -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
DROP USER IF EXISTS 'remoteuser'@'%';
GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}\`.* TO '${MYSQL_USER}'@'%';
GRANT ALL PRIVILEGES ON \`bitcoli\\_restore\\_tmp\\_%\`.* TO '${MYSQL_USER}'@'%';
GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}\\_old\\_%\`.* TO '${MYSQL_USER}'@'%';
FLUSH PRIVILEGES;
SQL
