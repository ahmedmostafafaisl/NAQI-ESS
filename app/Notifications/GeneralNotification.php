<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;


class GeneralNotification extends Notification
{
    public function __construct(
        public string $title,
        public string $body,
        public string $category = 'system',
        public array $data = [],
        public ?int $createdBy = null,
    ) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'category' => $this->category,
            'data' => $this->data,
            'created_by' => $this->createdBy,
        ];
    }
}
