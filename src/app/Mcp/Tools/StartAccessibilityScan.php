<?php

namespace App\Mcp\Tools;

use App\Support\A11y\Scans;
use App\Support\Audit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('start-accessibility-scan')]
#[Description('Start an accessibility scan of the site now, the same as "Scan now" on the Accessibility page: its lab pages, imported pages and busiest pages per page type, each at desktop and mobile. It runs after any waiting lab tests, about 5 to 15 seconds per page and viewport, with a few pages scanned at once. Poll get-task-result with the task_id, then read accessibility.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class StartAccessibilityScan extends ActionTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->authorised($request);
        $site = $this->site($request);
        $latest = Scans::latest($site);
        if ($latest && Scans::refresh($latest)->status === 'running') {
            return $this->answer("An accessibility scan of {$site->name} is already running. Poll get-task-result with its task_id.", ['site' => ['id' => $site->id, 'name' => $site->name]] + self::task($latest));
        }
        $user = $this->runner($request);
        $task = Scans::queue($site, $user, 'assistant');
        if (! $task) {
            return $this->answer("Nothing to scan: {$site->name} has no lab pages, imported pages or traffic yet.", ['site' => ['id' => $site->id, 'name' => $site->name]]);
        }
        Audit::record('a11y.scan_started', $site, ['pages' => $task->spec['pages'], 'via' => 'mcp']);

        return $this->answer("Queued an accessibility scan of {$task->spec['pages']} pages ({$task->expected} page scans) for {$site->name}. Poll get-task-result with task_id {$task->id}.",
            ['site' => ['id' => $site->id, 'name' => $site->name]] + self::task($task));
    }
}
