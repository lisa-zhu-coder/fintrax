<?php

namespace Tests\Feature\Portal;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Portal\PortalDeviceSession;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class PortalDeviceSessionTest extends TestCase
{
    private Company $company;

    private Role $portalRole;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->schema();

        $this->company = Company::create(['name' => 'Empresa']);
        $this->portalRole = Role::create([
            'key' => 'portal_employee',
            'name' => 'Portal',
            'level' => 5,
            'permissions' => [],
        ]);
        $this->adminRole = Role::create([
            'key' => 'admin',
            'name' => 'Admin',
            'level' => 1,
            'permissions' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_portal_login_keeps_the_device_without_remember_token_or_the_password(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-01 09:00:00'));
        $user = $this->portalUser('elena.portal');
        $user->setRememberToken('recuerdo-fijo');
        $user->save();

        $response = $this->post(route('portal.login.store'), [
            'username' => 'elena.portal',
            'password' => 'clave-segura-1',
        ]);

        $response->assertRedirect(route('portal.home'));
        $cookie = $this->portalCookie($response);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertSame('/mi', $cookie->getPath());
        $this->assertTrue($cookie->isSecure());
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 5);
        $this->assertSame('recuerdo-fijo', $user->fresh()->remember_token);
        $plain = app('encrypter')->decrypt($cookie->getValue(), false);
        $this->assertMatchesRegularExpression('/\|'.$user->id.'\|\d+\|[a-f0-9]{64}$/', $plain);
        $this->assertStringNotContainsString('clave-segura-1', $plain);
        $this->assertContains(
            \App\Http\Middleware\VerifyCsrfToken::class,
            app(\App\Http\Kernel::class)->getMiddlewareGroups()['web']
        );
        $this->assertSame(120, (int) config('session.lifetime'));
    }

    public function test_device_cookie_restores_the_session_after_the_short_session_is_gone(): void
    {
        $user = $this->portalUser('nuria.portal');
        $cookie = $this->loginCookie($user);

        $this->dropSession();
        $this->assertGuest();

        $this->call('GET', route('portal.login'), [], $this->jar($cookie))
            ->assertRedirect(route('portal.home'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_device_cookie_expires_after_thirty_idle_days_and_renews_when_used(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00'));
        $user = $this->portalUser('irene.portal');
        $original = $this->loginCookie($user);

        Carbon::setTestNow(Carbon::parse('2026-01-30 09:00:00'));
        $this->dropSession();
        $renewedResponse = $this->call('GET', route('portal.login'), [], $this->jar($original));
        $renewedResponse->assertRedirect(route('portal.home'));
        $renewed = $this->portalCookie($renewedResponse);
        $this->assertNotNull($renewed);

        Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00'));
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($original))
            ->assertOk();
        $this->assertGuest();

        Carbon::setTestNow(Carbon::parse('2026-02-28 09:00:00'));
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($renewed))
            ->assertRedirect(route('portal.home'));
        $this->assertAuthenticatedAs($user);

        Carbon::setTestNow(Carbon::parse('2026-03-02 10:00:00'));
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($renewed))
            ->assertOk();
        $this->assertGuest();
    }

    public function test_logout_and_password_change_invalidate_the_saved_device(): void
    {
        Mail::fake();
        $user = $this->portalUser('lucia.portal');
        $cookie = $this->loginCookie($user);
        $previousRemember = $user->fresh()->remember_token;

        $logout = $this->post(route('portal.logout'));
        $logout->assertRedirect(route('portal.login'));
        $cleared = $this->portalCookie($logout);
        $this->assertNotNull($cleared);
        $this->assertLessThan(now()->getTimestamp(), $cleared->getExpiresTime());

        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($cookie))->assertOk();
        $this->assertGuest();

        $again = $this->loginCookie($user);
        $this->post(route('portal.password.update'), [
            'current_password' => 'clave-segura-1',
            'password' => 'clave-nueva-8',
            'password_confirmation' => 'clave-nueva-8',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($previousRemember, $user->fresh()->remember_token);

        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($again))->assertOk();
        $this->assertGuest();

        $web = $this->portalUser('nora.portal');
        $webCookie = $this->loginCookie($web);
        $this->post(route('logout'))->assertRedirect(route('portal.login'));
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($webCookie))->assertOk();
        $this->assertGuest();
    }

    public function test_disabled_or_closed_portal_access_cannot_be_restored(): void
    {
        $user = $this->portalUser('marta.portal');
        $cookie = $this->loginCookie($user);
        $user->is_active = false;
        $user->save();

        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($cookie))->assertOk();
        $this->assertGuest();

        $pending = $this->portalUser('nora.portal');
        $pendingCookie = $this->loginCookie($pending);
        $pending->activated_at = null;
        $pending->save();
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($pendingCookie))->assertOk();
        $this->assertGuest();

        $open = $this->portalUser('sara.portal');
        $openCookie = $this->loginCookie($open);
        Employee::withoutGlobalScopes()->where('user_id', $open->id)->update([
            'end_date' => now()->subDay()->toDateString(),
        ]);
        $this->dropSession();
        $this->call('GET', route('portal.login'), [], $this->jar($openCookie))->assertOk();
        $this->assertGuest();
    }

    public function test_backoffice_and_terminal_do_not_receive_the_portal_device_cookie(): void
    {
        $admin = User::create([
            'company_id' => $this->company->id,
            'username' => 'admin.sesion',
            'name' => 'Admin',
            'email' => 'admin.sesion@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $this->adminRole->id,
            'is_active' => true,
            'must_change_password' => false,
            'activated_at' => now(),
        ]);

        $portal = $this->actingAs($admin)->get(route('portal.login'));
        $this->assertNull($this->portalCookie($portal));

        $terminal = $this->get('/workforce/terminal');
        $terminal->assertOk();
        $this->assertNull($this->portalCookie($terminal));
        $this->assertSame(120, (int) config('session.lifetime'));
    }

    private function dropSession(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    private function loginCookie(User $user): Cookie
    {
        $response = $this->post(route('portal.login.store'), [
            'username' => $user->username,
            'password' => 'clave-segura-1',
        ])->assertRedirect(route('portal.home'));

        $cookie = $this->portalCookie($response);
        $this->assertNotNull($cookie);

        return $cookie;
    }

    private function portalCookie($response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === PortalDeviceSession::COOKIE) {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function jar(Cookie $cookie): array
    {
        return [$cookie->getName() => $cookie->getValue()];
    }

    private function portalUser(string $username): User
    {
        $user = User::create([
            'company_id' => $this->company->id,
            'username' => $username,
            'name' => $username,
            'email' => $username.'@ejemplo.test',
            'password' => 'clave-segura-1',
            'role_id' => $this->portalRole->id,
            'is_active' => true,
            'must_change_password' => false,
            'activated_at' => now(),
        ]);
        Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'full_name' => 'Empleada '.$username,
            'first_name' => 'Empleada',
            'last_name' => 'Portal',
            'position' => 'Dependienta',
            'user_id' => $user->id,
        ]);

        return $user;
    }

    private function schema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('clients_module_enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('level')->default(0);
            $table->json('permissions')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('activated_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('full_name');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('position')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
