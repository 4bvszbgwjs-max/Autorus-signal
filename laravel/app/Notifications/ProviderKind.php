<?php

namespace App\Notifications;

use App\Notifications\Senders\ChannelProvider;
use App\Notifications\Senders\FirebaseProvider;
use App\Notifications\Senders\IdgtlProvider;
use App\Notifications\Senders\NoticesProvider;
use App\Notifications\Senders\RetailRocketProvider;
use App\Notifications\Senders\SmtpProvider;
use App\Notifications\Senders\TelegramProvider;

enum ProviderKind: string
{
    case Notices = 'notices';
    case Smtp = 'builtinEmail';
    case Idgtl = 'smsIdgtl';
    case RetailRocket = 'emailRetailRocket';
    case Firebase = 'pushFirebase';
    case Telegram = 'telegram';

    /** @return class-string<ChannelProvider> */
    public function strategy(): string
    {
        return match ($this) {
            self::Notices => NoticesProvider::class,
            self::Smtp => SmtpProvider::class,
            self::Idgtl => IdgtlProvider::class,
            self::RetailRocket => RetailRocketProvider::class,
            self::Firebase => FirebaseProvider::class,
            self::Telegram => TelegramProvider::class,
        };
    }

    public function destinationField(): string
    {
        return match ($this) {
            self::Notices, self::Idgtl => 'phone',
            self::Smtp, self::RetailRocket => 'email',
            self::Firebase => 'applicationFirebaseToken',
            self::Telegram => 'telegramChatId',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Notices => 'Notices',
            self::Smtp => 'SMTP',
            self::Idgtl => 'IDGTL',
            self::RetailRocket => 'Retail Rocket',
            self::Firebase => 'Firebase',
            self::Telegram => 'Telegram',
        };
    }

    /** @return list<string> */
    public function configFields(): array
    {
        return match ($this) {
            self::Notices => ['url', 'method', 'headers', 'exchange', 'routingKey', 'useSendingUuid'],
            self::Smtp => ['server', 'port', 'ssl', 'email', 'user', 'password'],
            self::Idgtl => ['url', 'method', 'headers', 'senderName'],
            self::RetailRocket => ['url', 'method', 'headers', 'apikey'],
            self::Firebase => ['serviceAccount', 'url', 'method', 'headers', 'score', 'clickAction'],
            self::Telegram => ['token', 'apiBaseUrl'],
        };
    }
}
