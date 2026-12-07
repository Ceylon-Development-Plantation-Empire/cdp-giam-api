<?php

namespace Database\Seeders;

use App\Services\Integration\ProjectOnboardingService;
use Illuminate\Database\Seeder;

class ProjectRegistrySeeder extends Seeder
{
    public function __construct(
        protected ?ProjectOnboardingService $onboardingService = null
    ) {
        $this->onboardingService = $onboardingService ?? app(ProjectOnboardingService::class);
    }

    /**
     * Run the database seeds.
     *
     * Used exclusively for fresh environment provisioning, CI testing, and controlled
     * initial bootstrap of all approved downstream project definitions.
     *
     * Normal operational onboarding of individual downstream projects must use:
     *   php artisan giam:onboard-project {code}
     */
    public function run(?ProjectOnboardingService $onboardingService = null): void
    {
        $service = $onboardingService ?? $this->onboardingService;

        $projectCodes = array_keys(config('projects.definitions', []));

        foreach ($projectCodes as $code) {
            $definition = config("projects.definitions.{$code}", []);
            $integ = $definition['integration'] ?? [];

            // No credentials in .env = project not set up yet: register it offline, never crash.
            // Any credential set (even only one) = operator is setting it up: enforce strict checks,
            // so a half-filled .env fails fast with the missing key name (credential or URL).
            $configKeys = array_filter([
                $integ['client_id_config_key'] ?? null,
                $integ['client_secret_config_key'] ?? null,
            ]);
            $strict = false;
            foreach ($configKeys as $configKey) {
                if (trim((string) config($configKey)) !== '') {
                    $strict = true;
                    break;
                }
            }

            $service->onboard($code, strict: $strict);
        }
    }
}
