<?php

namespace App\Notifications\Senders;

interface ChannelProvider
{
    public function send(array $config, object $sending, ?object $message, string $fallback): mixed;
}
