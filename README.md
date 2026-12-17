# Backup Policies for VitoDeploy

A plugin for [VitoDeploy](https://vitodeploy.com) that backs up whole sites: files and databases in one archive,
every night, kept for as long as you set, with restore.

![The backups of all sites inside Vito, with how long they are kept and a backup that failed](docs/screenshot.png)

It also still offers its first feature, policies and API endpoints for Vito's own backups; see
[Policies for Vito's own backups](#policies-for-vitos-own-backups).

## Site backups

Vito backs up a directory or a database, each on its own schedule, by packing the live directory into a temporary
archive on the server. A site that is in use changes while it is packed, which fails the backup; files and database
are of different moments; and a large site needs its own size in free space once more.

The plugin takes backups differently:

1. **A copy first.** The files of the site are copied with hard links, which takes seconds and no space. Where hard
   links are not possible they are copied.
2. **The databases go into the copy.** WordPress names its database in `wp-config.php`; for other sites the databases
   are set with the plan, or the one named like the site user is taken.
3. **One archive, streamed.** The copy is packed (with `pigz` on all cores) and sent straight to the storage. Nothing
   is written to the server's disk first.
4. **Checked.** A backup only counts when the storage reports the archive.

The work runs on the server itself, detached from Vito, and writes a log; Vito looks after it once a minute. A
backup that runs for an hour is not cut off by a queue timeout, and a failed one tells what the server said.

**What a backup holds** depends on the kind of site. It is found out at every backup, or chosen per site under
"What is backed up":

| Kind | Files | Databases |
| --- | --- | --- |
| WordPress (has a `wp-config.php`) | The whole site without `wp-content/cache` and `wp-content/upgrade` | The one named in `wp-config.php` |
| Laravel (has an `artisan`), deployed from a repository with auto deployment | `storage`, `.env`, and whatever the current release links to outside the releases: shared folders, files kept per installation. The code comes back with the next deployment | The one named in `.env` (MySQL) |
| Laravel, not deployed | The whole site without `node_modules` | The one named in `.env` |
| Docker (a compose project lives in the site) | The whole site with its compose files, the volumes of the containers and their folders outside the site, images no registry has | Every database container (PostgreSQL, MySQL, MariaDB) as a dump of all its databases |
| Whole site (anything else) | The directory of the site | The ones listed, or the one named like the site user |
| Only what is listed | Nothing but the files and folders listed | Nothing but the databases listed |

**Files and folders listed by hand** are added in every mode: relative to the site, or, for an administrator of Vito,
anywhere on the server.

Images that can be pulled from a registry again are a cache and are not saved. The files of a running database
container are not copied either: they change while they are read, so its dump stands for them.

**Schedule.** Every night at 01:00 (Vito's timezone) every site without a backup of that night is put in line. On a
server one site is backed up after the other; servers run side by side. A failed backup is tried again after 20
minutes, three times a night at most, and the project is notified.

**Retention.** 7 daily, 4 weekly and 12 monthly backups by default, and none beyond a year. The numbers of days, weeks,
months and years are set at the top of the page for all sites (by an admin of Vito), and for a single site with
"Change" beside it. What is no longer kept is deleted after the next backup of the site. See below for the rules.

**Restore.** Any backup can be put back onto its site: files, databases, or both. The present state is backed up
first. The archive is fetched and unpacked beside the site and only then put in place; files the backup does not
have are removed, paths the plan leaves out are left alone, and the databases are emptied and filled from the dump.
Of a Laravel site deployed from a repository only its parts are put back; the releases stay as they are. The containers
of a Docker site are stopped while their files and volumes are put back, and started again after it. A database in a
container is started on empty data and filled from its dump; its data as it was stays beside it until that worked.

**Where.** On Vito's own Backups pages: "Backups" in the main navigation lists every site of every server, "Backups"
in the menu of a server the sites of that server. The plugin's page is shown there inside Vito's layout; Vito's own
list of backups is one link away. The page also has an address of its own, `/site-backups`.

**Download.** Every backup can be downloaded from the page as one `.tar.gz`, through a signed link of the S3 storage
that is good for an hour.

Storage providers of the types S3 (and compatible) and local are supported.

### API

Below `/api/projects/{project}/servers/{server}/site-backups`, with an API key of Vito:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/` | The sites of the server with their plan, their last backup and their last good one |
| `GET`, `PUT` | `/retention` | How long backups are kept of all sites without their own numbers, in the whole Vito. `PUT` takes an admin |
| `PUT` | `/sites/{site}` | Back the site up, or change how. With `run` the first backup starts at once |
| `POST` | `/sites/{site}/run` | Take a backup now |
| `GET` | `/sites/{site}/runs` | The backups of the site |
| `GET` | `/runs/{run}` | One backup with its log |
| `GET` | `/runs/{run}/download` | A signed link to download the archive from the storage, good for an hour |
| `DELETE` | `/runs/{run}` | Delete a backup and its archive |
| `POST` | `/runs/{run}/restore` | Restore it. Needs `confirm` with the domain; `what` is `all`, `files` or `database` |
| `GET` | `/restores/{restore}` | How a restore is doing, with its log |

`PUT /sites/{site}` takes `storage` (ID of a storage provider), `mode` (`auto`, `wordpress`, `laravel`, `docker`,
`site` or `custom`), `paths` (files and folders added by hand; absolute paths only from an administrator of Vito),
`databases` (list of names; left out, the plugin looks for them), `excludes` (paths inside the site that are left out, such as `wp-content/cache`), `enabled`, and
`daily`, `weekly`, `monthly`, `yearly`. Numbers that are sent become the site's own; `own_retention` = `false` takes it
back to the standard of all sites.

An archive holds `manifest.json` (what was backed up), `contents` (the mode, the parts and numbers to check against),
`database/<name>.sql.gz`, `files/` (the site, or the parts of it), `extra/` (files and folders listed outside the site)
and `docker/` (`dumps/`, `volumes/`, `binds/`, `images/`). It can be unpacked with `tar` anywhere.

### Auto deployment

Not a backup, but equally missing in Vito's API: `PUT /api/projects/{project}/servers/{server}/sites/{site}/auto-deployment`
with `enabled` (true or false) switches the deployment on every push on or off for a site that comes from a repository.

## Policies for Vito's own backups

The first version of the plugin worked on the backups Vito takes itself: it creates them through an API and decides
which of their files are deleted. These endpoints are still there.

## How the retention works

Every backup under a policy is taken once a day. Each hour the plugin looks at the finished files of the backup and
keeps the newest file of

- each of the last 7 days that have a backup,
- each of the last 4 weeks (Monday to Sunday),
- each of the last 12 months,
- each of the last N years, where a number of years is set; none by default.

Everything else is deleted through Vito, which removes it from the storage as well. One file can stand for several
periods, so with the default a backup holds at most 7 + 4 + 12 files, and usually a few less.

Details that matter:

- Days without a backup do not count as days. After two weeks without backups the seven newest days that have one
  are kept.
- The newest file is never deleted, whatever the numbers say.
- Only finished archives are counted and deleted. A backup that is being taken or restored, or that failed, is
  left to Vito.
- Vito deletes the oldest files beyond its own "keep" number. The plugin sets that number to 100,000 for backups
  under a policy, and sets it back should somebody lower it, so that the policy decides alone.
- Every backup file is a full archive. Vito has no incremental backups, so the files of a site are stored up to 23
  times.

## API

All endpoints are below `/api/projects/{project}/servers/{server}/backup-policies`, take an API key of Vito, and
need what the Backups page needs: read access to list, the right to manage the server's backups to change.

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/` | The backups of the server with their policy, number of files and last file |
| `POST` | `/sites/{site}` | Give a site its backups and policy. Existing backups of the same path or database are taken over |
| `PUT` | `/backups/{backup}` | Put an existing backup under a policy, or change its policy |
| `POST` | `/backups/{backup}/run` | Take a backup now, for example after its last run failed |
| `POST` | `/prune` | Apply the policies of the server now. With `dry_run` it only tells what would be deleted |

`POST /sites/{site}` takes:

| Field | Default | Meaning |
| --- | --- | --- |
| `storage` | required | ID of a storage provider of the project |
| `database` | name of the site user | Name of the site's database on the server. Vito does not record which database a site uses |
| `types` | `["file", "database"]` | Leave one out to back up only the other |
| `time` | spread over 01:00 to 04:59 | Time of day, `HH:MM`, in Vito's timezone. The files follow the database 30 minutes later |
| `daily`, `weekly`, `monthly` | 7, 4, 12 | How many of each to keep |
| `yearly` | 0 | How many years to keep one of. `null` keeps one of every year |

```sh
curl -X POST https://vito.example.com/api/projects/1/servers/2/backup-policies/sites/5 \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json" \
  -d storage=4 -d daily=7 -d weekly=4 -d monthly=12
```

Creating a backup in Vito takes the first one right away.

## Commands

```sh
php artisan backup-policies:prune            # runs every hour by itself
php artisan backup-policies:prune --dry-run  # only tell what would be deleted
```

## Installation

In Vito: **Admin → Plugins → Community**, install "Backup Policies", then enable it. Or install it from this
repository's URL.

Uninstalling removes the policies. The backups and their files stay; Vito's "keep" number of those backups stays at
100,000 until you change it on the Backups page.

## Security

- **Who may do what.** Seeing backups takes access to the server. Setting a plan, starting a backup, a download
  link, deleting and restoring take what Vito asks for changing the site or the server; the API additionally asks
  for a token with `write`. A restore needs the domain of the site typed or sent, because it replaces what is there.
- **What runs as root.** A backup reads every file of a site and dumps its databases, a restore writes them: both
  run as root through `sudo`, as scripts in `/home/vito/.site-backups`, a directory only the `vito` user can read.
- **The credentials of the storage** are in the environment of that script and nowhere else on the server. The
  script file is removed as soon as it has started, so they do not lie on the disk while a backup runs or after a
  server went down in the middle of one. Vito's server logs hold what the scripts print, not the scripts.
- **A site is not trusted.** Which database belongs to a WordPress site is read from its `wp-config.php`, as a
  plain name. What a plan leaves out of a backup is removed from the copy as root, so only where it really lies
  inside the copy: a directory of the site that is a link to somewhere else is not followed.
- **A storage is trusted, within limits.** An archive is unpacked and put in place as root, and its dumps are
  imported as the root user of the database. Whoever can write to the storage can therefore change a site by
  changing its backup; keep the storage as closed as the server. The plugin refuses what a backup never holds: an
  archive whose parts are links, and a dump whose name is not the name of a database (the name becomes part of
  commands).
- **Downloads** are links the storage signs for one hour. Whoever has the link has the archive for that hour.
- **The AWS CLI** is downloaded from Amazon over HTTPS and installed as root when a server has none, and only when
  the archive carries the PGP signature of the AWS CLI team (key `FB5D B77F D5C1 18B8 0511 ADA8 A631 0ACC 4672 475C`,
  part of the plugin). An archive without it is not unpacked.

## Limitations

- Policies for Vito's own backups are set through the API only, and cannot exclude paths.
- A Laravel site deployed from a repository keeps what is not in the repository only where it lies in `storage`, in
  `.env` or in what the release links to. Files that a deployment leaves in the directory of the site otherwise (an
  upload folder inside `public`, say) have to be listed by hand.
- Databases of Laravel sites are dumped when they are MySQL or MariaDB on the server; a PostgreSQL or SQLite database
  outside a container is not (SQLite inside `storage` is a file and is in the backup).
- The Docker mode has been run against stand-ins for Docker in the tests, not yet against a real Docker host. Restoring
  a database container replaces all of its databases with those of the dump.
- The plugin calls Vito's internal backup actions, which are not a public interface. `bin/ci` runs the tests against
  a Vito release and the release branch, including Vito's cached routes and configuration.

## Development

```sh
bin/ci                  # against Vito 4.3.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-backup-policies/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, sites and containers that are down, failed backups, new versions of Vito and its plugins. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| **Backup Policies** (this one) | Nightly backups of whole sites, files and databases in one archive, kept as long as you set, with download and restore. |
| [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

AGPL-3.0, like VitoDeploy. See [LICENSE](LICENSE).
