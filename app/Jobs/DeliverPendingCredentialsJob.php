<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\User\UserCreationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends first credentials to a small batch of bulk-imported accounts that an admin
 * explicitly selected. Runs on the same worker as bulk imports.
 */
class DeliverPendingCredentialsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    // Never retried: a retry after a partial run could send a second password to the same person.
    public int $tries = 1;

    /** @param list<int> $userIds */
    public function __construct(
        public array $userIds,
        public int $actorId
    ) {
        $this->onQueue('imports');
        if (config('queue.default') === 'database') {
            $this->onConnection('database_imports');
        }
    }

    public function handle(UserCreationService $userCreationService): void
    {
        $actor = User::find($this->actorId);

        foreach ($this->userIds as $userId) {
            $user = User::find($userId);
            if (! $user || $user->credentials_status !== 'QUEUED') {
                continue;
            }

            // The admin who sent it is gone or was deactivated: put the account back, send nothing
            if (! $actor || ! $actor->is_active) {
                User::whereKey($user->id)->update(['credentials_status' => 'PENDING']);
                continue;
            }

            // Checked again here: an account deactivated after the request never receives credentials
            if (! $user->is_active || ! $user->can_login) {
                User::whereKey($user->id)->update(['credentials_status' => 'PENDING']);
                continue;
            }

            try {
                // Marks the account SENT or FAILED from the delivery result
                $userCreationService->resendCredentials($user, $actor, false);
            } catch (\Throwable $e) {
                User::whereKey($user->id)->update(['credentials_status' => 'FAILED']);
                Log::warning('First-credential delivery failed.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        // Anything still QUEUED from this batch can be sent again from the screen
        User::whereIn('id', $this->userIds)->where('credentials_status', 'QUEUED')->update(['credentials_status' => 'FAILED']);
        Log::error('DeliverPendingCredentialsJob failed.', ['error' => $e->getMessage()]);
    }
}
