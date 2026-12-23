-- Runs only when the MySQL volume is created for the first time (docker-entrypoint-initdb.d).
-- Separate database for PHPUnit, so tests never touch the application data.
CREATE DATABASE IF NOT EXISTS file_storage_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON file_storage_testing.* TO 'app'@'%';
FLUSH PRIVILEGES;
