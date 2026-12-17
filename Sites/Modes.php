<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites;

use App\Models\Site;

/**
 * What a backup of a site holds, by the kind of site.
 */
final class Modes
{
    /** Found out at every backup: Docker, then Laravel, then WordPress, else the whole site. */
    public const string AUTO = 'auto';

    /** The whole site and the database named in wp-config.php, without the caches of WordPress. */
    public const string WORDPRESS = 'wordpress';

    /** Deployed from a repository: storage, .env and what its release links to outside the releases. Otherwise the whole site without node_modules. The database named in .env. */
    public const string LARAVEL = 'laravel';

    /** The whole site with its compose files, the databases of its containers as dumps, their volumes and the images no registry has. */
    public const string DOCKER = 'docker';

    /** The whole directory of the site, as before there were modes. */
    public const string SITE = 'site';

    /** Only the files, folders and databases listed. */
    public const string CUSTOM = 'custom';

    public const array ALL = [self::AUTO, self::WORDPRESS, self::LARAVEL, self::DOCKER, self::SITE, self::CUSTOM];

    public const array LABELS = [
        self::AUTO => 'Automatic',
        self::WORDPRESS => 'WordPress',
        self::LARAVEL => 'Laravel',
        self::DOCKER => 'Docker',
        self::SITE => 'Whole site',
        self::CUSTOM => 'Only what is listed',
    ];

    /**
     * A file or folder that may be listed by hand: relative to the site, or absolute. Plain characters, no way up.
     */
    public static function validPath(string $path): bool
    {
        return mb_strlen($path) <= 500 && preg_match('#^/?[A-Za-z0-9_.@+ -]+(/[A-Za-z0-9_.@+ -]+)*/?$#', $path) === 1
            && ! in_array('..', explode('/', $path), true) && ! in_array('.', explode('/', trim($path, '/')), true);
    }

    /**
     * Whether only storage and .env of a Laravel site are needed: its code comes back with the next deployment.
     */
    public static function deployed(Site $site): bool
    {
        return filled($site->repository) && $site->isAutoDeployment();
    }

    /**
     * What a backup in this mode holds, in a few words.
     */
    public static function describe(string $mode, bool $deployed): string
    {
        return match ($mode) {
            self::WORDPRESS => 'the whole site without caches, and its database',
            self::LARAVEL => $deployed ? 'storage, .env and what the release shares (the code comes with the next deployment), and the database' : 'the whole site without node_modules, and the database',
            self::DOCKER => 'the site with its compose files, the databases of its containers, their volumes, and images no registry has',
            self::SITE => 'the whole directory of the site',
            self::CUSTOM => 'only what is listed',
            default => 'what the kind of site needs, found out at every backup',
        };
    }
}
