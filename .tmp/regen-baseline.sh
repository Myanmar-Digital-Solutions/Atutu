set -euo pipefail
MYSQL_PWD="" mysql --host=127.0.0.1 --port=3306 --user=root \
  -e "DROP DATABASE IF EXISTS atutu_regen; CREATE DATABASE atutu_regen CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; DROP DATABASE IF EXISTS atutu_business_regen; CREATE DATABASE atutu_business_regen CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
DB_DATABASE=atutu_regen DB_BUSINESS_DATABASE=atutu_business_regen php artisan migrate --force --no-interaction > /dev/null
DB_DATABASE=atutu_regen DB_BUSINESS_DATABASE=atutu_business_regen php artisan schema:baseline
MYSQL_PWD="" mysql --host=127.0.0.1 --port=3306 --user=root -e "DROP DATABASE IF EXISTS atutu_regen; DROP DATABASE IF EXISTS atutu_business_regen;"
echo "regenerated from scratch rebuild"
