# Changelog

## 0.1.2

- For a backup whose last run failed, the list also returns the end of the log of that run (`last_file.log`):
  what tar or the upload answered on the server. Vito itself only records that an SSH command failed.

## 0.1.1

- The list of backups tells why the last run of a backup failed, as Vito recorded it.
- `POST /backups/{backup}/run` takes a backup now.

## 0.1.0

- API endpoints to list the backups of a server, to give a site a backup of its files and of its database, and to
  put an existing backup under a policy.
- Retention by daily, weekly, monthly and yearly backups, applied every hour through Vito.
