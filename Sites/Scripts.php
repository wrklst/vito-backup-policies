<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SitePlan;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRestore;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;

/**
 * The shell scripts that take and restore a backup on the server.
 *
 * They run detached from the SSH session that starts them and write what they do to a log and their result to a
 * status file. A backup of a large site takes longer than any queue job may run; this way nothing waits on it.
 */
final class Scripts
{
    /**
     * Shell that writes a script to the server and starts it in the background.
     */
    public static function launch(string $directory, string $script): string
    {
        $marker = 'VITO_SITE_BACKUP_'.bin2hex(random_bytes(8));

        return <<<BASH
        set -e
        mkdir -p /home/vito/.site-backups {$directory}
        chmod 700 /home/vito/.site-backups {$directory}
        cat > {$directory}/run.sh <<'{$marker}'
        {$script}
        {$marker}
        chmod 700 {$directory}/run.sh
        : > {$directory}/log
        (setsid nohup bash {$directory}/run.sh > /dev/null 2>&1 &)
        echo started
        BASH;
    }

    /**
     * Shell that tells how a script is doing: its status file when it is done, the end of its log, and whether
     * it is still running.
     */
    public static function poll(string $directory): string
    {
        return <<<BASH
        echo '---STATUS---'
        cat {$directory}/status 2>/dev/null || true
        echo '---ALIVE---'
        pgrep -f {$directory}/run.sh > /dev/null && echo yes || echo no
        echo '---LOG---'
        tail -n 80 {$directory}/log 2>/dev/null || true
        BASH;
    }

    public static function forget(string $directory): string
    {
        return "sudo rm -rf {$directory}";
    }

    /**
     * What every script starts with: the log, the status file, and the cleanup that always runs.
     */
    private static function head(string $directory, string $cleanup): string
    {
        return <<<BASH
        #!/bin/bash
        set -uo pipefail
        R={$directory}
        exec >> "\$R/log" 2>&1
        # This file holds the credentials of the storage. bash has it open; it does not have to lie on the disk
        # while the backup runs, or for good when the server goes down in the middle of it.
        rm -f "\$R/run.sh"
        say() { echo "[\$(date +%H:%M:%S)] \$*"; }
        finish() { printf '%s\\n' "\$@" > "\$R/status.tmp" && mv "\$R/status.tmp" "\$R/status"; }
        fail() { say "FAILED: \$*"; finish "STATUS=failed" "MESSAGE=\$*"; exit 1; }
        cleanup() {
            {$cleanup}
            rm -f "\$R/run.sh"
            [ -f "\$R/status" ] || finish "STATUS=failed" "MESSAGE=The script stopped before it was done. The log tells where."
        }
        trap cleanup EXIT
        # pigz packs on every core; a large site is through several times sooner than with gzip.
        command -v pigz > /dev/null 2>&1 || sudo DEBIAN_FRONTEND=noninteractive timeout 120 apt-get install -y -q pigz > /dev/null 2>&1 || true
        GZ=\$(command -v pigz || command -v gzip)
        BASH;
    }

