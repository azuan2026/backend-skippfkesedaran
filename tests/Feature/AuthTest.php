<?php

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(fn () => $this->seed(ReferenceSeeder::class));

describe('login dev', function () {
    it('menolak emel bukan moh.gov.my', function (string $email) {
        $this->postJson('/api/auth/dev-login', ['email' => $email])
            ->assertForbidden()
            ->assertJson(['error' => 'domain_not_allowed']);

        expect(User::where('email', $email)->exists())->toBeFalse();
        $this->assertGuest();
    })->with(['orang@gmail.com', 'orang@moh.gov.my.evil.com']);

    it('pengguna baharu → menunggu, tiada peranan, cawangan lalai', function () {
        $this->postJson('/api/auth/dev-login', ['email' => 'baharu@moh.gov.my'])->assertOk();

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.status', 'menunggu')
            ->assertJsonPath('roles', [])
            ->assertJsonPath('user.cawangan.id', 'cpf-pahang');

        $this->getJson('/api/ref/daerah')->assertForbidden()->assertJson(['error' => 'inactive']);
        expect(AuditLog::where('tindakan', 'pengguna.daftar')->count())->toBe(1);
    });

    it('emel dalam SUPERADMIN_EMAILS → aktif sebagai superadmin (sekali sahaja)', function () {
        $this->postJson('/api/auth/dev-login', ['email' => 'boss@moh.gov.my'])->assertOk();
        $this->getJson('/api/me')
            ->assertJsonPath('user.status', 'aktif')
            ->assertJsonPath('roles', ['superadmin', 'pegawai']);

        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/dev-login', ['email' => 'boss@moh.gov.my'])->assertOk();
        expect(User::firstWhere('email', 'boss@moh.gov.my')->roleRows()->count())->toBe(2);
    });

    it('pengguna dinyahaktif tidak boleh login', function () {
        User::factory()->nyahaktif()->create(['email' => 'keluar@moh.gov.my']);

        $this->postJson('/api/auth/dev-login', ['email' => 'keluar@moh.gov.my'])
            ->assertForbidden()
            ->assertJson(['error' => 'akaun_nyahaktif']);
        $this->assertGuest();
    });

    it('login & logout direkod dalam audit log', function () {
        $this->postJson('/api/auth/dev-login', ['email' => 'a@moh.gov.my']);
        $this->postJson('/api/auth/logout');
        expect(AuditLog::pluck('tindakan')->all())->toContain('auth.login', 'auth.logout');
        $this->getJson('/api/me')->assertUnauthorized();
    });
});

