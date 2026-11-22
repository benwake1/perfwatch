<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use App\Support\Backup;
use App\Support\MailSettings;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Backups and outgoing email, set up from the Settings page. */
class SettingsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/perfwatch-backups-'.uniqid();
        config(['perf.backup_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function r2(array $changes = []): array
    {
        return $changes + ['dest' => 's3', 'provider' => 'Cloudflare', 'endpoint' => 'https://abc123.r2.cloudflarestorage.com',
            'bucket' => 'perf-backups', 'path' => 'demo', 'region' => '', 'key' => 'key-id', 'secret' => 'top-secret-value', 'keep' => 7];
    }

    public function test_settings_page_shows_backups_and_email_without_secrets(): void
    {
        Process::fake();
        $this->actingAs($this->admin());
        $this->put(route('settings.backup'), $this->r2())->assertSessionHasNoErrors();

        $this->get(route('settings'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings')
                ->where('backup.bucket', 'perf-backups')->where('backup.hasSecret', true)->missing('backup.secret')->etc())
            ->assertDontSee('top-secret-value');

        $this->actingAs($this->viewer())->get(route('settings'))->assertForbidden();
    }

    public function test_saving_a_destination_checks_it_first(): void
    {
        $this->actingAs($this->admin());

        Process::fake(['*' => Process::result(errorOutput: '2026/11/19 10:00:00 ERROR : Access Denied', exitCode: 1)]);
        $this->put(route('settings.backup'), $this->r2())->assertSessionHasErrors('dest');
        $this->assertSame('', Backup::settings()['dest'], 'nothing saved when the check fails');

        Process::fake();
        $this->put(route('settings.backup'), $this->r2())->assertSessionHasNoErrors();
        $s = Backup::settings();
        $this->assertSame('s3', $s['dest']);
        $this->assertSame('top-secret-value', $s['secret']);
        Process::assertRan(fn (PendingProcess $p) => $p->command === ['rclone', 'mkdir', 'dest:perf-backups/demo']
            && $p->environment['RCLONE_CONFIG_DEST_SECRET_ACCESS_KEY'] === 'top-secret-value'
            && $p->environment['RCLONE_CONFIG_DEST_REGION'] === 'auto');

        // An empty secret keeps the saved one.
        $this->put(route('settings.backup'), $this->r2(['secret' => '', 'keep' => 14]))->assertSessionHasNoErrors();
        $this->assertSame('top-secret-value', Backup::settings()['secret']);
        $this->assertSame(14, Backup::settings()['keep']);

        // Turning it off forgets the secrets.
        $this->put(route('settings.backup'), ['dest' => '', 'keep' => 7])->assertSessionHasNoErrors();
        $this->assertSame('', Backup::settings()['secret']);
    }

    public function test_amazon_s3_needs_a_region_but_no_endpoint(): void
    {
        Process::fake();
        $this->actingAs($this->admin());
        $aws = ['dest' => 's3', 'provider' => 'AWS', 'bucket' => 'my-perf-backups', 'path' => 'prod', 'key' => 'AKIATEST', 'secret' => 'test-secret', 'keep' => 7];

        $this->put(route('settings.backup'), $aws)->assertSessionHasErrors('region');
        $this->put(route('settings.backup'), $aws + ['region' => 'eu-west-2', 'endpoint' => ''])->assertSessionHasNoErrors();

        $remote = Backup::remote();
        $this->assertSame('dest:my-perf-backups/prod', $remote['path']);
        $this->assertSame('AWS', $remote['env']['RCLONE_CONFIG_DEST_PROVIDER']);
        $this->assertSame('eu-west-2', $remote['env']['RCLONE_CONFIG_DEST_REGION']);
        $this->assertSame('true', $remote['env']['RCLONE_CONFIG_DEST_NO_CHECK_BUCKET']);
        $this->assertArrayNotHasKey('RCLONE_CONFIG_DEST_ENDPOINT', $remote['env']);
        $this->assertSame('Amazon S3: my-perf-backups/prod', Backup::describe());

        // A leftover endpoint (say from R2) is ignored for AWS.
        Backup::save(['endpoint' => 'https://abc123.r2.cloudflarestorage.com']);
        $this->assertArrayNotHasKey('RCLONE_CONFIG_DEST_ENDPOINT', Backup::remote()['env']);
    }

    public function test_google_drive_needs_a_real_token(): void
    {
        Process::fake();
        $this->actingAs($this->admin());
        $this->put(route('settings.backup'), ['dest' => 'drive', 'drive_token' => 'not json', 'keep' => 7])->assertSessionHasErrors('drive_token');
        $this->put(route('settings.backup'), ['dest' => 'drive', 'drive_token' => '{"access_token":"a","refresh_token":"b"}', 'drive_folder' => 'Backups/Perf', 'keep' => 7])
            ->assertSessionHasNoErrors();
        $remote = Backup::remote();
        $this->assertSame('dest:Backups/Perf', $remote['path']);
        $this->assertSame('drive', $remote['env']['RCLONE_CONFIG_DEST_TYPE']);
    }

    public function test_a_backup_dumps_both_databases_prunes_and_uploads(): void
    {
        Process::fake();
        Backup::save($this->r2(['keep' => 2]));
        foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $old) {
            mkdir("$this->dir/$old", 0777, true);
        }

        $this->artisan('perf:backup')->assertSuccessful();

        $last = Backup::last();
        $this->assertTrue($last['ok'], (string) $last['error']);
        $this->assertSame('Cloudflare R2: perf-backups/demo', $last['uploaded']);
        Process::assertRan(fn (PendingProcess $p) => str_starts_with($p->command[4] ?? '', 'pg_dump') && isset($p->environment['PGPASSWORD']));
        foreach (Backup::TABLES as $t) {
            Process::assertRan(fn (PendingProcess $p) => ($p->environment['CH_TABLE'] ?? null) === $t);
        }
        Process::assertRan(fn (PendingProcess $p) => array_slice($p->command, 0, 2) === ['rclone', 'sync']);
        Process::assertRan(fn (PendingProcess $p) => $p->command === ['rm', '-rf', "$this->dir/20260101-000000"]);
        Process::assertRan(fn (PendingProcess $p) => $p->command === ['rm', '-rf', "$this->dir/20260102-000000"]);

        // The nightly run skips when there's a fresh backup.
        $this->artisan('perf:backup --if-stale')->expectsOutputToContain('skipping')->assertSuccessful();
    }

    public function test_a_failed_backup_is_recorded_and_shown(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'pg_dump: error: connection refused', exitCode: 1)]);
        $this->artisan('perf:backup')->assertFailed();
        $this->assertFalse(Backup::last()['ok']);

        $this->actingAs($this->admin())->get(route('settings'))->assertInertia(fn (Assert $page) => $page
            ->where('backupLast.ok', false)->where('backupLast.error', fn ($e) => str_contains($e, 'connection refused'))->etc());
    }

    public function test_back_up_now_is_picked_up_by_the_scheduler(): void
    {
        Process::fake();
        $this->actingAs($this->admin())->post(route('settings.backup.run'))->assertRedirect();
        $this->assertTrue(Backup::isRequested());
        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page->where('backupRequested', true)->etc());

        $this->artisan('perf:backup --if-requested')->assertSuccessful();
        $this->assertFalse(Backup::isRequested());
        $this->assertTrue(Backup::last()['ok']);
    }

    public function test_email_settings_replace_the_env_mailer(): void
    {
        $this->actingAs($this->admin());
        $this->put(route('settings.mail'), ['host' => 'smtp.example.test', 'port' => 465, 'encryption' => 'ssl',
            'username' => 'apikey', 'password' => 'smtp-secret', 'from_address' => 'perf@example.test', 'from_name' => 'Perf'])
            ->assertSessionHasNoErrors();

        MailSettings::apply();
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('smtp-secret', config('mail.mailers.smtp.password'));
        $this->assertSame('perf@example.test', config('mail.from.address'));
        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page
            ->where('mail.host', 'smtp.example.test')->where('mail.hasPassword', true)->missing('mail.password')->etc())
            ->assertDontSee('smtp-secret');

        // Saving again without a password keeps it.
        $this->put(route('settings.mail'), ['host' => 'smtp.example.test', 'encryption' => 'tls', 'from_address' => 'perf@example.test'])->assertSessionHasNoErrors();
        $this->assertSame('smtp-secret', MailSettings::all()['password']);

        Mail::fake();
        $this->post(route('settings.mail.test'))->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->put(route('settings.mail'), ['remove' => 1])->assertRedirect();
        $this->assertSame('', MailSettings::all()['host']);
    }
}
