<?php

namespace App\Mcp\Tools;

use App\Support\LabTasks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('run-lab-test')]
#[Description('Queue the site\'s scheduled lab tests now (every lab page on every device, the user flows, and Google PageSpeed Insights when it is on), the same as "Run lab tests now" on the Lab page. Results appear in lab-results after a few minutes.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class RunLabTest extends ActionTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->authorised($request);
        $site = $this->site($request);
        // Lab tests already queued recently are still running: another run would only repeat them.
        if ($site->lab_last_queued_at && $site->lab_last_queued_at->gt(now()->subMinutes(10))) {
            return $this->answer("Lab tests for {$site->name} were queued {$site->lab_last_queued_at->diffForHumans()} and are probably still running. Check lab-results in a few minutes instead of queuing them again.", [
                'site' => ['id' => $site->id, 'name' => $site->name], 'jobs_queued' => 0,
                'last_queued_at' => $site->lab_last_queued_at->toIso8601ZuluString(), 'dashboard_url' => route('site.lab', $site),
            ]);
        }
        $this->runner($request);
        $jobs = LabTasks::runNow($site);

        return $this->answer($jobs ? "Queued $jobs lab tests for {$site->name}. Check lab-results in a few minutes." : "Nothing to test: {$site->name} has no lab pages set up.", [
            'site' => ['id' => $site->id, 'name' => $site->name],
            'jobs_queued' => $jobs,
            'psi_requested' => (bool) $site->psi_enabled,
            'dashboard_url' => route('site.lab', $site),
        ]);
    }
}
