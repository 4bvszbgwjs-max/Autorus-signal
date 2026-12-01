<?php

namespace App\Notifications;

use App\Http\JsonPayload;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDOException;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPDataReadException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPSocketException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

final class RabbitMq
{
    private const RETRY_DELAYS = [1, 2, 4];

    private const ATTEMPTS_HEADER = 'signal-intake-attempts';

    public function __construct(
        private readonly ProviderAmqpEndpoint $endpoint,
        private readonly WorkerHeartbeat $heartbeats,
    ) {}

    public function consume(MessageIntake $intake, string $url, string $exchange, bool $once): void
    {
        $failures = 0;
        while (true) {
            $started = hrtime(true);
            try {
                $this->consumeConnection($intake, $url, $exchange, $once);

                return;
            } catch (AMQPConnectionClosedException | AMQPDataReadException | AMQPIOException | AMQPSocketException | AMQPTimeoutException | DeliveryFailure $error) {
                $temporary = match (true) {
                    $error instanceof DeliveryFailure => $error->retry || $error->uncertain,
                    $error instanceof AMQPConnectionClosedException => ! in_array($error->getCode(), [403, 404, 530], true),
                    default => true,
                };
                if (hrtime(true) - $started >= 60_000_000_000) {
                    $failures = 0;
                }
                if ($once || ! $temporary || $failures === 4) {
                    throw $error;
                }
                $delay = 2 ** $failures++;
                logger()->warning('RabbitMQ consumer reconnect scheduled.', [
                    'error_class' => $error::class, 'attempt' => $failures, 'delay_seconds' => $delay,
                ]);
                // The failed connection is closed before waiting, so broker deliveries can be requeued.
                usleep(($delay * 1000 + random_int(0, 250)) * 1000);
            }
        }
    }

    private function consumeConnection(MessageIntake $intake, string $url, string $exchange, bool $once): void
    {
        $connection = $this->connect($url);
        try {
            $channel = $connection->channel();
            $channel->exchange_declare($exchange, 'direct', false, true, false);
            $channel->queue_declare($exchange, false, true, false, false);
            $channel->queue_bind($exchange, $exchange, '');
            $failedQueue = $exchange.'.failed';
            $channel->queue_declare($failedQueue, false, true, false, false);
            $invalidQueue = $exchange.'.invalid';
            $channel->queue_declare($invalidQueue, false, true, false, false);
            $retryQueues = [];
            foreach (self::RETRY_DELAYS as $delay) {
                $retryQueue = $exchange.'.retry.'.$delay.'s';
                $channel->queue_declare($retryQueue, false, true, false, false, false, new AMQPTable([
                    'x-queue-type' => 'quorum',
                    'x-overflow' => 'reject-publish',
                    'x-dead-letter-strategy' => 'at-least-once',
                    'x-message-ttl' => $delay * 1000,
                    'x-dead-letter-exchange' => '',
                    'x-dead-letter-routing-key' => $exchange,
                ]));
                $retryQueues[] = $retryQueue;
            }
            $channel->basic_qos(0, 10, false);
            $channel->basic_consume($exchange, '', false, false, false, false, function (AMQPMessage $message) use ($intake, $connection, $retryQueues, $failedQueue, $invalidQueue, $once): void {
                $this->process($intake, $connection, $retryQueues, $failedQueue, $invalidQueue, $message);
                if ($once) {
                    $message->getChannel()->basic_cancel($message->getConsumerTag());
                }
            });

            while ($channel->is_consuming()) {
                if (! $once) {
                    $this->heartbeats->tick('consumer');
                }
                try {
                    $channel->wait(null, false, $once ? 10 : 5);
                } catch (AMQPTimeoutException) {
                    if ($once) {
                        break;
                    }
                }
            }
        } finally {
            $this->close($connection);
        }
    }

