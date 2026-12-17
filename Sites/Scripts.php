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
     * Take a backup: a copy of what the site needs first, the databases dumped into it, then one archive straight to
     * the storage. What it holds depends on the mode, see Modes.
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
        $mode = escapeshellarg($plan->modeOrAuto());
        $deployed = Modes::deployed($site) ? 1 : 0;
        $explicit = implode(' ', array_map('escapeshellarg', $databases));
        $maybe = implode(' ', array_map('escapeshellarg', $candidates));
        $excludes = implode("\n", array_map(fn (string $exclude): string => 'drop '.escapeshellarg($exclude), self::excludes($plan))) ?: 'true';
        $extras = implode("\n", array_map(fn (string $extra): string => 'extra '.escapeshellarg($extra), self::paths($plan))) ?: 'true';

        return self::head($directory, self::stopped().'sudo rm -rf "$R/snapshot" "$R/work"').<<<BASH

        SITE={$path}
        MODE={$mode}
        DEPLOYED={$deployed}
        say "Backup of "{$domain}
        [ "\$MODE" = custom ] || [ -d "\$SITE" ] || fail "The directory of the site does not exist: \$SITE"
        {$target->prepare()}
        sudo rm -rf "\$R/snapshot" "\$R/work" && sudo mkdir -p "\$R/snapshot/database" "\$R/snapshot/files" "\$R/snapshot/extra" "\$R/snapshot/docker" && mkdir -p "\$R/work"
        LINES=()
        FILESET=none

        # A path of the site as it really is, relative to the site, or nothing when it leads out of it.
        inside() {
            local real
            real=\$(sudo realpath -m "\$SITE/\$1") || return 1
            case "\$real" in "\$SITE"/*) echo "\${real#"\$SITE"/}" ;; *) return 1 ;; esac
        }
        # A copy with hard links takes seconds and no space; where they are not possible, a real copy.
        copy() { sudo cp -al "\$1" "\$2" 2> /dev/null || { sudo rm -rf "\$2"; sudo cp -a "\$1" "\$2"; }; }
        take_site() {
            sudo rmdir "\$R/snapshot/files"
            if sudo cp -al "\$SITE" "\$R/snapshot/files" 2> "\$R/copy.err"; then
                say "Copy of the site taken (hard links)"
            else
                say "Hard links are not possible here (\$(head -n 1 "\$R/copy.err")), copying the files"
                sudo rm -rf "\$R/snapshot/files"
                sudo rsync -a "\$SITE/" "\$R/snapshot/files/" || fail "The files of the site could not be copied."
            fi
            FILESET=whole
        }
        # Parts of the site are noted first and copied together: one that lies inside another is in it already.
        PART_LIST=()
        take_part() { PART_LIST+=("\$1"); FILESET=parts; }
        copy_parts() {
            local part chosen=() taken
            while IFS= read -r part; do
                [ -n "\$part" ] || continue
                for taken in "\${chosen[@]}"; do [[ "\$part" == "\$taken"/* ]] && continue 2; done
                sudo mkdir -p "\$(dirname "\$R/snapshot/files/\$part")"
                copy "\$SITE/\$part" "\$R/snapshot/files/\$part" || fail "\$part could not be copied."
                chosen+=("\$part")
                LINES+=("PART=\$part")
                say "Taken: \$part"
            done < <(printf '%s\\n' "\${PART_LIST[@]}" | LC_ALL=C sort -u)
        }
        # Something the site does not need back, taken out of the copy. Only what really lies inside the copy goes,
        # and a restore leaves it alone on the site.
        drop() {
            [ "\$FILESET" = whole ] || return 0
            local real
            real=\$(sudo realpath -m "\$R/snapshot/files/\$1") || return 0
            case "\$real" in "\$R/snapshot/files"/*) sudo rm -rf --one-file-system "\$real"; LINES+=("EXCLUDE=\$1") ;; *) say "Not left out, it leads out of the site: \$1" ;; esac
        }
        # A file or folder that is listed by hand, in any mode.
        EXTRA_N=0
        extra() {
            local item=\$1 rel
            if [ "\${item#/}" = "\$item" ]; then
                rel=\$(inside "\$item") || { say "Not taken, it leads out of the site: \$item"; return 0; }
                sudo test -e "\$SITE/\$rel" || { say "Not there, left out: \$item"; return 0; }
                [ "\$FILESET" = whole ] || take_part "\$rel"
                return 0
            fi
            sudo test -e "\$item" || { say "Not there, left out: \$item"; return 0; }
            EXTRA_N=\$((EXTRA_N + 1))
            copy "\$item" "\$R/snapshot/extra/\$EXTRA_N" || fail "\$item could not be copied."
            LINES+=("EXTRA=\$EXTRA_N:\$item")
            say "Taken: \$item"
        }

        # 1. Which kind of site this is.
        DOCKER_IDS=()
        if [ "\$MODE" = auto ] || [ "\$MODE" = docker ]; then
            for ID in \$(sudo docker ps -aq 2> /dev/null || true); do
                WD=\$(sudo docker inspect -f '{{index .Config.Labels "com.docker.compose.project.working_dir"}}' "\$ID" 2> /dev/null || true)
                case "\$WD" in "\$SITE" | "\$SITE"/*) DOCKER_IDS+=("\$ID") ;; esac
            done
        fi
        LARAVEL_BASES=". current source shared .deploy/current .deploy/shared"
        has_artisan() { for B in \$LARAVEL_BASES; do sudo test -f "\$SITE/\$B/artisan" && return 0; done; return 1; }
        if [ "\$MODE" = auto ]; then
            MODE=site
            if [ \${#DOCKER_IDS[@]} -gt 0 ]; then
                MODE=docker
            elif has_artisan; then
                MODE=laravel
            elif [ -n "\$(sudo find "\$SITE" -maxdepth 3 -name wp-config.php -not -path '*/wp-content/*' 2> /dev/null | head -n 1)" ]; then
                MODE=wordpress
            fi
            say "Kind of site, found out: \$MODE"
        fi
        LINES+=("MODE=\$MODE")

        # 2. The files.
        case "\$MODE" in
            site | wordpress | docker) take_site ;;
            laravel)
                if [ "\$DEPLOYED" = 1 ]; then
                    say "Deployed from its repository: only storage and .env are needed"
                    for B in \$LARAVEL_BASES; do
                        for X in .env storage; do
                            sudo test -e "\$SITE/\$B/\$X" || continue
                            REL=\$(inside "\$B/\$X") || { say "Not taken, it leads out of the site: \$B/\$X"; continue; }
                            take_part "\$REL"
                        done
                    done
                    # What the current release links to outside the releases is shared between them and in no
                    # repository: shared folders such as public/videos -> videos, files kept per installation.
                    for B in current .deploy/current; do
                        sudo test -L "\$SITE/\$B" || continue
                        RELEASE=\$(sudo realpath "\$SITE/\$B")
                        case "\$RELEASE" in "\$SITE"/*) ;; *) continue ;; esac
                        while IFS= read -r LINK; do
                            REL=\$(inside "\${LINK#"\$SITE"/}") || continue
                            case "/\$REL/" in */releases/*) continue ;; esac
                            sudo test -e "\$SITE/\$REL" && take_part "\$REL"
                        done < <(sudo find "\$RELEASE" -maxdepth 4 -type l -not -path '*/vendor/*' -not -path '*/node_modules/*' 2> /dev/null)
                    done
                    [ "\$FILESET" = parts ] || fail "Neither .env nor storage was found in the site."
                else
                    take_site
                fi
                ;;
        esac
        {$excludes}
        if [ "\$MODE" = wordpress ]; then
            while IFS= read -r DIR; do drop "\${DIR#"\$R/snapshot/files"/}"; done < <(sudo find "\$R/snapshot/files" -maxdepth 4 -type d \( -path '*/wp-content/cache' -o -path '*/wp-content/upgrade' \) 2> /dev/null)
        fi
        if [ "\$MODE" = laravel ] && [ "\$FILESET" = whole ]; then
            while IFS= read -r DIR; do drop "\${DIR#"\$R/snapshot/files"/}"; done < <(sudo find "\$R/snapshot/files" -type d -name node_modules -prune 2> /dev/null)
        fi
        {$extras}
        [ \${#PART_LIST[@]} -eq 0 ] || copy_parts

        # 3. Docker: the databases of the containers as dumps, their volumes and folders, and images no registry has.
        if [ "\$MODE" = docker ]; then
            sudo mkdir -p "\$R/snapshot/docker/dumps" "\$R/snapshot/docker/volumes" "\$R/snapshot/docker/binds" "\$R/snapshot/docker/images"
            NAME_RULE='^[A-Za-z0-9][A-Za-z0-9_.-]*\$'
            declare -A SEEN=()
            BIND_N=0
            IMAGE_N=0
            for ID in "\${DOCKER_IDS[@]}"; do
                NAME=\$(sudo docker inspect -f '{{.Name}}' "\$ID" | sed 's#^/##')
                IMAGE=\$(sudo docker inspect -f '{{.Config.Image}}' "\$ID")
                PROJECT=\$(sudo docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "\$ID")
                SERVICE=\$(sudo docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "\$ID")
                RUNNING=\$(sudo docker inspect -f '{{.State.Running}}' "\$ID")
                [[ "\$NAME" =~ \$NAME_RULE ]] && [[ "\$PROJECT" =~ \$NAME_RULE ]] && [[ "\$SERVICE" =~ \$NAME_RULE ]] || { say "Left out, a container with an unusual name: \$NAME"; continue; }
                [ -n "\${SEEN[project:\$PROJECT]:-}" ] || LINES+=("PROJECT=\$PROJECT")
                SEEN[project:\$PROJECT]=1
                case "\$IMAGE" in
                    *postgres* | *pgvector* | *postgis* | *timescale*) KIND=postgres ;;
                    *mysql* | *mariadb* | *percona*) KIND=mysql ;;
                    *) KIND= ;;
                esac
                DUMPED=
                if [ -n "\$KIND" ] && [ "\$RUNNING" = true ]; then
                    say "Dumping the databases of the container \$NAME"
                    if [ "\$KIND" = postgres ]; then
                        sudo docker exec "\$ID" sh -c 'pg_dumpall -U "\${POSTGRES_USER:-postgres}"' | gzip -c > "\$R/work/\$NAME.sql.gz"
                    else
                        sudo docker exec "\$ID" sh -c '\$(command -v mariadb-dump || command -v mysqldump) --all-databases --single-transaction --routines --triggers -uroot -p"\${MYSQL_ROOT_PASSWORD:-\$MARIADB_ROOT_PASSWORD}"' | gzip -c > "\$R/work/\$NAME.sql.gz"
                    fi
                    gunzip -c "\$R/work/\$NAME.sql.gz" | tail -c 400 | grep -qE 'dump complete|Dump completed' || fail "The databases of the container \$NAME could not be dumped."
                    sudo mv "\$R/work/\$NAME.sql.gz" "\$R/snapshot/docker/dumps/\$NAME.sql.gz"
                    LINES+=("DOCKER_DB=\$NAME:\$KIND:\$PROJECT:\$SERVICE:\$(sudo stat -c %s "\$R/snapshot/docker/dumps/\$NAME.sql.gz")")
                    DUMPED=1
                elif [ -n "\$KIND" ]; then
                    say "The database container \$NAME is stopped: its files are taken as they lie"
                fi
                while IFS='|' read -r TYPE VOLUME SOURCE; do
                    [ -n "\$TYPE" ] || continue
                    if [ -n "\$DUMPED" ]; then
                        # The files of a database that runs change while they are read; the dump stands for them.
                        if [ "\$TYPE" = bind ]; then case "\$SOURCE" in "\$SITE"/*) drop "\${SOURCE#"\$SITE"/}" ;; esac; fi
                        LINES+=("DATA=\$NAME:\$TYPE:\${VOLUME:-\$SOURCE}")
                        continue
                    fi
                    if [ "\$TYPE" = volume ]; then
                        [[ "\$VOLUME" =~ \$NAME_RULE ]] && [ -z "\${SEEN[volume:\$VOLUME]:-}" ] || continue
                        SEEN[volume:\$VOLUME]=1
                        copy "\$SOURCE" "\$R/snapshot/docker/volumes/\$VOLUME" || fail "The volume \$VOLUME could not be copied."
                        LINES+=("VOLUME=\$VOLUME:\$PROJECT")
                        say "Volume taken: \$VOLUME"
                    elif [ "\$TYPE" = bind ]; then
                        case "\$SOURCE" in "\$SITE" | "\$SITE"/*) continue ;; esac
                        [ -z "\${SEEN[bind:\$SOURCE]:-}" ] || continue
                        SEEN[bind:\$SOURCE]=1
                        case "\$SOURCE" in
                            /home/* | /srv/* | /opt/* | /data/* | /mnt/* | /var/www/*)
                                BIND_N=\$((BIND_N + 1))
                                copy "\$SOURCE" "\$R/snapshot/docker/binds/\$BIND_N" || fail "\$SOURCE could not be copied."
                                LINES+=("BIND=\$BIND_N:\$PROJECT:\$SOURCE")
                                say "Folder of a container taken: \$SOURCE" ;;
                            *) say "Left out, a folder of the system: \$SOURCE" ;;
                        esac
                    fi
                done < <(sudo docker inspect -f '{{range .Mounts}}{{.Type}}|{{.Name}}|{{.Source}}{{"\\n"}}{{end}}' "\$ID")
                # An image a registry has is only a cache. One that exists nowhere else is taken along.
                IMAGE_ID=\$(sudo docker inspect -f '{{.Image}}' "\$ID")
                if [ -z "\${SEEN[image:\$IMAGE_ID]:-}" ] && [ "\$(sudo docker image inspect -f '{{len .RepoDigests}}' "\$IMAGE_ID" 2> /dev/null || echo 1)" = 0 ]; then
                    SEEN[image:\$IMAGE_ID]=1
                    IMAGE_N=\$((IMAGE_N + 1))
                    say "Saving the image \$IMAGE: no registry has it"
                    sudo docker save "\$IMAGE" -o "\$R/snapshot/docker/images/\$IMAGE_N.tar" || fail "The image \$IMAGE could not be saved."
                    LINES+=("IMAGE=\$IMAGE_N:\$IMAGE")
                fi
            done
            [ \${#DOCKER_IDS[@]} -gt 0 ] || say "No container of the site was found"
        fi

        FILES=\$(sudo find "\$R/snapshot/files" "\$R/snapshot/extra" "\$R/snapshot/docker" ! -type d | wc -l | tr -d ' ')
        BYTES=\$(sudo du -sbc "\$R/snapshot/files" "\$R/snapshot/extra" "\$R/snapshot/docker" | tail -n 1 | cut -f1)
        say "\$FILES files, \$BYTES bytes"

        # 4. The databases of the site, dumped into the copy: files and data of one moment in one archive.
        DATABASES=""
        known() { sudo mysql -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '\$1'" 2>/dev/null | grep -qx 1; }
        for DB in {$explicit}; do
            known "\$DB" || fail "The database \$DB of the site does not exist on the server."
            DATABASES="\$DATABASES \$DB"
        done
        if [ "\$MODE" = wordpress ] || [ "\$MODE" = site ]; then
            # WordPress names its database in wp-config.php.
            for CONFIG in \$(sudo find "\$R/snapshot/files" -maxdepth 3 -name wp-config.php -not -path '*/wp-content/*' 2>/dev/null | head -n 3); do
                FOUND=\$(sudo sed -nE "s/^[[:space:]]*define\\([[:space:]]*['\\"]DB_NAME['\\"][[:space:]]*,[[:space:]]*['\\"]([A-Za-z0-9_-]+)['\\"].*/\\1/p" "\$CONFIG" | head -n 1)
                [ -n "\$FOUND" ] && DATABASES="\$DATABASES \$FOUND"
            done
        fi
        if [ "\$MODE" = laravel ]; then
            # Laravel names its database in .env.
            for B in \$LARAVEL_BASES; do
                sudo test -f "\$SITE/\$B/.env" || continue
                CONNECTION=\$(sudo grep -E '^[[:space:]]*DB_CONNECTION=' "\$SITE/\$B/.env" | tail -n 1 | cut -d= -f2- | tr -d "\\"' \\r")
                FOUND=\$(sudo grep -E '^[[:space:]]*DB_DATABASE=' "\$SITE/\$B/.env" | tail -n 1 | cut -d= -f2- | tr -d "\\"' \\r")
                case "\${CONNECTION:-mysql}" in
                    mysql | mariadb) [[ "\$FOUND" =~ ^[A-Za-z0-9_-]+\$ ]] && DATABASES="\$DATABASES \$FOUND" ;;
                    *) say "The database of the site is \$CONNECTION, not MySQL: it is not dumped here" ;;
                esac
                break
            done
        fi
        [ "\$MODE" = custom ] || for DB in {$maybe}; do DATABASES="\$DATABASES \$DB"; done
        DB_LINES=()
        for DB in \$(printf '%s\\n' \$DATABASES | awk 'NF && !seen[\$0]++'); do
            known "\$DB" || { say "No database named \$DB on this server, left out"; continue; }
            say "Dumping the database \$DB"
            sudo sh -c "set -o pipefail; mysqldump --single-transaction --quick --routines --triggers --no-tablespaces '\$DB' | gzip -c > '\$R/snapshot/database/\$DB.sql.gz'" || fail "The database \$DB could not be dumped."
            sudo sh -c "gunzip -c '\$R/snapshot/database/\$DB.sql.gz' | tail -c 300" | grep -q 'Dump completed' || fail "The dump of the database \$DB is not complete."
            TABLES=\$(sudo mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '\$DB' AND table_type = 'BASE TABLE'")
            DB_LINES+=("DB=\$DB:\$TABLES:\$(sudo stat -c %s "\$R/snapshot/database/\$DB.sql.gz")")
        done
        [ "\$FILESET" != none ] || [ "\$EXTRA_N" -gt 0 ] || [ \${#DB_LINES[@]} -gt 0 ] || fail "Nothing was found to back up."

        # 5. What the archive holds, for the restore.
        sudo tee "\$R/snapshot/manifest.json" > /dev/null <<'MANIFEST'
        {$manifest}
        MANIFEST
        printf '%s\\n' "FILES=\$FILES" "BYTES=\$BYTES" "FILESET=\$FILESET" "\${LINES[@]}" "\${DB_LINES[@]}" | sudo tee "\$R/snapshot/contents" > /dev/null

        # 6. One archive, packed and sent in one go. tar answers 1 when a file changed while it was read, which is
        #    no reason to give the backup up.
        say "Packing and sending the archive"
        sudo tar -C "\$R/snapshot" -cf - manifest.json contents database files extra docker 2> "\$R/tar.err" | "\$GZ" -c | {$target->store($key, '$((BYTES + 104857600))')}
        CODES=("\${PIPESTATUS[@]}")
        [ "\${CODES[0]}" -le 1 ] || fail "tar could not pack the site: \$(tail -n 1 "\$R/tar.err")"
        [ "\${CODES[1]}" -eq 0 ] || fail "The archive could not be compressed."
        [ "\${CODES[2]}" -eq 0 ] || fail "The archive could not be sent to the storage. The end of the log tells why."
        [ -s "\$R/tar.err" ] && say "tar noted: \$(sort -u "\$R/tar.err" | head -n 3 | tr '\\n' ' ')"

        # 7. It only counts when the storage has it.
        SIZE=\$({$target->size($key)} || true)
        [ -n "\$SIZE" ] && [ "\$SIZE" -gt 0 ] 2>/dev/null || fail "The storage does not report the archive after the upload."
        say "Done: \$FILES files and \$((\${#DB_LINES[@]})) database(s) in one archive of \$SIZE bytes"
        finish "STATUS=created" "SIZE=\$SIZE" "FILES=\$FILES" "MODE=\$MODE" "\${DB_LINES[@]}"
        BASH;
    }

    /**
     * Projects whose containers a script stopped are started again, whatever happens.
     */
    private static function stopped(): string
    {
        return 'while IFS= read -r P; do [ -z "$P" ] || sudo docker compose -p "$P" start > /dev/null 2>&1 || true; done < <(cat "$R/stopped" 2> /dev/null); rm -f "$R/stopped"; ';
    }

    /**
     * The files and folders a plan lists by hand: inside the site, or anywhere when an administrator listed them.
     *
     * @return list<string>
     */
    private static function paths(SitePlan $plan): array
    {
        return array_values(array_filter($plan->paths ?? [], fn (string $path): bool => Modes::validPath($path)));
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

        return self::head($directory, self::stopped().'sudo rm -rf "$R/stage"').<<<BASH

        SITE={$path}
        WHAT={$what}
        say "Restore of "{$domain}" (\$WHAT) from the backup of {$run->created_at?->toDateTimeString()}"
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
        for PART in manifest.json contents files database extra docker; do
            ! sudo test -L "\$R/stage/\$PART" || fail "The archive is not a backup of a site: \$PART is a link."
        done
        sudo mkdir -p "\$R/stage/extra" "\$R/stage/docker"
        line() { sudo sed -n "s/^\$1=//p" "\$R/stage/contents"; }
        EXPECTED=\$(line FILES)
        UNPACKED=\$(sudo find "\$R/stage/files" "\$R/stage/extra" "\$R/stage/docker" ! -type d | wc -l | tr -d ' ')
        [ "\$UNPACKED" -ge "\${EXPECTED:-0}" ] || fail "The archive holds \$UNPACKED files, the backup had \$EXPECTED."
        FILESET=\$(line FILESET)
        FILESET=\${FILESET:-whole}
        NAME_RULE='^[A-Za-z0-9][A-Za-z0-9_.-]*\$'
        PATH_RULE='^[A-Za-z0-9_.@+ -]+(/[A-Za-z0-9_.@+ -]+)*\$'
        stop_project() {
            [[ "\$1" =~ \$NAME_RULE ]] || fail "The archive names a project that is no project: \$1"
            grep -qx "\$1" "\$R/stopped" 2> /dev/null && return 0
            say "Stopping the containers of \$1"
            sudo docker compose -p "\$1" stop || fail "The containers of \$1 could not be stopped."
            echo "\$1" >> "\$R/stopped"
        }

        # 2. The files: what the backup has replaces what is there. Files are compared by their content: one that was
        #    changed without changing its size and time would be left as it is otherwise.
        if [ "\$WHAT" = all ] || [ "\$WHAT" = files ]; then
            while IFS= read -r P; do [ -z "\$P" ] || stop_project "\$P"; done < <(line PROJECT)
            if [ "\$FILESET" = whole ]; then
                [ -d "\$SITE" ] || fail "The directory of the site does not exist: \$SITE"
                say "Putting the files of the site back"
                # What the backup left out on purpose (caches, the data of databases that were dumped) is not in it,
                # and is not taken away from the site either.
                PROTECT=()
                while IFS= read -r LEFT_OUT; do [ -z "\$LEFT_OUT" ] || PROTECT+=("--exclude=/\$LEFT_OUT"); done < <(line EXCLUDE)
                sudo rsync -a --checksum --delete "\${PROTECT[@]}" "\$R/stage/files/" "\$SITE/" || fail "The files could not be put back."
                sudo chown -R -h {$user}:{$user} "\$SITE"
            elif [ "\$FILESET" = parts ]; then
                while IFS= read -r REL; do
                    [ -n "\$REL" ] || continue
                    [[ "\$REL" =~ \$PATH_RULE ]] && [[ "\$REL" != *..* ]] || fail "The archive names a path that is not one of the site: \$REL"
                    say "Putting \$REL back"
                    sudo mkdir -p "\$(dirname "\$SITE/\$REL")"
                    if sudo test -d "\$R/stage/files/\$REL"; then
                        sudo rsync -a --checksum --delete "\$R/stage/files/\$REL/" "\$SITE/\$REL/" || fail "\$REL could not be put back."
                    else
                        sudo rsync -a --checksum "\$R/stage/files/\$REL" "\$SITE/\$REL" || fail "\$REL could not be put back."
                    fi
                    sudo chown -R -h {$user}:{$user} "\$SITE/\$REL"
                done < <(line PART)
            fi
            while IFS= read -r ENTRY; do
                [ -n "\$ENTRY" ] || continue
                N=\${ENTRY%%:*}
                TO=\${ENTRY#*:}
                [[ "\$N" =~ ^[0-9]+\$ ]] && [[ "\$TO" = /* ]] && [[ "\$TO" != *..* ]] || fail "The archive names a path that is no path: \$TO"
                say "Putting \$TO back"
                sudo mkdir -p "\$(dirname "\$TO")"
                if sudo test -d "\$R/stage/extra/\$N"; then sudo rsync -a --checksum --delete "\$R/stage/extra/\$N/" "\$TO/"; else sudo rsync -a --checksum "\$R/stage/extra/\$N" "\$TO"; fi || fail "\$TO could not be put back."
            done < <(line EXTRA)
            while IFS= read -r ENTRY; do
                [ -n "\$ENTRY" ] || continue
                VOLUME=\${ENTRY%%:*}
                [[ "\$VOLUME" =~ \$NAME_RULE ]] || fail "The archive names a volume that is no volume: \$VOLUME"
                say "Putting the volume \$VOLUME back"
                sudo docker volume inspect "\$VOLUME" > /dev/null 2>&1 || sudo docker volume create "\$VOLUME" > /dev/null || fail "The volume \$VOLUME could not be created."
                TO=\$(sudo docker volume inspect -f '{{.Mountpoint}}' "\$VOLUME")
                sudo rsync -a --checksum --delete "\$R/stage/docker/volumes/\$VOLUME/" "\$TO/" || fail "The volume \$VOLUME could not be put back."
            done < <(line VOLUME)
            while IFS= read -r ENTRY; do
                [ -n "\$ENTRY" ] || continue
                N=\${ENTRY%%:*}
                TO=\${ENTRY#*:*:}
                [[ "\$N" =~ ^[0-9]+\$ ]] && [[ "\$TO" = /* ]] && [[ "\$TO" != *..* ]] || fail "The archive names a folder that is no folder: \$TO"
                say "Putting \$TO back"
                if sudo test -d "\$R/stage/docker/binds/\$N"; then sudo rsync -a --checksum --delete "\$R/stage/docker/binds/\$N/" "\$TO/"; else sudo rsync -a --checksum "\$R/stage/docker/binds/\$N" "\$TO"; fi || fail "\$TO could not be put back."
            done < <(line BIND)
            while IFS= read -r ENTRY; do
                [ -n "\$ENTRY" ] || continue
                N=\${ENTRY%%:*}
                IMAGE=\${ENTRY#*:}
                [[ "\$N" =~ ^[0-9]+\$ ]] || continue
                sudo docker image inspect "\$IMAGE" > /dev/null 2>&1 && continue
                say "Loading the image \$IMAGE"
                sudo docker load -i "\$R/stage/docker/images/\$N.tar" > /dev/null || fail "The image \$IMAGE could not be loaded."
            done < <(line IMAGE)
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

            # The databases in containers: the container starts on empty data and is filled from its dump. Its data
            # as it was stays beside it until that went through.
            while IFS= read -r ENTRY; do
                [ -n "\$ENTRY" ] || continue
                IFS=: read -r NAME KIND PROJECT SERVICE _ <<< "\$ENTRY"
                [[ "\$NAME" =~ \$NAME_RULE ]] && [[ "\$PROJECT" =~ \$NAME_RULE ]] && [[ "\$SERVICE" =~ \$NAME_RULE ]] || fail "The archive names a container that is no container: \$NAME"
                ID=\$(sudo docker ps -aq --filter "label=com.docker.compose.project=\$PROJECT" --filter "label=com.docker.compose.service=\$SERVICE" | head -n 1)
                [ -n "\$ID" ] || fail "The container of \$SERVICE in \$PROJECT does not exist on the server: start the project first."
                stop_project "\$PROJECT"
                say "Putting the databases of \$NAME back"
                ASIDE=()
                while IFS='|' read -r TYPE VOLUME SOURCE; do
                    [ -n "\$TYPE" ] || continue
                    grep -qxF "\$NAME:\$TYPE:\${VOLUME:-\$SOURCE}" < <(line DATA) || continue
                    sudo mv "\$SOURCE" "\$SOURCE.before-restore" || fail "The data of \$NAME could not be put aside."
                    sudo mkdir "\$SOURCE" && sudo chown --reference="\$SOURCE.before-restore" "\$SOURCE" && sudo chmod --reference="\$SOURCE.before-restore" "\$SOURCE"
                    ASIDE+=("\$SOURCE")
                done < <(sudo docker inspect -f '{{range .Mounts}}{{.Type}}|{{.Name}}|{{.Source}}{{"\\n"}}{{end}}' "\$ID")
                back() {
                    sudo docker stop "\$ID" > /dev/null 2>&1 || true
                    for S in "\${ASIDE[@]}"; do sudo rm -rf "\$S" && sudo mv "\$S.before-restore" "\$S"; done
                    fail "\$1 The data of \$NAME is as it was before."
                }
                SINCE=\$(date -u +%Y-%m-%dT%H:%M:%SZ)
                sudo docker start "\$ID" > /dev/null || back "The container \$NAME did not start."
                READY=
                for TRY in \$(seq 1 90); do
                    if sudo docker logs --since "\$SINCE" "\$ID" 2>&1 | grep -qE 'init process (complete|done)'; then
                        if [ "\$KIND" = postgres ]; then
                            sudo docker exec "\$ID" sh -c 'pg_isready -q -U "\${POSTGRES_USER:-postgres}"' && READY=1
                        else
                            sudo docker exec "\$ID" sh -c '\$(command -v mariadb-admin || command -v mysqladmin) ping --silent -uroot -p"\${MYSQL_ROOT_PASSWORD:-\$MARIADB_ROOT_PASSWORD}"' > /dev/null 2>&1 && READY=1
                        fi
                    fi
                    [ -n "\$READY" ] && break
                    sleep 2
                done
                [ -n "\$READY" ] || back "The container \$NAME did not get ready on empty data within three minutes."
                if [ "\$KIND" = postgres ]; then
                    gunzip -c "\$R/stage/docker/dumps/\$NAME.sql.gz" | sudo docker exec -i "\$ID" sh -c 'psql -q -U "\${POSTGRES_USER:-postgres}" -d postgres > /dev/null'
                else
                    gunzip -c "\$R/stage/docker/dumps/\$NAME.sql.gz" | sudo docker exec -i "\$ID" sh -c '\$(command -v mariadb || command -v mysql) -uroot -p"\${MYSQL_ROOT_PASSWORD:-\$MARIADB_ROOT_PASSWORD}"'
                fi
                CODES=("\${PIPESTATUS[@]}")
                [ "\${CODES[0]}" -eq 0 ] && [ "\${CODES[1]}" -eq 0 ] || back "The dump of \$NAME could not be imported."
                for S in "\${ASIDE[@]}"; do sudo rm -rf "\$S.before-restore"; done
                RESTORED=\$((RESTORED + 1))
            done < <(line DOCKER_DB)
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
     * @return array{status: ?string, message: ?string, size: ?int, files: ?int, mode: ?string, databases: list<array{name: string, tables: int, bytes: int}>}
     */
    public static function status(string $text): array
    {
        $result = ['status' => null, 'message' => null, 'size' => null, 'files' => null, 'mode' => null, 'databases' => []];

        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');

            match ($key) {
                'STATUS' => $result['status'] = trim($value),
                'MESSAGE' => $result['message'] = trim($value),
                'SIZE' => $result['size'] = (int) $value,
                'FILES' => $result['files'] = (int) $value,
                'MODE' => $result['mode'] = in_array(trim($value), Modes::ALL, true) ? trim($value) : null,
                'DB' => $result['databases'][] = ['name' => explode(':', $value)[0], 'tables' => (int) (explode(':', $value)[1] ?? 0), 'bytes' => (int) (explode(':', $value)[2] ?? 0)],
                default => null,
            };
        }

        return $result;
    }
}
