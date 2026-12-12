<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Actions;

use App\Actions\Backup\ManageBackup;
use App\Enums\BackupType;
use App\Models\Backup;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\BackupPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Gives a site a backup of its files and one of its database, both taken daily, and the policy that decides how
 * long their files are kept. Backups that exist already are taken over instead of being created twice.
 */
class ApplyPolicy
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{backups: list<array<string, mixed>>, notes: list<string>}
     */
    public function toSite(Server $server, Site $site, array $input, User $actor): array
    {
        $input = Validator::make($input, [
            'storage' => ['required', 'integer'],
            'database' => ['nullable', 'string', 'max:64'],
            'types' => ['nullable', 'array'],
            'types.*' => [Rule::in([BackupType::FILE->value, BackupType::DATABASE->value])],
            'time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            ...self::policyRules(),
        ])->validate();

        $types = $input['types'] ?? [BackupType::FILE->value, BackupType::DATABASE->value];
        $backups = [];
        $notes = [];

        if (in_array(BackupType::FILE->value, $types, true)) {
            $backups[] = $this->ensure($server, $site, $input, $actor, BackupType::FILE, ['path' => $site->path]);
        }

        if (in_array(BackupType::DATABASE->value, $types, true)) {
            // Vito does not record which database a site uses. It is named, or it carries the name of the site user.
            $name = $input['database'] ?? $site->user;
            $database = Database::query()->where('server_id', $server->id)->where('name', $name)->first();

            if ($database === null) {
                $notes[] = "No database named {$name} is known to Vito on this server, so only the files are backed up.";
            } else {
                $backups[] = $this->ensure($server, $site, $input, $actor, BackupType::DATABASE, ['database' => $database->id]);
            }
        }

        return ['backups' => $backups, 'notes' => $notes];
    }

    /**
     * Put an existing backup under a policy.
     *
     * @param  array<string, mixed>  $input
     */
    public function toBackup(Backup $backup, array $input, ?Site $site = null): BackupPolicy
    {
        $input = [...['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => null], ...Validator::make($input, self::policyRules())->validate()];

        // From here on the policy decides what goes. Vito would delete the oldest files beyond its own number.
        $backup->keep_backups = BackupPolicy::VITO_KEEPS;
        $backup->save();

        return BackupPolicy::query()->updateOrCreate(['backup_id' => $backup->id], [
            'site_id' => $site->id ?? BackupPolicy::query()->where('backup_id', $backup->id)->value('site_id'),
            'daily' => (int) $input['daily'],
            'weekly' => (int) $input['weekly'],
            'monthly' => (int) $input['monthly'],
            'yearly' => $input['yearly'] === null ? null : (int) $input['yearly'],
        ]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private static function policyRules(): array
    {
        return [
            'daily' => ['nullable', 'integer', 'min:1', 'max:366'],
            'weekly' => ['nullable', 'integer', 'min:0', 'max:520'],
            'monthly' => ['nullable', 'integer', 'min:0', 'max:1200'],
            'yearly' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{path?: string, database?: int}  $target
     * @return array<string, mixed>
     */
    private function ensure(Server $server, Site $site, array $input, User $actor, BackupType $type, array $target): array
    {
        $existing = Backup::query()->where('server_id', $server->id)->where('type', $type)
            ->when($type === BackupType::FILE, fn ($query) => $query->where('path', $target['path']), fn ($query) => $query->where('database_id', $target['database']))
            ->first();

        // Creating a backup in Vito also takes the first one right away.
        $backup = $existing ?? app(ManageBackup::class)->create($server, [
            'type' => $type->value,
            'storage' => $input['storage'],
            'interval' => 'custom',
            'custom_interval' => $this->schedule($site, $input['time'] ?? null, $type),
            'keep' => BackupPolicy::VITO_KEEPS,
            ...$target,
        ], $actor);

        $policy = $this->toBackup($backup, $input, $site);

        return [
            'id' => $backup->id,
            'type' => $type->value,
            'created' => $existing === null,
            'interval' => $backup->interval,
            'storage' => $backup->storage_id,
            'keeps' => $policy->describe(),
        ];
    }

    /**
     * Once a day. Without a wish the sites of a server are spread over the hours after one o'clock at night, so
     * they do not all compress and upload at the same minute; the files follow the database half an hour later.
     */
    private function schedule(Site $site, ?string $time, BackupType $type): string
    {
        [$hour, $minute] = $time !== null
            ? array_map('intval', explode(':', $time))
            : [1 + $site->id % 4, ($site->id * 7) % 60];

        if ($type === BackupType::FILE) {
            $minute += 30;
            $hour = ($hour + intdiv($minute, 60)) % 24;
            $minute %= 60;
        }

        return "{$minute} {$hour} * * *";
    }
}
