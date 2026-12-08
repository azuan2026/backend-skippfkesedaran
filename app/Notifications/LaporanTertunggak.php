<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Event sudah tamat tetapi laporan belum dihantar (kepada PIC). */
class LaporanTertunggak extends Notifikasi
{
    public function __construct(public Event $event, public int $hari) {}

    public function toMail(User $notifiable): MailMessage
    {
        $e = $this->event;

        return $this->mail($notifiable, "Laporan belum dihantar: {$e->nama}")
            ->line("Event **{$e->nama}** telah tamat pada ".Masa::tarikh($e->tamat)." ({$this->hari} hari lalu), tetapi laporan event belum dihantar.")
            ->line('Sila hantar laporan (bilangan peserta sebenar, ringkasan dan isu) supaya event dapat ditutup dan dikira dalam KPI.')
            ->action('Hantar laporan', self::url("/event/{$e->id}"));
    }
}
