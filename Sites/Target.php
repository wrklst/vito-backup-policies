<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Sites;

use App\Models\StorageProvider;
use InvalidArgumentException;

/**
 * Where archives go, as shell commands for the server: an S3 bucket, or a directory on the server itself.
 *
 * The archive is streamed. It is never written to the disk of the server first, so a site of 80 GB does not need
 * another 80 GB of free space to be backed up.
 */
final class Target
{
    /**
     * @param  array<string, string>  $settings
     */
    private function __construct(private string $kind, private array $settings) {}

    public static function supports(StorageProvider $storage): bool
    {
        return in_array($storage->provider, ['s3', 'wasabi', 'local'], true);
    }

    public static function for(StorageProvider $storage): self
    {
        if (! self::supports($storage)) {
            throw new InvalidArgumentException("Storage providers of the type \"{$storage->provider}\" are not supported for site backups yet. Use an S3 storage or a local directory.");
        }

        $credentials = $storage->credentials;

        if ($storage->provider === 'local') {
            return new self('local', ['path' => rtrim((string) $credentials['path'], '/')]);
        }

        return new self('s3', [
            'key' => (string) $credentials['key'],
            'secret' => (string) $credentials['secret'],
            'region' => (string) ($credentials['region'] ?? ''),
            'bucket' => (string) $credentials['bucket'],
            'endpoint' => self::endpoint($credentials),
            'prefix' => trim((string) ($credentials['path'] ?? ''), '/'),
        ]);
    }

    /**
     * The address of the storage: the one that is set, or the one of AWS for the region.
     *
     * @param  array<string, mixed>  $credentials
     */
    private static function endpoint(array $credentials): string
    {
        return filled($credentials['api_url'] ?? null) ? (string) $credentials['api_url'] : "https://s3.{$credentials['region']}.amazonaws.com";
    }

    /**
     * The place of an archive inside the storage, with the path the storage provider is set to.
     */
    public function key(string $path): string
    {
        $path = ltrim((string) preg_replace('#[^a-zA-Z0-9\-_./]#', '_', $path), '/');

        return $this->kind === 's3' && $this->settings['prefix'] !== '' ? "{$this->settings['prefix']}/{$path}" : $path;
    }

    /**
     * Shell lines that prepare the storage: its tool and its credentials.
     */
    public function prepare(): string
    {
        if ($this->kind === 'local') {
            return 'sudo mkdir -p '.escapeshellarg($this->settings['path']);
        }

        $export = fn (string $name, string $value): string => "export {$name}=".escapeshellarg($value);

        // The AWS CLI is installed in a directory of its own and under a lock: runs that start together on a new
        // server would otherwise unpack over each other and wait forever for an answer nobody gives.
        return implode("\n", [
            'if ! command -v aws >/dev/null 2>&1; then',
            '    say "Installing the AWS CLI"',
            '    (',
            '        flock 9',
            '        if ! command -v aws >/dev/null 2>&1; then',
            // Its installer runs as root, so the archive is only unpacked when Amazon signed it.
            '            T=$(mktemp -d) && cd "$T" || exit 1',
            '            if '.AwsCli::fetchVerified().'; then',
            '                unzip -q aws.zip && sudo ./aws/install --bin-dir /usr/local/bin --install-dir /usr/local/aws-cli --update >/dev/null',
            '            else',
            '                say "The AWS CLI was not installed: its download could not be fetched or does not carry the signature of the AWS CLI team."',
            '            fi',
            '            cd / && rm -rf "$T"',
            '        fi',
            '    ) 9>/home/vito/.site-backups/aws-install.lock',
            'fi',
            'command -v aws >/dev/null 2>&1 || fail "The AWS CLI could not be installed on the server."',
            // Storages that are not AWS itself refuse the checksums newer versions of the CLI send by default.
            'export AWS_REQUEST_CHECKSUM_CALCULATION=when_required',
            'export AWS_RESPONSE_CHECKSUM_VALIDATION=when_required',
            $export('AWS_ACCESS_KEY_ID', $this->settings['key']),
            $export('AWS_SECRET_ACCESS_KEY', $this->settings['secret']),
            $export('AWS_DEFAULT_REGION', $this->settings['region']),
            $export('AWS_ENDPOINT_URL', $this->settings['endpoint']),
        ]);
    }

    /**
     * A command that reads the archive from its standard input and stores it. `$bytes` is a shell expression for
     * the size before compression, which lets S3 choose parts large enough for big archives.
     */
    public function store(string $key, string $bytes): string
    {
        return $this->kind === 'local'
            ? 'sudo sh -c '.escapeshellarg('umask 077 && mkdir -p "$(dirname '.escapeshellarg($this->file($key)).')" && cat > '.escapeshellarg($this->file($key)))
            : 'aws s3 cp - '.escapeshellarg($this->url($key))." --expected-size \"{$bytes}\" --no-progress";
    }

    /**
     * A command that writes the archive to its standard output.
     */
    public function read(string $key): string
    {
        return $this->kind === 'local'
            ? 'sudo cat '.escapeshellarg($this->file($key))
            : 'aws s3 cp '.escapeshellarg($this->url($key)).' - --no-progress';
    }

    /**
     * A command that prints the size of the stored archive in bytes, or nothing when it is not there.
     */
    public function size(string $key): string
    {
        return $this->kind === 'local'
            ? 'sudo stat -c %s '.escapeshellarg($this->file($key)).' 2>/dev/null'
            : 'aws s3api head-object --bucket '.escapeshellarg($this->settings['bucket']).' --key '.escapeshellarg($key).' --query ContentLength --output text 2>/dev/null';
    }

    /**
     * A command that deletes the stored archive.
     */
    public function remove(string $key): string
    {
        return $this->kind === 'local'
            ? 'sudo rm -f '.escapeshellarg($this->file($key))
            : 'aws s3 rm '.escapeshellarg($this->url($key)).' --only-show-errors';
    }

    private function url(string $key): string
    {
        return "s3://{$this->settings['bucket']}/{$key}";
    }

    private function file(string $key): string
    {
        return "{$this->settings['path']}/{$key}";
    }
}
