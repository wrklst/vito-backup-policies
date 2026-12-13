<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies\Notifications;

use App\Notifications\AbstractNotification;
use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Models\SiteRun;
use Illuminate\Notifications\Messages\MailMessage;

class SiteBackupFailed extends AbstractNotification
{
    public function __construct(protected SiteRun $run) {}

    public function rawText(): string
    {
        return "The backup of {$this->run->domain} on server [{$this->run->server?->name}] failed.\n{$this->run->message}";
    }

    public function toEmail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject("Backup of {$this->run->domain} failed")
            ->line("The backup of {$this->run->domain} on your server [{$this->run->server?->name}] failed.")
            ->line((string) $this->run->message)
            ->line('It is tried again; the site backups page in Vito shows the log.');
    }
}
