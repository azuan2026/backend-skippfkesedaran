<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Pegawai ditugaskan sebagai PIC atau pegawai bertugas bagi event. */
class TugasanEvent extends Notifikasi
{
    public function __construct(public Event $event, public bool $pic) {}

    public function toMail(User $notifiable): MailMessage
    {
        $e = $this->event->loadMissing(['lokasi', 'daerah']);

        return $this->mail($notifiable, ($this->pic ? 'Anda PIC: ' : 'Tugasan event: ').$e->nama)
            ->line($this->pic
                ? 'Anda telah dilantik sebagai **PIC (Person In Charge)** bagi event berikut:'
                : 'Anda telah ditugaskan sebagai pegawai bertugas bagi event berikut:')
            ->line("**{$e->nama}**")
            ->line('Tarikh: '.Masa::julat($e->mula, $e->tamat))
            ->line('Tempat: '.($e->lokasi->nama ?? $e->tempat ?? '-').($e->daerah ? ", {$e->daerah->nama}" : ''))
            ->line('Status: '.ucfirst($e->status->value))
            ->when($this->pic, fn (MailMessage $m) => $m->line('Sebagai PIC, anda perlu menghantar laporan selepas event tamat.'))
            ->action('Lihat event', self::url("/event/{$e->id}"));
    }
}
