<?php

namespace Tests\Feature\Jobs;

use App\Models\JobPosting;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithBrowserRequests;
use Tests\Concerns\UsesInMemorySqlite;
use Tests\TestCase;

class GuestDatabaseSessionJobRoutesTest extends TestCase
{
    use InteractsWithBrowserRequests;
    use UsesInMemorySqlite;

    public function test_guest_can_browse_listing_and_detail_with_a_persisted_database_session(): void
    {
        $this->useInMemorySqlite();
        $this->createUsersTable();
        $this->createSettingsTable();
        $this->createJobPostingsTable();
        (require database_path('migrations/0001_01_01_000003_create_sessions_table.php'))->up();

        config([
            'session.driver' => 'database',
            'session.connection' => 'sqlite',
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.lottery' => [0, 100],
        ]);

        Setting::setBool('setup_completed', true);
        $company = User::create([
            'id' => (string) Str::uuid(),
            'idcode' => 'company_session_fixture',
            'login_id' => 'session_fixture',
            'email' => 'session-fixture@example.test',
            'nickname' => 'Sample Company',
            'password' => Hash::make('SyntheticFixturePassword!'),
            'user_type' => 'company',
        ]);
        $job = JobPosting::create([
            'id' => (string) Str::uuid(),
            'idcode' => 'job_session_fixture',
            'company_user_id' => $company->id,
            'title' => 'Sample Platform Specialist',
            'requirement' => 'Sample requirements',
            'duty' => 'Sample duties',
        ]);

        $cookieName = config('session.cookie');
        $listing = $this->withBrowser()->get('https://localhost/jobs');
        $listing->assertOk()
            ->assertSee($job->title)
            ->assertSee('/jobs/'.$job->idcode);

        $cookie = $listing->getCookie($cookieName, false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());

        $sessionId = $listing->getCookie($cookieName)->getValue();
        $this->assertNotSame($sessionId, $cookie->getValue());
        $this->assertTrue(DB::table('sessions')->where('id', $sessionId)->exists());
        $token = session()->token();

        // Force the next request to read the session from the database.
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');

        $detail = $this->withUnencryptedCookie($cookieName, $cookie->getValue())
            ->get('https://localhost/jobs/'.$job->idcode);
        $detail->assertOk()
            ->assertSee($job->title)
            ->assertSee('Sample requirements')
            ->assertSee('Sample duties');
        $this->assertSame($sessionId, $detail->getCookie($cookieName)->getValue());
        $this->assertSame($token, session()->token());
        $this->assertSame(1, DB::table('sessions')->count());
    }
}
