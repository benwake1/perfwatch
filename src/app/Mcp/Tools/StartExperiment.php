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

#[Name('start-experiment')]
#[Description('Lab-test one page as it is and with a change, three runs each, to see what the change would save: block some URLs (e.g. a third-party script), add HTML to <head> (e.g. a preload), or replace text in the HTML. Nothing changes on the real site. Poll get-task-result with the task_id.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class StartExperiment extends ActionTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'name' => $schema->string()->description('A short name, e.g. "Without the chat widget".')->required(),
            'url' => $schema->string()->description('Full URL of the page, on the site origin or a staging host.')->required(),
            'device' => $schema->string()->enum(['mobile', 'desktop'])->description('Device to test as.')->required(),
            'block' => $schema->array()->items($schema->string())->description('URL patterns to block, e.g. *widget.example.com*. Up to 30.'),
            'head' => $schema->string()->description('HTML to add to <head>, e.g. <link rel="preload" ...>.'),
            'replace' => $schema->array()->items($schema->object([
                'find' => $schema->string()->required(),
                'replace' => $schema->string(),
            ]))->description('Up to 5 find-and-replace edits to the page HTML.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->runner($request);
        $site = $this->site($request);
        $input = $request->all(['name', 'url', 'device', 'head', 'replace']);
        $block = $request->get('block');
        $input['block'] = is_array($block) ? implode("\n", array_filter($block, 'is_string')) : $block;
        $task = LabTasks::startExperiment($site, $input, $user);

        return $this->answer("Started the experiment \"".self::clip($task->name)."\". Call get-task-result with task_id {$task->id} in a few minutes.", [
            'site' => ['id' => $site->id, 'name' => $site->name],
        ] + self::task($task));
    }
}
