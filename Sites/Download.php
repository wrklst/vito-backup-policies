<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites;

use App\StorageProviders\S3;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;

/**
 * A link to download the archive of a backup straight from the storage. The link is signed and good for an hour;
 * the archive does not travel through Vito.
 */
final class Download
{
    public const int MINUTES = 60;

    /**
     * @return string|null Null when the storage cannot hand out links (a directory on the server).
     */
    public static function url(SiteRun $run): ?string
    {
        $storage = $run->storage;
        $provider = $storage?->provider();

        if ($run->status !== SiteRun::CREATED || $run->path === null || $storage === null || ! $provider instanceof S3) {
            return null;
        }

        $provider->buildClientConfig();
        $client = $provider->getClient();

        $command = $client->getCommand('GetObject', [
            'Bucket' => $storage->credentials['bucket'],
            'Key' => $run->path,
            'ResponseContentDisposition' => 'attachment; filename="'.basename($run->path).'"',
        ]);

        return (string) $client->createPresignedRequest($command, '+'.self::MINUTES.' minutes')->getUri();
    }
}