    private function process(MessageIntake $intake, AbstractConnection $connection, array $retryQueues, string $failedQueue, string $invalidQueue, AMQPMessage $message): void
    {
        try {
            $intake->create(array_map('get_object_vars', JsonPayload::objects($message->getBody())));
        } catch (ValidationException) {
            $this->forwardIntake($connection, $invalidQueue, $message, ['signal-intake-reason' => 'validation']);
        } catch (Throwable $error) {
            $headers = $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];
            $previous = $headers[self::ATTEMPTS_HEADER] ?? 0;
            $previous = is_int($previous) ? max(0, min(count($retryQueues), $previous)) : 0;
            $sqlstate = $error instanceof PDOException ? ($error->errorInfo[0] ?? $error->getCode()) : null;
            $retryQueue = $retryQueues[$previous] ?? null;
            if ($retryQueue !== null && preg_match('/\A(?:(?:08|40|53)[0-9A-Z]{3}|57P0[123])\z/', (string) $sqlstate)) {
                logger()->warning('RabbitMQ intake retry scheduled.', [
                    'sqlstate' => $sqlstate, 'attempt' => $previous + 1, 'delay_seconds' => self::RETRY_DELAYS[$previous],
                ]);
                $queue = $retryQueue;
            } else {
                logger()->error('RabbitMQ intake failed. Delivery will be moved to the failed queue.', [
                    'error_class' => $error::class, 'sqlstate' => $sqlstate, 'attempt' => $previous + 1,
                ]);
                $queue = $failedQueue;
            }
            $this->forwardIntake($connection, $queue, $message, [self::ATTEMPTS_HEADER => $previous + 1]);
        }

