<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Models\Template;
use App\Support\Crux;
use App\Support\Psi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Add, edit and remove sites and their page templates from the dashboard. */
class SiteController extends Controller
{
    public function create()
    {
        return view('perf.site-form', ['site' => new Site(['sample_rate' => 1, 'lab_interval_minutes' => 360])]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $site = Site::create($data);
        $this->pullIfNewKey($site, $data);

        return redirect()->route('site.install', $site)
            ->with('status', "Added {$site->name}. Add the snippet below to the site; this page shows when data starts arriving.");
    }

    public function edit(Site $site)
    {
        return view('perf.site-form', ['site' => $site]);
    }

    public function update(Request $request, Site $site)
    {
        $data = $this->validated($request, $site);
        $site->update($data);
        $this->forgetCache($site);
        $this->pullIfNewKey($site, $data);

        return redirect()->route('site.settings', $site)->with('status', 'Settings saved.');
    }

    public function destroy(Site $site)
    {
        $this->forgetCache($site);
        $name = $site->name;
        $site->delete();

        return redirect()->route('sites')->with('status', "Removed $name. Its collected data stays in ClickHouse until it ages out.");
    }

    public function storeTemplate(Request $request, Site $site)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'pattern' => ['required', 'string', 'max:255'],
            'owner' => ['nullable', 'string', 'max:100'],
        ]);

        if (str_starts_with($data['pattern'], '~') && @preg_match('~'.substr($data['pattern'], 1).'~', '') === false) {
            throw ValidationException::withMessages(['pattern' => 'That regular expression is not valid.']);
        }

        $site->templates()->create($data + ['position' => (int) $site->templates()->max('position') + 1]);
        $this->forgetCache($site);

        return redirect()->route('site.settings', $site)->with('status', "Template \"{$data['name']}\" added. New page views use it from now on.");
    }

    public function destroyTemplate(Site $site, Template $template)
    {
        abort_unless($template->site_id === $site->id, 404);
        $template->delete();
        $this->forgetCache($site);

        return redirect()->route('site.settings', $site)->with('status', 'Template removed.');
    }

    private function validated(Request $request, ?Site $site = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'origin' => ['required', 'url:http,https', 'max:255'],
            'sample_rate' => ['required', 'numeric', 'min:1', 'max:100'],
            'lab_urls' => ['nullable', 'string', 'max:5000'],
            'competitors' => ['nullable', 'string', 'max:2000'],
            'lab_interval_minutes' => ['required', 'integer', 'min:15', 'max:10080'],
            'crux_key' => ['nullable', 'string', 'max:200'],
            'crux_remove' => ['nullable', 'boolean'],
            'psi_enabled' => ['nullable', 'boolean'],
        ]);

        $lines = fn ($text) => array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $text))));

        $labUrls = $lines($data['lab_urls'] ?? '');
        $competitors = array_map(fn ($o) => rtrim($o, '/'), $lines($data['competitors'] ?? ''));
        foreach (array_merge($labUrls, $competitors) as $url) {
            if (! filter_var($url, FILTER_VALIDATE_URL)) {
                throw ValidationException::withMessages(['lab_urls' => "\"$url\" is not a full URL (it should start with https://)."]);
            }
        }

        $out = [
            'name' => $data['name'],
            'origin' => rtrim($data['origin'], '/'),
            'sample_rate' => $data['sample_rate'] / 100, // form uses percent
            'lab_urls' => $labUrls ?: [rtrim($data['origin'], '/').'/'],
            'competitors' => $competitors,
            'lab_interval_minutes' => (int) $data['lab_interval_minutes'],
            'psi_enabled' => $request->boolean('psi_enabled'),
        ];

        // CrUX key: an empty field keeps the current one; only a new key is checked and saved.
        $cruxKey = trim((string) ($data['crux_key'] ?? ''));
        if ($request->boolean('crux_remove')) {
            $out['crux_key'] = null;
        } elseif ($cruxKey !== '') {
            if ($error = Crux::check($cruxKey)) {
                throw ValidationException::withMessages(['crux_key' => "Google rejected that CrUX key: $error"]);
            }
            $out['crux_key'] = $cruxKey;
        }

        // PSI uses the same key, so check that key can call PSI too when it's being turned on or the key changes.
        if ($out['psi_enabled'] && (! $site?->psi_enabled || $cruxKey !== '' || $request->boolean('crux_remove'))) {
            $key = $cruxKey !== '' ? $cruxKey : ($request->boolean('crux_remove') || ! $site ? Crux::globalKey() : Crux::keyFor($site));
            if (! $key) {
                throw ValidationException::withMessages(['psi_enabled' => 'PageSpeed Insights needs a Google API key. Add one above or in Settings.']);
            }
            if ($error = Psi::check($key)) {
                throw ValidationException::withMessages(['psi_enabled' => "That key can't run PageSpeed Insights: $error"]);
            }
        }

        return $out;
    }

    /** After a new key is saved, pull CrUX for the site straight away rather than at the next daily run. */
    private function pullIfNewKey(Site $site, array $data): void
    {
        if (! empty($data['crux_key'])) {
            Crux::requestPull($site->id);
        }
    }

    private function forgetCache(Site $site): void
    {
        Cache::forget("perf:site:{$site->public_key}");
    }
}
