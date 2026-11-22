<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\LabPages;
use Illuminate\Console\Command;

class PickLabPages extends Command
{
    protected $signature = 'perf:lab-pages {site? : Site id}';

    protected $description = 'Pick lab pages from real traffic for sites that turned it on';

    public function handle(): int
    {
        $sites = Site::where('lab_auto', '>', 0)->when($this->argument('site'), fn ($q, $id) => $q->whereKey($id))->get();
        $ch = ClickHouse::make();
        foreach ($sites as $site) {
            $picks = LabPages::refresh($site, $ch) ?? [];
            $this->info("{$site->name}: ".(count($picks) ? implode(', ', array_column($picks, 'url')) : 'nothing to pick yet'));
        }

        return self::SUCCESS;
    }
}
