<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\LoginRejected;
use App\Services\UserProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Throwable;

class AuthController extends Controller
{
    public function __construct(private readonly UserProvisioner $provisioner) {}

    /** Mulakan login Google. `hd` mengehadkan pemilihan akaun kepada domain KKM. */
    public function googleRedirect(): RedirectResponse
    {
        if (! config('services.google.client_id')) {
            return $this->toFrontend('/login?error=google_tidak_dikonfigurasi');
        }

        /** @var GoogleProvider $driver */
        $driver = Socialite::driver('google');

        // `hd` hanya bila satu domain Workspace dibenarkan (ia mengehadkan pemilih akaun Google).
        $domains = UserProvisioner::allowedDomains();
        $params = ['prompt' => 'select_account'];
        if (count($domains) === 1 && ! UserProvisioner::isConsumerDomain($domains[0])) {
            $params['hd'] = $domains[0];
        }

        return $driver->with($params)->redirect();
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        if ($request->has('error')) {
            return $this->toFrontend('/login?error=access_denied');
        }

        try {
            /** @var SocialiteUser $google */
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            report($e);

            return $this->toFrontend('/login?error=google_gagal');
        }

        // Lapisan 1: emel disahkan Google, domain dibenarkan, dan untuk domain Workspace
        // claim `hd` mesti sepadan (bukan sekadar hint). Gmail peribadi tiada `hd`.
        $raw = $google->getRaw();
        $domain = UserProvisioner::emailDomain($google->getEmail());
        $hdOk = $domain !== null
            && (UserProvisioner::isConsumerDomain($domain) ? ! isset($raw['hd']) : ($raw['hd'] ?? null) === $domain);
        if (! ($raw['email_verified'] ?? false) || ! UserProvisioner::isAllowedEmail($google->getEmail()) || ! $hdOk) {
            AuditLog::record(null, 'auth.ditolak', 'session', null, ['email' => $google->getEmail(), 'sebab' => 'domain_not_allowed'], $request);

            return $this->toFrontend('/login?error=domain_not_allowed');
        }

        try {
            // Lapisan 2: semakan emel di server.
            $user = $this->provisioner->resolve((string) $google->getEmail(), [
                'name' => $google->getName(),
                'avatar' => $google->getAvatar(),
                'google_id' => (string) $google->getId(),
            ]);
        } catch (LoginRejected $e) {
            AuditLog::record(null, 'auth.ditolak', 'session', null, ['email' => $google->getEmail(), 'sebab' => $e->reason], $request);

            return $this->toFrontend('/login?error='.$e->reason);
        }

        $this->login($request, $user);

        return $this->toFrontend($user->isActive() ? '/dashboard' : '/menunggu');
    }

    /** Login dev tanpa Google. 404 kecuali DEV_LOGIN aktif & bukan produksi. */
    public function devLogin(Request $request): JsonResponse
    {
        abort_unless(config('auth.dev_login'), 404);

        $data = $request->validate(['email' => ['required', 'email'], 'name' => ['nullable', 'string', 'max:200']]);

        try {
            $user = $this->provisioner->resolve($data['email'], ['name' => $data['name'] ?? null]);
        } catch (LoginRejected $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], 403);
        }

        $this->login($request, $user);

        return response()->json(['ok' => true, 'status' => $user->status->value]);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($id = Auth::id()) {
            AuditLog::record((string) $id, 'auth.logout', 'session');
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    /** Tetapan login awam untuk halaman login frontend. */
    public function options(): JsonResponse
    {
        return response()->json([
            'domains' => UserProvisioner::allowedDomains(),
            'google' => (bool) config('services.google.client_id'),
        ]);
    }

    /** Set cookie XSRF-TOKEN (sandaran untuk pelayar tanpa Sec-Fetch-Site). */
    public function csrfCookie(): Response
    {
        return response()->noContent();
    }

    private function login(Request $request, User $user): void
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        AuditLog::record($user->id, 'auth.login', 'session', null, null, $request);
    }

    private function toFrontend(string $path): RedirectResponse
    {
        return redirect()->away(rtrim((string) config('app.frontend_url'), '/').$path);
    }
}
