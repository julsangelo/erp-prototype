<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

class SetUpAccount extends Notification
{
    public function __construct(#[SensitiveParameter] public readonly string $token) {}

    /** @return list<string> */
    public function via(User $user): array
    {
        return ['mail'];
    }

    public function toMail(User $user): MailMessage
    {
        $path = route('password.reset', [
            'token' => $this->token,
            'email' => $user->email,
        ], absolute: false);

        return (new MailMessage)
            ->subject('Set up your workspace account')
            ->line('An administrator created a workspace account for you.')
            ->action('Set your password', rtrim(config()->string('app.url'), '/').$path)
            ->line('This link can be used once. Ask your administrator for another link if it expires.');
    }
}
