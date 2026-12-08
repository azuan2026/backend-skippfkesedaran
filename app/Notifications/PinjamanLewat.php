<?php

namespace App\Notifications;

use App\Models\Pinjaman;
use App\Models\PinjamanItem;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Pinjaman melepasi tarikh pulang (kepada pemohon & Pengurus Stor). */
class PinjamanLewat extends Notifikasi
{
    public function __construct(public Pinjaman $pinjaman, public int $hari, public bool $untukStor) {}

    public function toMail(User $notifiable): MailMessage
    {
        $p = $this->pinjaman->loadMissing(['pemohon', 'baris.item', 'baris.units']);
        $items = $p->baris->filter->outstanding()->map(fn (PinjamanItem $b) => "• {$b->item->nama}");
        $m = $this->mail($notifiable, "Pinjaman {$p->kod} lewat {$this->hari} hari")
            ->line($this->untukStor
                ? "Pinjaman **{$p->kod}** oleh {$p->pemohon->name} belum dipulangkan sepenuhnya."
                : "Pinjaman anda **{$p->kod}** belum dipulangkan sepenuhnya.")
            ->line('Tarikh pulang: '.Masa::hari($p->tarikh_pulang)." (lewat {$this->hari} hari)")
            ->line('Barang belum dipulangkan:');
        foreach ($items->isEmpty() ? ['-'] : $items as $baris) {
            $m->line($baris); // satu perenggan setiap barang (Markdown menyatukan baris baharu)
        }

        return $m->line($this->untukStor ? 'Sila hubungi pemohon untuk susulan.' : 'Sila pulangkan barang kepada Pengurus Stor secepat mungkin.')
            ->action('Lihat pinjaman', self::url("/pinjaman/{$p->id}"));
    }
}
