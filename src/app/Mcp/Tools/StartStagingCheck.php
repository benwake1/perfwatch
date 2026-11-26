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

#[Name('start-staging-check')]
#[Description('Lab-test the site\'s lab pages on another base URL (a staging or preview host the site allows) and compare each with production\'s recent lab tests and the budgets. With accessibility, the same pages are also scanned on staging and production and the check fails on serious or critical accessibility issues production doesn\'t have. Takes a few minutes; poll get-task-result with the task_id.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class StartStagingCheck extends ActionTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'base_url' => $schema->string()->description('Base URL to test, e.g. https://staging.example.com. Only the site origin and its staging hosts are allowed.')->required(),
            'release' => $schema->string()->description('Optional release name to label the check.'),
            'accessibility' => $schema->boolean()->description('Also compare accessibility with production (default false).'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->runner($request);
        $site = $this->site($request);
        $task = LabTasks::startCheck($site, $request->all(['base_url', 'release']) + ['a11y' => (bool) $request->get('accessibility')], $user);

        return $this->answer("Started a staging check of {$task->expected} page tests. Call get-task-result with task_id {$task->id} in a few minutes.", [
            'site' => ['id' => $site->id, 'name' => $site->name],
            'expected_tests' => (int) $task->expected,
        ] + self::task($task));
    }
}
