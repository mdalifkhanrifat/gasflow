# The nightly backup: the same pg_dump as the server, and restic.
FROM postgres:18.7-alpine
RUN apk add --no-cache restic
COPY docker/backup/backup.sh /usr/local/bin/backup
ENTRYPOINT []
CMD ["backup", "schedule"]
