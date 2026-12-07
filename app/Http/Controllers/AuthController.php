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

        return $driver
            ->with(['hd' => config('auth.allowed_email_domain'), 'prompt' => 'select_account'])
            ->redirect();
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

        // Lapisan 1: claim `hd` dari Google mesti sepadan (bukan sekadar hint).
        $raw = $google->getRaw();
        if (($raw['hd'] ?? null) !== config('auth.allowed_email_domain') || ! ($raw['email_verified'] ?? false)) {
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
