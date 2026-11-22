<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\LabCompetitors;
use Illuminate\Console\Command;

class QueueCompetitorLab extends Command
{
    protected $signature = 'perf:lab-competitors {site? : Site id}';

    protected $description = 'Queue lab tests of competitor homepages for sites that turned them on (once a day)';

    public function handle(): int
    {
        $sites = $this->argument('site') ? Site::whereKey($this->argument('site'))->get() : Site::where('lab_competitors', true)->get();

        foreach ($sites as $site) {
            $count = LabCompetitors::queue($site);
            if ($count) {
                $this->info("{$site->name}: queued $count competitor lab tests");
            }
        }

        return self::SUCCESS;
    }
}
