<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\ReportController;
use Illuminate\Console\Command;

class PasswordRolloutStatus extends Command
{
    protected $signature = 'giam:password-rollout-status';

    protected $description = 'Display per-project GIAM password readiness (Set vs Pending) and allow_giam_passwords status';

    public function handle(): int
    {
        $report = ReportController::computePasswordRollout();
        $summary = $report['summary'];

        $this->info(sprintf(
            'Global Active Users: %d | Set: %d | Pending: %d',
            $summary['total_active_users'],
            $summary['password_set_count'],
            $summary['password_pending_count']
        ));

        $tableRows = array_map(fn (array $row) => [
            $row['project_code'],
            $row['project_name'],
            $row['allow_giam_passwords'] ? 'ON' : 'OFF',
            $row['total_active_users'],
            $row['password_set_count'],
            $row['password_pending_count'],
        ], $report['projects']);

        $this->table(
            ['Code', 'Project', 'Allow GIAM Passwords', 'Active Users', 'Set', 'Pending'],
            $tableRows
        );

        return self::SUCCESS;
    }
}
