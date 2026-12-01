<?php

use App\Notifications\DeliverSendings;
use App\Notifications\DeliveryMetrics;
use App\Notifications\MessageIntake;
use App\Notifications\PrepareSendings;
use App\Notifications\PurgeExpired;
use App\Notifications\PurgeJournals;
use App\Notifications\RabbitMq;
use App\Notifications\WorkerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('homer:prepare {--limit=100}', function (PrepareSendings $prepare): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    $this->info('Processed messages: '.$prepare->batch($limit));

    return 0;
})->purpose('Prepare sendings for a batch of new messages');

Artisan::command('homer:consume {--once}', function (RabbitMq $rabbit, MessageIntake $intake): int {
    $url = config('homer.rabbitmq_url');
    $exchange = config('homer.rabbitmq_exchange');
    if (! filled($url) || ! filled($exchange)) {
        $this->error('Set RMQ_BROKER_URL and RMQ_CREATE_MESSAGE_EXCHANGE.');

        return 1;
    }

    try {
        $rabbit->consume($intake, $url, $exchange, $this->option('once'));
    } catch (\Throwable $error) {
        $this->error('RabbitMQ consumer stopped: '.$error::class);

        return 1;
    }

    return 0;
})->purpose('Consume incoming notifications from RabbitMQ');

Artisan::command('homer:deliver {--limit=100} {--watch : Keep claiming due sendings until stopped}', function (DeliverSendings $delivery, WorkerHeartbeat $heartbeats): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    if (! $this->option('watch')) {
        $counts = $delivery->batchWithResults($limit);
        $this->info('Processed sendings: '.$counts['claimed']);
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

        return 0;
    }

    $stopping = false;
    if (extension_loaded('pcntl')) {
        $this->trap([SIGTERM, SIGINT], function () use (&$stopping): void {
            $stopping = true;
        });
    }
    $shouldStop = static function () use (&$stopping, $heartbeats): bool {
        if (! $stopping) {
            $heartbeats->tick('delivery');
        }

        return $stopping;
    };
    while (! $stopping) {
        $counts = $delivery->batchWithResults($limit, $shouldStop);
        if ($counts['claimed'] > 0) {
            logger()->info('Delivery batch completed.', $counts);
        } elseif (! $stopping) {
            sleep(1);
        }
    }

    return 0;
})->purpose('Send due notifications through their configured providers');

if (in_array('scheduler', config('homer.readiness_workers'), true)) {
    Schedule::call(fn () => app(WorkerHeartbeat::class)->tick('scheduler'))->everyTenSeconds();
}

Schedule::command('homer:prepare')->everySecond()->runInBackground()->withoutOverlapping(5);
if (config('homer.schedule_delivery')) {
    Schedule::command('homer:deliver --limit=10')->everySecond()->runInBackground()->withoutOverlapping(5);
}

Artisan::command('homer:purge-expired {--limit=1000} {--dry-run : Count eligible messages without deleting them}', function (PurgeExpired $purge): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    if ($this->option('dry-run')) {
        $this->info('Eligible messages in this batch: '.$purge->preview($limit));

        return 0;
    }

    $this->info('Purged messages: '.$purge->batch($limit));

    return 0;
})->purpose('Delete expired messages and their sendings');

if (config('homer.purge_expired')) {
    Schedule::command('homer:purge-expired')->everyMinute()->withoutOverlapping(5);
}

Artisan::command('signal:refresh-metrics', function (DeliveryMetrics $metrics): int {
    $metrics->refresh();

    return 0;
})->purpose('Refresh the shared Prometheus totals snapshot');

if (config('homer.metrics_cache_seconds') > 0) {
    Schedule::command('signal:refresh-metrics')->everyMinute()->runInBackground()->withoutOverlapping(10);
}

Artisan::command('signal:purge-journals {--limit=1000} {--dry-run}', function (PurgeJournals $purge): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    foreach ($purge->batch($limit, $this->option('dry-run')) as $journal => $count) {
        $verb = $this->option('dry-run') ? 'Eligible' : 'Purged';
        $this->info($verb.' '.$journal.': '.$count);
    }

    return 0;
})->purpose('Remove expired rows from configured journals');

if (max(config('homer.retention_days')) > 0) {
    Schedule::command('signal:purge-journals')->everyMinute()->runInBackground()->withoutOverlapping(5);
}

Artisan::command('signal:admin-create {login}', function (\App\Admin\AdminAccounts $accounts): int {
    $password = $this->secret('Пароль администратора');
    $confirmation = $this->secret('Повторите пароль');
    try {
        $accounts->save([
            'login' => $this->argument('login'), 'role' => 'admin', 'active' => true,
            'password' => $password, 'password_confirmation' => $confirmation,
        ], 'console');
    } catch (\Illuminate\Validation\ValidationException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $this->info('Учётная запись администратора создана.');

    return 0;
})->purpose('Create a personal administrator account');

Artisan::command('signal:admin-mfa {login} {--disable}', function (\App\Admin\AdminAccounts $accounts): int {
    $login = (string) $this->argument('login');
    try {
        $secret = $accounts->setTotp($login, ! $this->option('disable'));
    } catch (\Illuminate\Validation\ValidationException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    if ($secret !== null) {
        $issuer = rawurlencode((string) config('homer_admin.brand'));
        $label = $issuer.':'.rawurlencode(strtolower($login));
        $this->line('otpauth://totp/'.$label.'?secret='.$secret.'&issuer='.$issuer.'&algorithm=SHA1&digits=6&period=30');
    } else {
        $this->info('Второй фактор отключён.');
    }

    return 0;
})->purpose('Enroll, rotate or disable an administrator authenticator');