    /**
     * Take a backup: a copy of the files first, the databases dumped into it, then one archive straight to the storage.
     *
     * @param  list<string>  $databases  Databases that belong to the site for certain.
     * @param  list<string>  $candidates  Databases that belong to it if they exist.
     */
    public static function backup(SiteRun $run, Site $site, SitePlan $plan, Target $target, array $databases, array $candidates, string $manifest): string
    {
        $directory = $run->workDirectory();
        $path = escapeshellarg(rtrim($site->basePath(), '/'));
        $domain = escapeshellarg($site->domain);
        $key = (string) $run->path;
        $explicit = implode(' ', array_map('escapeshellarg', $databases));
        $maybe = implode(' ', array_map('escapeshellarg', $candidates));
        $excludes = implode("\n", array_map(
            fn (string $exclude): string => 'leave_out '.escapeshellarg(trim($exclude, '/')),
            self::excludes($plan),
        )) ?: 'true';
        $excluded = implode(' ', array_map(fn (string $exclude): string => escapeshellarg('EXCLUDE='.trim($exclude, '/')), self::excludes($plan)));

        return self::head($directory, 'sudo rm -rf "$R/snapshot"').<<<BASH

        SITE={$path}
        say "Backup of "{$domain}
        [ -d "\$SITE" ] || fail "The directory of the site does not exist: \$SITE"
        {$target->prepare()}

        # 1. A copy of the files, so that nothing changes while they are packed. Hard links make it in seconds and
        #    take no space; where they are not possible the files are copied.
        sudo rm -rf "\$R/snapshot" && sudo mkdir -p "\$R/snapshot/database"
        if sudo cp -al "\$SITE" "\$R/snapshot/files" 2> "\$R/copy.err"; then
            say "Copy of the files taken (hard links)"
        else
            say "Hard links are not possible here (\$(head -n 1 "\$R/copy.err")), copying the files"
            sudo rm -rf "\$R/snapshot/files"
            sudo rsync -a "\$SITE/" "\$R/snapshot/files/" || fail "The files of the site could not be copied."
        fi
        # What the plan leaves out is taken out of the copy. The site decides what its directories are: one that
        # is a link leads out of the copy, and what is removed here is removed as root. So only what really lies
        # inside the copy goes.
        leave_out() {
            local real
            real=\$(sudo realpath -m "\$R/snapshot/files/\$1") || return 0
            case "\$real" in "\$R/snapshot/files"/*) sudo rm -rf --one-file-system "\$real" ;; *) say "Not left out, it leads out of the site: \$1" ;; esac
        }
        {$excludes}
        FILES=\$(sudo find "\$R/snapshot/files" ! -type d | wc -l | tr -d ' ')
        BYTES=\$(sudo du -sb "\$R/snapshot/files" | cut -f1)
        say "\$FILES files, \$BYTES bytes"

        # 2. The databases of the site, dumped into the copy: files and data of one moment in one archive.
        DATABASES=""
        known() { sudo mysql -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '\$1'" 2>/dev/null | grep -qx 1; }
        for DB in {$explicit}; do
            known "\$DB" || fail "The database \$DB of the site does not exist on the server."
            DATABASES="\$DATABASES \$DB"
        done
        # WordPress names its database in wp-config.php.
        for CONFIG in \$(sudo find "\$R/snapshot/files" -maxdepth 3 -name wp-config.php -not -path '*/wp-content/*' 2>/dev/null | head -n 3); do
            FOUND=\$(sudo sed -nE "s/^[[:space:]]*define\\([[:space:]]*['\\"]DB_NAME['\\"][[:space:]]*,[[:space:]]*['\\"]([A-Za-z0-9_-]+)['\\"].*/\\1/p" "\$CONFIG" | head -n 1)
            [ -n "\$FOUND" ] && DATABASES="\$DATABASES \$FOUND"
        done
        for DB in {$maybe}; do DATABASES="\$DATABASES \$DB"; done
        DB_LINES=()
        for DB in \$(printf '%s\\n' \$DATABASES | awk 'NF && !seen[\$0]++'); do
            known "\$DB" || { say "No database named \$DB on this server, left out"; continue; }
            say "Dumping the database \$DB"
            sudo sh -c "set -o pipefail; mysqldump --single-transaction --quick --routines --triggers --no-tablespaces '\$DB' | gzip -c > '\$R/snapshot/database/\$DB.sql.gz'" || fail "The database \$DB could not be dumped."
            sudo sh -c "gunzip -c '\$R/snapshot/database/\$DB.sql.gz' | tail -c 300" | grep -q 'Dump completed' || fail "The dump of the database \$DB is not complete."
            TABLES=\$(sudo mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '\$DB' AND table_type = 'BASE TABLE'")
            DB_LINES+=("DB=\$DB:\$TABLES:\$(sudo stat -c %s "\$R/snapshot/database/\$DB.sql.gz")")
        done

        # 3. What the archive holds, for the restore.
        sudo tee "\$R/snapshot/manifest.json" > /dev/null <<'MANIFEST'
        {$manifest}
        MANIFEST
        printf '%s\\n' "FILES=\$FILES" "BYTES=\$BYTES" "\${DB_LINES[@]}" {$excluded} | sudo tee "\$R/snapshot/contents" > /dev/null

        # 4. One archive, packed and sent in one go. tar answers 1 when a file changed while it was read, which is
        #    no reason to give the backup up.
        say "Packing and sending the archive"
        sudo tar -C "\$R/snapshot" -cf - manifest.json contents database files 2> "\$R/tar.err" | "\$GZ" -c | {$target->store($key, '$((BYTES + 104857600))')}
        CODES=("\${PIPESTATUS[@]}")
        [ "\${CODES[0]}" -le 1 ] || fail "tar could not pack the site: \$(tail -n 1 "\$R/tar.err")"
        [ "\${CODES[1]}" -eq 0 ] || fail "The archive could not be compressed."
        [ "\${CODES[2]}" -eq 0 ] || fail "The archive could not be sent to the storage. The end of the log tells why."
        [ -s "\$R/tar.err" ] && say "tar noted: \$(sort -u "\$R/tar.err" | head -n 3 | tr '\\n' ' ')"

        # 5. It only counts when the storage has it.
        SIZE=\$({$target->size($key)} || true)
        [ -n "\$SIZE" ] && [ "\$SIZE" -gt 0 ] 2>/dev/null || fail "The storage does not report the archive after the upload."
        say "Done: \$FILES files and \$((\${#DB_LINES[@]})) database(s) in one archive of \$SIZE bytes"
        finish "STATUS=created" "SIZE=\$SIZE" "FILES=\$FILES" "\${DB_LINES[@]}"
        BASH;
    }

    /**
     * The paths a plan leaves out of the backup, as far as they are plain paths inside the site.
     *
     * @return list<string>
     */
    private static function excludes(SitePlan $plan): array
    {
        return array_values(array_filter(
            array_map(fn (string $exclude): string => trim($exclude, '/'), $plan->excludes ?? []),
            fn (string $exclude): bool => preg_match('#^[\w.@+-]+(/[\w.@+-]+)*$#', $exclude) === 1 && ! str_contains($exclude, '..'),
        ));
    }

    /**
     * Put a backup back: fetch and unpack the archive beside the site, then replace the files, the databases, or both.
     */
    public static function restore(SiteRestore $restore, SiteRun $run, Site $site, Target $target): string
    {
        $directory = $restore->workDirectory();
        $path = escapeshellarg(rtrim($site->basePath(), '/'));
        $domain = escapeshellarg($site->domain);
        $user = escapeshellarg($site->user);
        $what = $restore->what;
        $php = preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? $site->php_version : '';

        return self::head($directory, 'sudo rm -rf "$R/stage"').<<<BASH

        SITE={$path}
        WHAT={$what}
        say "Restore of "{$domain}" (\$WHAT) from the backup of {$run->created_at?->toDateTimeString()}"
        [ -d "\$SITE" ] || fail "The directory of the site does not exist: \$SITE"
        {$target->prepare()}

        # 1. Fetch and unpack beside the site. The site is untouched until the archive is complete.
        sudo rm -rf "\$R/stage" && sudo mkdir -p "\$R/stage"
        say "Fetching and unpacking the archive"
        {$target->read((string) $run->path)} | "\$GZ" -dc | sudo tar -xf - -C "\$R/stage"
        CODES=("\${PIPESTATUS[@]}")
        [ "\${CODES[0]}" -eq 0 ] || fail "The archive could not be fetched from the storage."
        [ "\${CODES[1]}" -eq 0 ] && [ "\${CODES[2]}" -eq 0 ] || fail "The archive could not be unpacked. Is there enough free space on the server?"
        sudo test -f "\$R/stage/manifest.json" && sudo test -d "\$R/stage/files" || fail "The archive is not a backup of a site."
        # An archive is only as trustworthy as the storage it comes from. What it unpacks is put in place as root, so
        # its parts have to be what a backup holds: plain files and directories, not links that lead elsewhere.
        for PART in manifest.json contents files database; do
            ! sudo test -L "\$R/stage/\$PART" || fail "The archive is not a backup of a site: \$PART is a link."
        done
        EXPECTED=\$(sudo sed -n 's/^FILES=//p' "\$R/stage/contents")
        UNPACKED=\$(sudo find "\$R/stage/files" ! -type d | wc -l | tr -d ' ')
        [ "\$UNPACKED" -ge "\${EXPECTED:-0}" ] || fail "The archive holds \$UNPACKED files, the backup had \$EXPECTED."

        # 2. The files: what the backup has replaces what is there, and what it does not have goes.
        if [ "\$WHAT" = all ] || [ "\$WHAT" = files ]; then
            say "Putting \$UNPACKED files back"
            # What the backup left out on purpose (caches) is not in it, and is not taken away from the site either.
            PROTECT=()
            while IFS= read -r LEFT_OUT; do [ -z "\$LEFT_OUT" ] || PROTECT+=("--exclude=/\$LEFT_OUT"); done < <(sudo sed -n 's/^EXCLUDE=//p' "\$R/stage/contents")
            sudo rsync -a --delete "\${PROTECT[@]}" "\$R/stage/files/" "\$SITE/" || fail "The files could not be put back."
            sudo chown -R -h {$user}:{$user} "\$SITE"
        fi

        # 3. The databases: emptied, then filled from the dump.
        RESTORED=0
        if [ "\$WHAT" = all ] || [ "\$WHAT" = database ]; then
            DATABASE_NAME='^[A-Za-z0-9_\$-]{1,64}\$'
            while IFS= read -r DUMP; do
                DB=\$(basename "\$DUMP" .sql.gz)
                # The name of the dump becomes the name of a database in commands that run as root.
                [[ "\$DB" =~ \$DATABASE_NAME ]] || fail "The archive holds a dump with a name that is not the name of a database."
                say "Putting the database \$DB back"
                sudo mysql -e "CREATE DATABASE IF NOT EXISTS \\`\$DB\\`" || fail "The database \$DB could not be created."
                DROP=\$(sudo mysql -N -e "SELECT CONCAT('DROP ', IF(table_type = 'VIEW', 'VIEW', 'TABLE'), ' IF EXISTS \\`', table_name, '\\`;') FROM information_schema.tables WHERE table_schema = '\$DB'")
                [ -z "\$DROP" ] || sudo mysql "\$DB" -e "SET FOREIGN_KEY_CHECKS = 0; \$DROP" || fail "The database \$DB could not be emptied."
                sudo sh -c "set -o pipefail; gunzip -c '\$DUMP' | mysql '\$DB'" || fail "The dump of \$DB could not be imported."
                RESTORED=\$((RESTORED + 1))
            done < <(sudo find "\$R/stage/database" -maxdepth 1 -type f -name '*.sql.gz' 2>/dev/null)
            [ "\$WHAT" != database ] || [ "\$RESTORED" -gt 0 ] || fail "The backup holds no database."
        fi

        [ -z "{$php}" ] || sudo systemctl reload php{$php}-fpm 2>/dev/null || true
        say "Done"
        finish "STATUS=restored" "FILES=\$UNPACKED" "DATABASES=\$RESTORED"
        BASH;
    }

    /**
     * Read a status file: one KEY=value a line, DB lines as name:tables:bytes.
     *
     * @return array{status: ?string, message: ?string, size: ?int, files: ?int, databases: list<array{name: string, tables: int, bytes: int}>}
     */
    public static function status(string $text): array
    {
        $result = ['status' => null, 'message' => null, 'size' => null, 'files' => null, 'databases' => []];

        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');

            match ($key) {
                'STATUS' => $result['status'] = trim($value),
                'MESSAGE' => $result['message'] = trim($value),
                'SIZE' => $result['size'] = (int) $value,
                'FILES' => $result['files'] = (int) $value,
                'DB' => $result['databases'][] = ['name' => explode(':', $value)[0], 'tables' => (int) (explode(':', $value)[1] ?? 0), 'bytes' => (int) (explode(':', $value)[2] ?? 0)],
                default => null,
            };
        }

        return $result;
    }
}
