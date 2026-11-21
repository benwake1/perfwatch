<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Models\Site;
use App\Support\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * The monthly client report: a preview in the dashboard, agency branding, and
 * a PDF printed by the lab worker's Chrome from the same HTML.
 */
class ReportController extends Controller
{
    use SiteShell;

    public const PDF_QUEUE = 'perf:pdf_jobs';

    public const PDF_TTL = 600;

    private function month(Request $request, Site $site): string
    {
        $months = Report::months($site, 24);
        $m = (string) $request->query('month', $request->input('month', ''));

        return isset($months[$m]) ? $m : array_key_first($months);
    }

    /** A short-lived signed path to the print view. Relative, so the worker can use the internal address. */
    private function renderPath(Site $site, string $month, int $minutes = 30): string
    {
        return URL::temporarySignedRoute('report.render', now()->addMinutes($minutes), ['site' => $site, 'month' => $month], absolute: false);
    }

    private function filename(Site $site, string $month): string
    {
        return Str::slug($site->name).'-performance-'.$month.'.pdf';
    }

    public function show(Request $request, Site $site)
    {
        [$f, , $common] = $this->setup($request, $site, 'report', options: false);
        $month = $this->month($request, $site);
        $b = Report::brand();
        $admin = (bool) $request->user()?->isAdmin();

        return Inertia::render('Report', $this->shell($f, $common) + [
            'months' => collect(Report::months($site, 24))->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'month' => $month,
            'previewUrl' => $this->renderPath($site, $month),
            'pdfUrl' => route('report.pdf', $site, false),
            'filename' => $this->filename($site, $month),
            'brand' => $admin ? [
                'agency' => $b['agency'], 'accent' => $b['accent'], 'contact' => $b['contact'], 'intro' => $b['intro'],
                'logo' => $b['logo'], 'url' => route('settings.report', [], false),
            ] : null,
        ]);
    }

    public function updateBrand(Request $request)
    {
        $data = $request->validate([
            'agency' => ['nullable', 'string', 'max:80'],
            'accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'contact' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:800'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:200'],
            'remove_logo' => ['boolean'],
        ]);
        $old = Report::brand();
        $logo = $old['logo'];
        if ($request->boolean('remove_logo')) {
            $logo = null;
        }
        if ($file = $request->file('logo')) {
            $mime = $file->getMimeType() === 'image/svg' ? 'image/svg+xml' : $file->getMimeType();
            abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'], true), 422);
            // Shown only through <img>, where an SVG's scripts never run.
            $logo = 'data:'.$mime.';base64,'.base64_encode($file->get());
        }
        Report::saveBrand([
            'agency' => trim($data['agency'] ?? ''),
            'accent' => strtolower($data['accent']),
            'contact' => trim($data['contact'] ?? ''),
            'intro' => trim($data['intro'] ?? ''),
            'logo' => $logo,
        ]);

        return back()->with('status', 'Report branding saved.');
    }

    /** Queue a PDF; the page polls pdf() until the worker has printed it. */
    public function requestPdf(Request $request, Site $site)
    {
        $month = $this->month($request, $site);
        $id = (string) Str::uuid();
        $key = "perf:pdf:$id";
        Redis::setex("$key:meta", self::PDF_TTL, json_encode([
            'site' => $site->id, 'user' => $request->user()->id, 'filename' => $this->filename($site, $month),
        ]));
        Redis::rpush(self::PDF_QUEUE, json_encode(['id' => $id, 'path' => $this->renderPath($site, $month, 10)], JSON_UNESCAPED_SLASHES));

        return response()->json(['id' => $id, 'url' => route('report.pdf.get', [$site, $id], false)], 202);
    }

    public function pdf(Request $request, Site $site, string $id)
    {
        $key = "perf:pdf:$id";
        $meta = json_decode((string) Redis::get("$key:meta"), true);
        abort_unless(is_array($meta) && $meta['site'] === $site->id && $meta['user'] === $request->user()->id, 404);
        if ($error = Redis::get("$key:error")) {
            return response()->json(['status' => 'failed', 'error' => $error], 500);
        }
        $data = Redis::get("$key:data");
        if (! $data) {
            return response()->json(['status' => 'pending'], 202);
        }

        return response(base64_decode($data), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$meta['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The print view. Reached by a signed link only: the dashboard preview and the worker. */
    public function render(Request $request, Site $site)
    {
        $r = Report::build($site, $this->month($request, $site));

        return response()->view('perf.report', ['r' => $r])
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }
}