        // A failed publish leaves the original unacknowledged for redelivery.
        $message->ack();
    }

    private function forwardIntake(AbstractConnection $connection, string $queue, AMQPMessage $message, array $headers): void
    {
        $properties = array_intersect_key($message->get_properties(), array_flip([
            'content_type', 'content_encoding', 'message_id', 'correlation_id',
        ]));
        try {
            $this->publishConfirmed($connection, '', $queue, new AMQPMessage($message->getBody(), $properties + [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'application_headers' => new AMQPTable($headers),
            ]));
        } catch (AMQPTimeoutException) {
            // A publish timeout must close the consumer connection and leave the original unacknowledged.
            throw new DeliveryFailure('broker_not_confirmed', uncertain: true);
        }
    }

    public function publish(string $url, string $exchange, string $routingKey, array $payload, string $id): void
    {
        $connection = $this->connect($url, outgoing: true);
        try {
            $this->publishConfirmed($connection, $exchange, $routingKey, new AMQPMessage(json_encode($payload, JSON_THROW_ON_ERROR), [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => $id,
            ]));
        } finally {
            $this->close($connection);
        }
    }

    /** @return array<string, int|null> */
    public function deadLetterCounts(string $url, string $exchange): array
    {
        $connection = $this->connect($url);
        try {
            $counts = [];
            foreach (['failed', 'invalid', ...array_map(fn (int $delay) => 'retry.'.$delay.'s', self::RETRY_DELAYS)] as $suffix) {
                $channel = $connection->channel();
                try {
                    [, $count] = $channel->queue_declare($exchange.'.'.$suffix, passive: true);
                    $counts[$suffix] = $count;
                } catch (AMQPProtocolChannelException $error) {
                    if ($error->getCode() !== 404) {
                        throw $error;
                    }
                    $counts[$suffix] = null;
                } finally {
                    if ($channel->is_open()) {
                        $channel->close();
                    }
                }
            }

            return $counts;
        } finally {
            $this->close($connection);
        }
    }

    public function replayFailed(string $url, string $exchange): bool
    {
        return $this->handleFailed($url, $exchange, quarantine: false);
    }

    public function quarantineFailed(string $url, string $exchange): bool
    {
        return $this->handleFailed($url, $exchange, quarantine: true);
    }

    private function handleFailed(string $url, string $exchange, bool $quarantine): bool
    {
        $connection = $this->connect($url);
        try {
            $channel = $connection->channel();
            $message = $channel->basic_get($exchange.'.failed');
            if ($message === null) {
                return false;
            }

            try {
                $this->validateReplay($message);
            } catch (ValidationException $error) {
                if (! $quarantine) {
                    throw $error;
                }
                $this->forwardIntake($connection, $exchange.'.invalid', $message, ['signal-intake-reason' => 'replay_validation']);
                $message->ack();

                return true;
            }

            if ($quarantine) {
                throw ValidationException::withMessages(['queue' => 'У пакета есть стабильные eventId. Используйте повторную обработку.']);
            }
            $this->forwardIntake($connection, $exchange, $message, ['signal-intake-replayed' => true]);
            $message->ack();

            return true;
        } finally {
            // Any failed operation leaves the original unacknowledged.
            $this->close($connection);
        }
    }

    private function validateReplay(AMQPMessage $message): void
    {
        $notifications = JsonPayload::objects($message->getBody());
        if ($notifications === []) {
            throw ValidationException::withMessages(['queue' => 'Пакет пуст. Переместите его в invalid.']);
        }
        foreach ($notifications as $notification) {
            $event = $notification->eventId ?? null;
            if (! is_string($event) || trim($event) === '' || mb_strlen($event) > 200) {
                throw ValidationException::withMessages(['queue' => 'У пакета нет допустимого стабильного eventId. Переместите его в invalid.']);
            }
        }
    }

    private function publishConfirmed(AbstractConnection $connection, string $exchange, string $routingKey, AMQPMessage $message): void
    {
        $channel = $connection->channel();
        try {
            $confirmed = false;
            $returned = false;
            $channel->set_ack_handler(function () use (&$confirmed): void { $confirmed = true; });
            $channel->set_return_listener(function () use (&$returned): void { $returned = true; });
            $channel->confirm_select();
            $channel->basic_publish($message, $exchange, $routingKey, true);
            $channel->wait_for_pending_acks_returns(8);
            if (! $confirmed || $returned) {
                throw new DeliveryFailure(
                    $returned ? 'unroutable' : 'broker_not_confirmed',
                    retry: $returned,
                    uncertain: ! $returned,
                );
            }
        } finally {
            $channel->close();
        }
    }

    private function close(AbstractConnection $connection): void
    {
        try {
            $connection->close();
        } catch (Throwable $error) {
            logger()->warning('RabbitMQ connection cleanup failed.', ['error_class' => $error::class]);
        }
    }

    private function connect(string $url, bool $outgoing = false): AbstractConnection
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(rtrim($parts['host'] ?? '', '.'));
        $port = $parts['port'] ?? ($scheme === 'amqps' ? 5671 : 5672);
        if (! in_array($scheme, ['amqp', 'amqps'], true) || $host === '' || $port < 1) {
            throw new InvalidArgumentException('Invalid AMQP connection URL.');
        }
        $addresses = $outgoing ? $this->endpoint->addresses($scheme, $host, $port) : [$parts['host']];
        $config = new AMQPConnectionConfig;
        $config->setPort($port);
        $config->setUser(rawurldecode($parts['user'] ?? 'guest'));
        $config->setPassword(rawurldecode($parts['pass'] ?? 'guest'));
        $config->setVhost(rawurldecode(substr($parts['path'] ?? '', 1)) ?: '/');
        $config->setConnectionTimeout(5);
        $config->setReadTimeout(15);
        $config->setWriteTimeout(15);
        $config->setHeartbeat(5);
        $config->setIsSecure($scheme === 'amqps');
        $config->setSslVerify(true);
        $config->setSslVerifyName(true);

        if ($outgoing && $scheme === 'amqps') {
            $config->setStreamContext(stream_context_create(['ssl' => [
                'peer_name' => trim($host, '[]'),
                'SNI_enabled' => true,
            ]]));
        }

        foreach ($addresses as $index => $address) {
            $config->setHost($address);
            try {
                return AMQPConnectionFactory::create($config);
            } catch (Throwable $error) {
                if ($index === array_key_last($addresses)) {
                    throw $error;
                }
            }
        }

        throw new DeliveryFailure('amqp_provider_dns_unavailable', retry: true);
    }
}
