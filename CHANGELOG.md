# Changelog

## 0.5.0

- **What a backup holds depends on the kind of site**, found out at every backup or chosen per site:
  - **WordPress**: the whole site without `wp-content/cache` and `wp-content/upgrade`, and the database named in
    `wp-config.php`.
  - **Laravel** deployed from a repository with auto deployment: `storage`, `.env` and whatever the current release
    links to outside the releases (shared folders, files kept per installation), and the database named in `.env`. The
    code comes back with the next deployment. Not deployed: the whole site without `node_modules`.
  - **Docker**: the whole site with its compose files, a dump of every database container, the volumes of the other
    containers and their folders outside the site, and images that no registry has. Images that can be pulled again
    are a cache and stay out.
  - **Whole site**: the directory of the site, as up to 0.4.
  - **Only what is listed**: nothing but the files, folders and databases listed for the site.
- **Files and folders listed by hand** are added in every mode: relative to the site, or anywhere on the server when an
  administrator of Vito lists them.
- A restore puts back what the backup holds and nothing else: parts of a Laravel site, files listed by hand, volumes
  and databases of containers. A database in a container is started on empty data and filled from its dump; its data
  as it was stays beside it until that went through. The containers of the site are stopped during the restore and
  started again after it.
- A restore compares files by their content: one that was changed without changing its size and time was left as it
  was.
- The kind of site and the lists are set on the page ("What is backed up") and over the API (`mode`, `paths`); every
  backup tells which mode it was taken in (`mode`).
- Archives of earlier versions are restored as before.

## 0.4.0

- **How long backups are kept is set on the page**: the number of days, weeks, months and years, at the top for all
  sites (by an admin of Vito) and with "Change" for a single site. Over the API with `GET` and `PUT …/retention`.
- **No yearly backups by default any more**: 7 daily, 4 weekly and 12 monthly, so nothing is older than about a year.
  **Plans that were never changed follow this after the update.** If you want yearly backups, set the number of years
  before the next night. Plans with other numbers keep them.

## 0.3.2

- The AWS CLI is only installed when its download carries the signature of the AWS CLI team. The archive and its
  signature are fetched from Amazon, the key is part of the plugin, and the check asks for the fingerprint of the
  key that signed. An archive that is not signed that way is not unpacked, and the backup says why it cannot upload.

## 0.3.1

Hardening after a review of the plugin's security. Nothing changes in how backups are taken or restored.

- Restore: a dump in an archive is only imported when its name is the name of a database. The name became part of
  commands that run as root, so an archive that was changed in the storage could have run anything.
- Restore: an archive whose `files`, `database`, `manifest.json` or `contents` is a link is refused. Its target
  would have been copied into the site.
- Backup: what a plan leaves out is only removed where it really lies inside the copy of the site. Through a
  directory of the site that is a link, the same path somewhere else on the server would have been deleted, as root.
- The script of a backup or restore, which holds the credentials of the storage, is removed from the disk as soon
  as it runs, not when it ends.
- README: a section on security.

## 0.3.0

- The backups are where one looks for them: Vito's Backups pages, the one in the main navigation and the one of every
  server, show the site backups of the plugin inside Vito's layout. On the page of a server only that server is
  shown. Vito's own list of backups stays one link away.
- Every backup can be downloaded from the page: a signed link of the S3 storage, good for an hour, so the archive
  does not travel through Vito. Also over the API: `GET …/site-backups/runs/{run}/download`.

## 0.2.1

- `DELETE …/backup-policies/backups/{backup}` deletes one of Vito's own backups with its files in the storage, for
  the move to the backups the plugin takes itself.
- `PUT /api/projects/{project}/servers/{server}/sites/{site}/auto-deployment` with `enabled` switches the auto
  deployment of a site on or off, which Vito only offers on the page of the site.

## 0.2.0

Backups of whole sites, taken by the plugin itself instead of through Vito's backups.

- One archive per site holds its files and its databases, so both are of the same moment and restore together.
- A copy of the files is taken first (hard links: seconds, no extra space), the databases are dumped into it, and
  the archive is packed from that copy and streamed to the storage. No temporary archive on the server, and files
  that change while a site is live no longer fail a backup.
- Every night at 01:00 the sites of a server are backed up one after the other; servers run side by side. A failed
  backup is tried again twice the same night, and the project is notified with the reason.
- The work runs on the server itself and is only looked after from Vito, so a backup of 80 GB is not cut off by a
  queue timeout.
- Restore of files, databases or both onto the site, after a backup of the present state.
- A page in Vito (`/site-backups`, also under the features of every server) and API endpoints under
  `…/servers/{server}/site-backups`.
- Storage: S3 compatible storages and local directories.

The endpoints for policies on Vito's own backups (`…/backup-policies`) stay as they were.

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
