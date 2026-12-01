<?php

namespace App\Http;

use App\Admin\AdminAccounts;
use App\Notifications\RabbitMq;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AdminDeadLetterController
{
    public function index(RabbitMq $rabbit)
    {
        $url = (string) config('homer.rabbitmq_url');
        $exchange = (string) config('homer.rabbitmq_exchange');
        $counts = null;
        if ($url !== '' && $exchange !== '') {
            try {
                $counts = $rabbit->deadLetterCounts($url, $exchange);
            } catch (Throwable $error) {
                logger()->warning('Dead-letter queues unavailable.', ['error_class' => $error::class]);
            }
        }

        return view('admin', ['resource' => null, 'panel' => 'dead-letters', 'panelTitle' => 'Очереди ошибок', 'counts' => $counts]);
    }

    public function replay(Request $request, RabbitMq $rabbit)
    {
        return $this->process($request, $rabbit, quarantine: false);
    }

    public function quarantine(Request $request, RabbitMq $rabbit)
    {
        return $this->process($request, $rabbit, quarantine: true);
    }

    private function process(Request $request, RabbitMq $rabbit, bool $quarantine)
    {
        $url = (string) config('homer.rabbitmq_url');
        $exchange = (string) config('homer.rabbitmq_exchange');
        abort_if($url === '' || $exchange === '', 503);
        try {
            $processed = $quarantine ? $rabbit->quarantineFailed($url, $exchange) : $rabbit->replayFailed($url, $exchange);
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        } catch (Throwable $error) {
            logger()->warning('Dead-letter replay unavailable.', ['error_class' => $error::class]);

            return back()->withErrors(['queue' => 'Брокер не подтвердил операцию. Проверьте состояние очереди.']);
        }

        if ($processed) {
            $actor = $request->attributes->get('admin');
            AdminAccounts::audit($actor->login, $quarantine ? 'quarantine' : 'replay', 'dead_letter', count: 1, actorId: $actor->id ?? null);
        }

        $status = ! $processed ? 'Очередь ошибок пуста.'
            : ($quarantine ? 'Пакет перенесён в invalid.' : 'Пакет поставлен на повторную обработку.');

        return back()->with('status', $status);
    }
}
