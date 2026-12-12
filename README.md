# Backup Policies for VitoDeploy

A plugin for [VitoDeploy](https://vitodeploy.com) that does two things Vito does not:

- **Set up backups through the API.** One call gives a site a backup of its files and one of its database. Vito's
  own API has no endpoints for backups.
- **Keep backups by a policy** of daily, weekly, monthly and yearly backups, instead of "the newest N". The default
  is 7 daily, 4 weekly, 12 monthly and one of every year.

The backups themselves are Vito's: they are taken, stored, listed and restored by Vito, and show up on the Backups
page of the server as always. The plugin creates them and decides which of their files are deleted.

## How the retention works

Every backup under a policy is taken once a day. Each hour the plugin looks at the finished files of the backup and
keeps the newest file of

- each of the last 7 days that have a backup,
- each of the last 4 weeks (Monday to Sunday),
- each of the last 12 months,
- every year, or of the last N years if a number is given.

Everything else is deleted through Vito, which removes it from the storage as well. One file can stand for several
periods, so with the default a backup holds at most 7 + 4 + 12 files plus one per year, and usually a few less.

Details that matter:

- Days without a backup do not count as days. After two weeks without backups the seven newest days that have one
  are kept.
- The newest file is never deleted, whatever the numbers say.
- Only finished archives are counted and deleted. A backup that is being taken or restored, or that failed, is
  left to Vito.
- Vito deletes the oldest files beyond its own "keep" number. The plugin sets that number to 100,000 for backups
  under a policy, and sets it back should somebody lower it, so that the policy decides alone.
- Every backup file is a full archive. Vito has no incremental backups, so the files of a site are stored up to 23
  times plus once per year.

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
| `yearly` | one of every year | How many years to keep one of |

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

## Limitations

- No user interface of its own. Policies are set through the API; the backups are visible in Vito.
- Paths cannot be excluded from a file backup; Vito archives the whole directory.
- The plugin calls Vito's internal backup actions, which are not a public interface. `bin/ci` runs the tests against
  a Vito release and the release branch, including Vito's cached routes and configuration.

## Development

```sh
bin/ci                  # against Vito 4.3.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

## License

AGPL-3.0, like VitoDeploy. See [LICENSE](LICENSE).
