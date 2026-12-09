<?php

namespace App\Notifications;

use App\Models\SlideJob;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/** Slide pembentangan siap dijana. */
class SlideSiap extends Notifikasi
{
    public function __construct(public SlideJob $job) {}

    public function toMail(User $notifiable): MailMessage
    {
        return $this->mail($notifiable, "Slide siap: {$this->job->tajuk}")
            ->line("Slide **{$this->job->tajuk}** ({$this->job->bilangan_slide} slide) telah siap dijana.")
            ->action('Muat turun slide', self::url('/slide'));
    }
}
