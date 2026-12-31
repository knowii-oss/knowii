<?php

namespace App\Console\Commands;

use App\Mail\BackupAlert;
use App\Support\BackupsCheck;
use App\Support\MailSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The morning after the night of the backups (#1182, ADR 0030): what the check `backups` of `app:health` says goes to the log and to the
 * addresses of MAIL_ALERT_TO. An instance without the backup script gets nothing.
 */
#[Signature('backups:watch')]
#[Description('Look at the last backup of the server, and tell MAIL_ALERT_TO when it failed or is too old')]
class WatchBackupsCommand extends Command
{
    public function handle(): int
    {
        $problem = BackupsCheck::applies() ? BackupsCheck::problem() : null;
        if ($problem === null) {
            $this->line(BackupsCheck::applies() ? 'The last backup is good.' : BackupsCheck::NOTHING_TO_CHECK);

            return self::SUCCESS;
        }

        Log::error('The backups need a look', ['problem' => $problem]);
        $this->error($problem);
        foreach (MailSettings::alertTo() as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                rescue(static fn () => Mail::to($address)->queue((new BackupAlert($problem))->recordDelivery()));
            }
        }

        return self::FAILURE;
    }
}
