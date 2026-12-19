<?php

namespace App\Contracts\InvitationImports;

use App\Models\Community;
use App\Models\User;
use App\Support\AudienceImports\AudienceFile;
use App\Support\AudienceImports\AudienceImportReport;
use App\Support\AudienceImports\AudienceMapping;

interface ImportsAudiences
{
    /**
     * Invite the selected people of an audience file through the bulk invitations, in the name of the account, until
     * the file is done or a cap stops the run (#1396, ADR 0079). A dry run changes nothing.
     */
    public function import(User $user, Community $community, AudienceFile $file, AudienceMapping $mapping, bool $dryRun): AudienceImportReport;
}
