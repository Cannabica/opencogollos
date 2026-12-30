FROM postgres:19@sha256:a3b48114862b375a73475637947e96ac529f8833eb805f85e9b3c7257e5f03e8

ENV POSTGRES_DB=${DB_DATABASE:-opencogollos}
ENV POSTGRES_USER=${DB_USERNAME:-opencogollos}
ENV POSTGRES_PASSWORD=${DB_PASSWORD:-opencogollos_dev}

# Copiar scripts de inicialización personalizados
COPY ./docker/db/init-scripts/ /docker-entrypoint-initdb.d/
RUN chmod +x /docker-entrypoint-initdb.d/*.sh

# Configuraciones adicionales de PostgreSQL
COPY ./docker/db/postgresql.conf /etc/postgresql/postgresql.conf
COPY ./docker/db/pg_hba.conf /etc/postgresql/pg_hba.conf

EXPOSE 5432

CMD ["postgres", "-c", "config_file=/etc/postgresql/postgresql.conf"] 