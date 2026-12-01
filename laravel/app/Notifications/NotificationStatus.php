<?php

namespace App\Notifications;

enum NotificationStatus: int
{
    case NEW = 0;
    case READY = 1;
    case QUEUED = 2;
    case SENT = 3;
    case UNSENT = 4;
    case UNDELIVERED = 5;
    case EXPIRED = 6;
    case DELIVERED = 7;
    case READ = 8;

    public function label(): string
    {
        return match ($this) {
            self::NEW => 'Новое',
            self::READY => 'Готово',
            self::QUEUED => 'Отправляется',
            self::SENT => 'Отправлено',
            self::UNSENT => 'Не отправлено',
            self::UNDELIVERED => 'Не доставлено',
            self::EXPIRED => 'Просрочено',
            self::DELIVERED => 'Доставлено',
            self::READ => 'Прочитано',
        };
    }
}