describe('login Google', function () {
    function fakeGoogle(array $raw): void
    {
        $user = (new SocialiteUser)->setRaw($raw)->map([
            'id' => $raw['sub'] ?? '123',
            'name' => $raw['name'] ?? 'Ali',
            'email' => $raw['email'],
            'avatar' => 'https://example.com/a.png',
        ]);
        Socialite::shouldReceive('driver->user')->andReturn($user);
    }

    it('redirect ke Google dengan hd=moh.gov.my', function () {
        config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'sec']);
        $res = $this->get('/api/auth/google/redirect')->assertRedirect();
        expect($res->headers->get('Location'))
            ->toContain('accounts.google.com')
            ->toContain('hd=moh.gov.my');
    });

    it('tanpa konfigurasi Google → kembali ke login dengan ralat', function () {
        config(['services.google.client_id' => null]);
        $this->get('/api/auth/google/redirect')
            ->assertRedirect('http://localhost:3000/login?error=google_tidak_dikonfigurasi');
    });

    it('callback sah → daftar pengguna & ke /menunggu', function () {
        fakeGoogle(['email' => 'ali@moh.gov.my', 'hd' => 'moh.gov.my', 'email_verified' => true, 'sub' => 'g-1']);

        $this->get('/api/auth/google/callback?code=x&state=y')
            ->assertRedirect('http://localhost:3000/menunggu');

        $u = User::firstWhere('email', 'ali@moh.gov.my');
        expect($u->google_id)->toBe('g-1')->and($u->status)->toBe(UserStatus::Menunggu);
        $this->assertAuthenticatedAs($u);
    });

    it('callback tanpa claim hd yang betul ditolak walaupun emel nampak sah', function () {
        fakeGoogle(['email' => 'ali@moh.gov.my', 'hd' => 'lain.com', 'email_verified' => true]);
        $this->get('/api/auth/google/callback?code=x')
            ->assertRedirect('http://localhost:3000/login?error=domain_not_allowed');
        $this->assertGuest();
    });

    it('callback akaun Gmail peribadi (tiada hd) ditolak', function () {
        fakeGoogle(['email' => 'ali@gmail.com', 'email_verified' => true]);
        $this->get('/api/auth/google/callback?code=x')
            ->assertRedirect('http://localhost:3000/login?error=domain_not_allowed');
    });

    describe('bila gmail.com turut dibenarkan', function () {
        beforeEach(fn () => config(['auth.allowed_email_domains' => ['moh.gov.my', 'gmail.com']]));

        it('redirect tanpa hd (pemilih akaun tidak dihadkan)', function () {
            config(['services.google.client_id' => 'cid', 'services.google.client_secret' => 'sec']);
            $res = $this->get('/api/auth/google/redirect')->assertRedirect();
            expect($res->headers->get('Location'))->not->toContain('hd=');
        });

        it('akaun Gmail disahkan → daftar & menunggu', function () {
            fakeGoogle(['email' => 'Ali@Gmail.com', 'email_verified' => true]);
            $this->get('/api/auth/google/callback?code=x')->assertRedirect('http://localhost:3000/menunggu');
            expect(User::firstWhere('email', 'ali@gmail.com')?->status)->toBe(UserStatus::Menunggu);
        });

        it('akaun Gmail belum disahkan ditolak', function () {
            fakeGoogle(['email' => 'ali@gmail.com', 'email_verified' => false]);
            $this->get('/api/auth/google/callback?code=x')
                ->assertRedirect('http://localhost:3000/login?error=domain_not_allowed');
            $this->assertGuest();
        });

        it('emel moh.gov.my masih wajib ada claim hd', function () {
            fakeGoogle(['email' => 'ali@moh.gov.my', 'email_verified' => true]);
            $this->get('/api/auth/google/callback?code=x')
                ->assertRedirect('http://localhost:3000/login?error=domain_not_allowed');
        });

        it('domain lain tetap ditolak', function () {
            fakeGoogle(['email' => 'ali@yahoo.com', 'email_verified' => true]);
            $this->get('/api/auth/google/callback?code=x')
                ->assertRedirect('http://localhost:3000/login?error=domain_not_allowed');
        });

        it('options memaparkan senarai domain', function () {
            $this->getJson('/api/auth/options')->assertOk()->assertJson(['domains' => ['moh.gov.my', 'gmail.com']]);
        });
    });

    it('pengguna aktif → ke /dashboard', function () {
        User::factory()->withRoles(Role::Pegawai)->create(['email' => 'aktif@moh.gov.my']);
        fakeGoogle(['email' => 'aktif@moh.gov.my', 'hd' => 'moh.gov.my', 'email_verified' => true]);
        $this->get('/api/auth/google/callback?code=x')->assertRedirect('http://localhost:3000/dashboard');
    });
});

it('login dev 404 bila DEV_LOGIN dimatikan', function () {
    config(['auth.dev_login' => false]);
    $this->postJson('/api/auth/dev-login', ['email' => 'a@moh.gov.my'])->assertNotFound();
    expect(User::count())->toBe(0);
});

it('login dev sentiasa dimatikan dalam produksi walaupun DEV_LOGIN=true', function () {
    $config = require base_path('config/auth.php');
    expect($config['dev_login'])->toBeTrue(); // persekitaran ujian

    $prev = $_ENV['APP_ENV'] ?? null;
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
    putenv('APP_ENV=production');
    try {
        $config = require base_path('config/auth.php');
        expect($config['dev_login'])->toBeFalse();
    } finally {
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $prev;
        putenv('APP_ENV='.$prev);
    }
});
