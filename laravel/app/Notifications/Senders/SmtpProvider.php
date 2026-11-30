<?php

namespace App\Notifications\Senders;

use App\Notifications\DeliveryFailure;
use App\Notifications\ProviderDns;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

final class SmtpProvider implements ChannelProvider
{
    public function __construct(private readonly ProviderDns $dns) {}

    public function send(array $config, object $sending, ?object $message, string $fallback): mixed
    {
        $implicitTls = filter_var($config['ssl'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $host = strtolower(rtrim(ProviderConfig::required($config, 'server'), '.'));
        $port = filter_var($config['port'] ?? ($implicitTls ? 465 : 587), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            throw new DeliveryFailure('invalid_smtp_port');
        }

        $relays = config('homer.provider_smtp_relays');
        $relay = $host.':'.$port;
        if (! array_key_exists($relay, $relays)) {
            throw new DeliveryFailure('smtp_relay_not_allowed');
        }
        $addresses = $this->dns->addresses($host, $relays[$relay]);
        $transport = new EsmtpTransport(reset($addresses), $port, $implicitTls);
        $transport->setRequireTls(true);
        // Each notification uses a fresh SMTP session and explicitly completes the handshake before send().
        $transport->setPingThreshold(PHP_INT_MAX);
        $transport->getStream()->setTimeout(10)->setStreamOptions(['ssl' => [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
        ]]);
        if (! empty($config['user'])) {
            $transport->setUsername($config['user']);
            $transport->setPassword(ProviderConfig::required($config, 'password'));
        }

        $email = (new Email)->from(ProviderConfig::required($config, 'email'))->to($sending->destination)
            ->subject($sending->subject)->text($sending->content ?? '')->html($sending->content ?? '');
        $email->getHeaders()->addIdHeader('Message-ID', $fallback.'@homer.local');
        // Only try another checked address before any message data has been sent.
        foreach ($addresses as $index => $address) {
            $transport->getStream()->setHost($address);
            try {
                $transport->start();
                break;
            } catch (TransportExceptionInterface $failure) {
                if ($index === array_key_last($addresses)) {
                    throw $failure;
                }
            }
        }
        (new Mailer($transport))->send($email);

        return $fallback;
    }
}
