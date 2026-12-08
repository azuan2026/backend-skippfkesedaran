<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Keputusan Penyelaras (lulus/tolak) bagi event, bahan atau pinjaman. */
class KeputusanSemakan extends Notifikasi
{
    private const JENIS = ['event' => 'Cadangan event', 'bahan' => 'Bahan', 'pinjaman' => 'Permohonan pinjaman'];

    public function __construct(
        public string $jenis,
        public string $tajuk,
        public bool $lulus,
        public ?string $sebab,
        public string $path,
        public ?string $penyemak = null,
    ) {}

    public function toMail(User $notifiable): MailMessage
    {
        $label = self::JENIS[$this->jenis] ?? ucfirst($this->jenis);
        $keputusan = $this->lulus ? 'DILULUSKAN' : 'DITOLAK';
        $m = $this->mail($notifiable, "{$label} {$this->tajuk}: ".($this->lulus ? 'diluluskan' : 'ditolak'))
            ->line("{$label} anda **{$this->tajuk}** telah **{$keputusan}**".($this->penyemak ? " oleh {$this->penyemak}." : '.'));
        if (! $this->lulus) {
            $m->line('Sebab: '.($this->sebab ?? '-'))
                ->line('Anda boleh menyunting dan menghantar semula.');
        } elseif ($this->jenis === 'pinjaman') {
            $m->line('Sila berhubung dengan Pengurus Stor untuk mengambil barang pada tarikh ambil.');
        }

        return $m->action('Lihat butiran', self::url($this->path));
    }
}
