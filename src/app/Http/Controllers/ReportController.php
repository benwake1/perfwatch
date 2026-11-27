<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SiteShell;
use App\Support\Audit;
use App\Models\Site;
use App\Support\Report;
use App\Support\ReportMail;
use App\Support\SystemStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;

/**
 * The monthly client report: a preview in the dashboard, agency branding, and
 * a PDF printed by the lab worker's Chrome from the same HTML.
 */
class ReportController extends Controller
{
    use SiteShell;

    public const PDF_QUEUE = ReportMail::PDF_QUEUE;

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
        return ReportMail::filename($site, $month);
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
                'logo' => $b['logo'], 'icon' => $b['icon'], 'dashboard' => (bool) $b['dashboard'], 'url' => route('settings.report', [], false),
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
            'icon' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:100'],
            'remove_icon' => ['boolean'],
            'dashboard' => ['boolean'],
        ]);
        $old = Report::brand();
        $logo = $old['logo'];
        if ($request->boolean('remove_logo')) {
            $logo = null;
        }
        if ($file = $request->file('logo')) {
            $logo = $this->dataUri($file);
        }
        $icon = $request->boolean('remove_icon') ? null : ($old['icon'] ?? null);
        if ($file = $request->file('icon')) {
            $icon = $this->dataUri($file);
        }
        $new = [
            'agency' => trim($data['agency'] ?? ''),
            'accent' => strtolower($data['accent']),
            'contact' => trim($data['contact'] ?? ''),
            'intro' => trim($data['intro'] ?? ''),
            'logo' => $logo,
            'icon' => $icon,
            'dashboard' => $request->boolean('dashboard'),
        ];
        Report::saveBrand($new);
        Audit::record('report.brand_updated', null, Audit::diff($old, $new));

        return back()->with('status', 'Report branding saved.');
    }

    /** An uploaded image as a data: URI. Shown only through <img> (and as the tab icon), where an SVG's scripts never run. */
    private function dataUri(\Illuminate\Http\UploadedFile $file): string
    {
        $mime = $file->getMimeType() === 'image/svg' ? 'image/svg+xml' : $file->getMimeType();
        abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'], true), 422);

        return 'data:'.$mime.';base64,'.base64_encode($file->get());
    }

    /** Who gets the monthly report by email: one address per line (or comma separated), up to 10. Empty turns it off. */
    public function updateSchedule(Request $request, Site $site)
    {
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $request->input('recipients', '')) ?: []))));
        $request->merge(['list' => $list]);
        $request->validate(['list' => ['array', 'max:'.ReportMail::MAX_RECIPIENTS], 'list.*' => ['email:filter', 'max:200']], [
            'list.max' => 'Up to '.ReportMail::MAX_RECIPIENTS.' addresses.',
            'list.*.email' => '“:input” isn’t an email address.',
        ]);
        $first = ! $site->report_recipients && $list;
        $was = $site->report_recipients ?? [];
        $site->forceFill([
            'report_recipients' => $list ?: null,
            // Starting now: the first email is next month's, for this month, not a report from before it was set up.
            'report_sent_month' => $first ? ReportMail::lastMonth(now()) : $site->report_sent_month,
        ])->save();
        Audit::record('report.schedule_updated', $site, Audit::diff(['recipients' => $was], ['recipients' => $list]));

        return back()->with('status', $list
            ? 'The monthly report will be emailed to '.count($list).' '.(count($list) === 1 ? 'address' : 'addresses').' on the 1st of each month.'
            : 'Monthly report emails turned off.');
    }

    /** Email last month's report to the list now, to check it arrives. */
    public function sendNow(Site $site)
    {
        if (! $site->report_recipients) {
            return back()->withErrors(['recipients' => 'Add at least one address first.']);
        }
        if (! SystemStatus::mailReady()) {
            return back()->withErrors(['recipients' => 'Email isn’t set up yet (Settings → Email).']);
        }
        if (ReportMail::pending($site)) {
            return back()->with('status', 'A report is already being prepared. It’ll arrive in a few minutes.');
        }
        ReportMail::start($site, ReportMail::lastMonth(now()));

        return back()->with('status', 'Preparing last month’s report. It’ll be emailed within about 5 minutes.');
    }

    /** Queue a PDF; the page polls pdf() until the worker has printed it. */
    public function requestPdf(Request $request, Site $site)
    {
        $month = $this->month($request, $site);
        $id = ReportMail::queuePdf($site, $month);
        Redis::setex("perf:pdf:$id:meta", self::PDF_TTL, json_encode([
            'site' => $site->id, 'user' => $request->user()->id, 'filename' => $this->filename($site, $month),
        ]));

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
