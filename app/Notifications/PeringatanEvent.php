<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Peringatan H-n sebelum event diluluskan bermula. */
class PeringatanEvent extends Notifikasi
{
    public function __construct(public Event $event, public int $hari) {}

    public function toMail(User $notifiable): MailMessage
    {
        $e = $this->event->loadMissing(['lokasi', 'daerah', 'pic']);
        $bila = $this->hari === 1 ? 'esok' : "dalam {$this->hari} hari";

        return $this->mail($notifiable, "Peringatan: {$e->nama} {$bila}")
            ->line("Event berikut akan bermula **{$bila}**:")
            ->line("**{$e->nama}**")
            ->line('Tarikh: '.Masa::julat($e->mula, $e->tamat))
            ->line('Tempat: '.($e->lokasi->nama ?? $e->tempat ?? '-').($e->daerah ? ", {$e->daerah->nama}" : ''))
            ->line('PIC: '.($e->pic->name ?? '-'))
            ->line('Pastikan bahan, barang pinjaman stor dan pegawai bertugas telah sedia.')
            ->action('Lihat event', self::url("/event/{$e->id}"));
    }
}
