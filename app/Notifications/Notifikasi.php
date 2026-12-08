<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Asas notifikasi emel platform (BM). Dihantar melalui queue.
 */
abstract class Notifikasi extends Notification implements ShouldQueue
{
    use Queueable;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    abstract public function toMail(User $notifiable): MailMessage;

    protected function mail(User $to, string $subject): MailMessage
    {
        return (new MailMessage)
            ->subject("[Bahan Kesedaran CPF] {$subject}")
            ->greeting("Salam sejahtera {$to->name},")
            ->salutation("Terima kasih.\n\nPlatform Bahan Kesedaran\nCawangan Penguatkuasaan Farmasi Pahang");
    }

    protected static function url(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    /**
     * Hantar kepada pengguna aktif, tidak termasuk pelaku tindakan.
     *
     * @param  iterable<User|null>  $users
     */
    public static function kepada(iterable $users, Notification $n, ?string $kecualiId = null): void
    {
        $seen = [];
        foreach ($users as $u) {
            if (! $u || $u->id === $kecualiId || isset($seen[$u->id]) || ! $u->isActive()) {
                continue;
            }
            $seen[$u->id] = true;
            $u->notify($n);
        }
    }

    /** Hantar sekali sahaja bagi kunci ini (notifikasi berjadual). */
    public static function sekali(string $kunci, User $user, Notification $n): bool
    {
        if (! $user->isActive()) {
            return false;
        }
        $inserted = DB::table('notifikasi_log')->insertOrIgnore([
            'kunci' => mb_substr("{$kunci}:{$user->id}", 0, 191), 'user_id' => $user->id,
            'jenis' => class_basename($n), 'created_at' => now(),
        ]);
        if ($inserted === 0) {
            return false;
        }
        $user->notify($n);

        return true;
    }
}
