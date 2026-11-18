<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;

class CreateSite extends Command
{
    protected $signature = 'perf:site
        {name : Display name, e.g. "Main store"}
        {origin : e.g. https://www.example.com}
        {--lab=* : URL to lab-test (repeat for more)}
        {--competitor=* : Competitor origin for CrUX benchmarking (repeat for more)}
        {--sample=1 : Share of page views to collect, 0-1}
        {--every=360 : Minutes between lab test rounds}';

    protected $description = 'Add a site and print its script tag and deploy token';

    public function handle(): int
    {
        $origin = rtrim($this->argument('origin'), '/');
        if (! filter_var($origin, FILTER_VALIDATE_URL)) {
            $this->error('Origin must be a full URL, e.g. https://www.example.com');

            return self::FAILURE;
        }

        $site = Site::create([
            'name' => $this->argument('name'),
            'origin' => $origin,
            'lab_urls' => $this->option('lab') ?: [$origin.'/'],
            'competitors' => $this->option('competitor'),
            'sample_rate' => max(0.001, min(1, (float) $this->option('sample'))),
            'lab_interval_minutes' => max(15, (int) $this->option('every')),
        ]);

        $this->info("Created site #{$site->id}: {$site->name}");
        $this->newLine();
        $this->line('Add this to every page, just before </head>:');
        $this->line('  '.$site->snippet(config('app.url')));
        $this->newLine();
        $this->line('Deploy markers from CI:');
        $this->line(sprintf(
            '  curl -X POST %s/api/deploys -H "Authorization: Bearer %s" -d release=$GIT_SHA',
            rtrim(config('app.url'), '/'),
            $site->deploy_token,
        ));
        $this->newLine();
        $this->line('Add page templates with: php artisan perf:template '.$site->id.' "Product page" "/products/*"');

        return self::SUCCESS;
    }
}
