<?php

namespace App\Contracts\Reports;

use App\Models\Community;
use App\Models\Report;
use App\Models\User;

interface WithdrawsReports
{
    /**
     * The reporter withdraws their report while its case is open (#1394, ADR 0081). The last report of a case takes the
     * case and its copy with it. The report still counts in the daily limit of the reporter.
     */
    public function withdraw(User $user, Community $community, Report $report): void;
}
