<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\BlueprintTagRun;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

final class BlueprintTagsReadyNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly BlueprintTagRun $run,
        private readonly bool $failed = false
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $bank = $this->run->questionBank;

        return [
            'type' => 'blueprint_tags_ready',
            'title' => $this->failed ? 'Analisis kisi-kisi gagal' : 'Saran tag siap ditinjau',
            'message' => $this->failed
                ? "Analisis kisi-kisi untuk bank soal '{$bank->name}' gagal. Silakan coba lagi."
                : "Saran tag untuk bank soal '{$bank->name}' sudah selesai. Mohon ditinjau.",
            'question_bank_id' => $bank->id,
            'blueprint_id' => $this->run->id,
            'url' => "/admin/question-banks/{$bank->id}?blueprintRun={$this->run->id}",
        ];
    }
}
