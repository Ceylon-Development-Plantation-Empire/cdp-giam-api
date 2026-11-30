<?php

namespace App\Jobs;

use App\Models\MasterDataDistributionTarget;
use App\Services\MasterData\MasterDataDistributionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DistributeMasterDataTargetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 30;

    public function __construct(
        public int $targetId
    ) {}

    public function handle(MasterDataDistributionService $service): void
    {
        $target = MasterDataDistributionTarget::with(['distribution', 'project.integration'])
            ->find($this->targetId);

        if (! $target) {
            return;
        }

        if (in_array($target->status, ['DISTRIBUTED', 'ALREADY_SYNCHRONIZED', 'CONFLICT'], true)) {
            return;
        }

        $service->deliverTarget($target);
    }

    public function failed(\Throwable $exception): void
    {
        $target = MasterDataDistributionTarget::find($this->targetId);
        if (! $target) {
            return;
        }

        $target->update([
            'status' => 'FAILED',
            'error_message' => $exception->getMessage(),
        ]);

        app(MasterDataDistributionService::class)->refreshDistributionStatus($target->distribution);
    }
}

