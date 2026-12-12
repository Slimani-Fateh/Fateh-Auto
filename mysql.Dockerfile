FROM mysql:8.4
COPY database/schema.sql /docker-entrypoint-initdb.d/10-schema.sql
COPY database/seed.sql /docker-entrypoint-initdb.d/20-seed.sql
