<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class AddTemplate extends Command
{
    protected $signature = 'perf:template
        {site : Site id}
        {name : Template name, e.g. "Product page"}
        {pattern : Path glob like /products/* (** spans segments) or a regex starting with ~}
        {--owner= : Owning team}';

    protected $description = 'Map URL paths to a named page template (first match wins, in creation order)';

    public function handle(): int
    {
        $site = Site::findOrFail($this->argument('site'));

        $template = $site->templates()->create([
            'name' => $this->argument('name'),
            'pattern' => $this->argument('pattern'),
            'owner' => $this->option('owner'),
            'position' => (int) $site->templates()->max('position') + 1,
        ]);

        Cache::forget("perf:site:{$site->public_key}");

        $this->info("Template \"{$template->name}\" ({$template->pattern}) added to {$site->name}. New page views use it from now on.");

        return self::SUCCESS;
    }
}
