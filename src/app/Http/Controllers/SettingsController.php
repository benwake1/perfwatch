<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Site;
use App\Support\Crux;
use App\Support\Psi;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** App-wide settings (admins only): the default CrUX API key. */
class SettingsController extends Controller
{
    public function show()
    {
        $key = Crux::globalKey();

        return view('perf.settings', [
            'cruxSource' => Crux::globalSource(),
            'cruxMasked' => Crux::mask($key),
            'sites' => Site::orderBy('name')->get(),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'crux_key' => ['nullable', 'string', 'max:200'],
            'crux_remove' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('crux_remove')) {
            Setting::put(Crux::SETTING, null);

            return back()->with('status', config('perf.crux_key')
                ? 'Removed the saved key. Sites without their own key now use CRUX_API_KEY from .env.'
                : 'Removed the saved key. Sites without their own key won\'t get CrUX data.');
        }

        $key = trim((string) ($data['crux_key'] ?? ''));
        if ($key === '') {
            return back()->with('status', 'Nothing changed.');
        }

        if ($error = Crux::check($key)) {
            throw ValidationException::withMessages(['crux_key' => "Google rejected that key: $error"]);
        }

        Setting::put(Crux::SETTING, $key);
        Crux::requestPull();

        $status = 'Key saved and checked. CrUX data for every site using it is being pulled now; it shows within a few minutes.';

        // Sites running PageSpeed Insights on this key need it to allow PSI too. Warn rather than refuse: CrUX still works.
        $psiSites = Site::where('psi_enabled', true)->get()->filter(fn ($s) => ! $s->crux_key);
        if ($psiSites->isNotEmpty() && ($psiError = Psi::check($key))) {
            return back()->with('status', $status)->withErrors(['crux_key' => 'This key can\'t run PageSpeed Insights for '
                .$psiSites->pluck('name')->join(', ', ' and ').": $psiError"]);
        }

        return back()->with('status', $status);
    }

    public function pullCrux(Request $request)
    {
        $siteId = $request->integer('site') ?: null;
        Crux::requestPull($siteId);

        return back()->with('status', 'CrUX pull queued. Results show on the Google CrUX page within a few minutes.');
    }
}
